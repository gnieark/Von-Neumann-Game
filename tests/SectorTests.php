<?php

declare(strict_types=1);

namespace VonNeumannGame\Sector\Tests;

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../scripts/one-shot-scripts/cleanup-legacy-detached-container-json.php';

use VonNeumannGame\Sector\SectorCoordinates;
use VonNeumannGame\Sector\InvalidSectorCoordinatesException;
use VonNeumannGame\Sector\SectorGrid;
use VonNeumannGame\Sector\PlayerReferenceFrame;
use VonNeumannGame\Sector\SectorSeedGenerator;
use VonNeumannGame\Sector\SectorContent;
use VonNeumannGame\Sector\SectorContentGenerator;
use VonNeumannGame\Sector\SectorDetachedContainer;
use VonNeumannGame\Sector\SectorDriftingItem;
use VonNeumannGame\Sector\SectorFileRepository;
use VonNeumannGame\Sector\SectorService;
use VonNeumannGame\Sector\SectorManny;
use VonNeumannGame\Sector\SectorStorageException;
use VonNeumannGame\Sector\SolarSystem;
use VonNeumannGame\Sector\Star;
use VonNeumannGame\Sector\Planet;
use VonNeumannGame\Sector\Asteroid;
use VonNeumannGame\Sector\DormantConstruct;
use VonNeumannGame\Service\DetachedContainerJsonAuditService;
use VonNeumannGame\Service\DeuteriumEngineContainerSpaceMigration;
use VonNeumannGame\Sector\DeterministicRandom;
use VonNeumannGame\Service\AsteroidTrajectory\CaptureCalculator;
use VonNeumannGame\Service\AsteroidTrajectory\ImpactDamageResolver;
use VonNeumannGame\Service\AsteroidTrajectory\MaterialDistributionCalculator;
use VonNeumannGame\Service\AsteroidTrajectory\RelativisticEnergyCalculator;
use VonNeumannGame\Service\AsteroidTrajectory\RevolutionCalculator;
use VonNeumannGame\Service\AsteroidTrajectory\SectorAsteroidFormatMigration;
use VonNeumannGame\Service\AsteroidTrajectory\TrajectoryKinematicsCalculator;
use VonNeumannGame\Domain\PlanetResourceStockCalculator;

/**
 * Simple test runner with assertions.
 */
class TestRunner
{
    private int $passed = 0;
    private int $failed = 0;
    private array $failureMessages = [];

    public function assert(bool $condition, string $message): void
    {
        if ($condition) {
            $this->passed++;
            echo "✓ $message\n";
        } else {
            $this->failed++;
            $this->failureMessages[] = $message;
            echo "✗ $message\n";
        }
    }

    public function assertEquals($expected, $actual, string $message): void
    {
        $this->assert($expected === $actual, "$message (expected: " . var_export($expected, true) . ", got: " . var_export($actual, true) . ')');
    }

    public function assertCount(int $expected, array $array, string $message): void
    {
        $this->assertEquals($expected, count($array), "$message (array count)");
    }

    public function assertThrows(callable $fn, string $exceptionClass, string $message): void
    {
        try {
            $fn();
            $this->assert(false, "$message (expected $exceptionClass but nothing was thrown)");
        } catch (\Throwable $e) {
            $this->assert($e instanceof $exceptionClass, "$message (expected " . get_class($e) . " to be instanceof $exceptionClass)");
        }
    }

    public function printSummary(): void
    {
        echo "\n" . str_repeat('=', 60) . "\n";
        echo "Tests passed: {$this->passed}\n";
        echo "Tests failed: {$this->failed}\n";
        if ($this->failed > 0) {
            echo "\nFailures:\n";
            foreach ($this->failureMessages as $msg) {
                echo "  - $msg\n";
            }
        }
        echo str_repeat('=', 60) . "\n";
    }

    public function getStatus(): int
    {
        return $this->failed > 0 ? 1 : 0;
    }
}

function removeDirectory(string $directory): void
{
    if (!is_dir($directory)) {
        return;
    }

    $items = scandir($directory);
    if ($items === false) {
        return;
    }

    foreach ($items as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }

        $path = $directory . DIRECTORY_SEPARATOR . $item;
        if (is_dir($path)) {
            removeDirectory($path);
        } else {
            unlink($path);
        }
    }

    rmdir($directory);
}

function findGeneratedSector(SectorContentGenerator $generator, string $worldSeed, callable $predicate, int $limit = 20000): ?SectorContent
{
    for ($i = 0; $i < $limit; $i++) {
        $coordinates = new SectorCoordinates($i * 2, 0, 0);
        $sector = $generator->generate($coordinates, $worldSeed);
        if ($predicate($sector)) {
            return $sector;
        }
    }

    return null;
}

/**
 * @return array<Asteroid>
 */
function sectorAsteroids(SectorContent $sector): array
{
    $asteroids = [];
    foreach ($sector->getObjects() as $object) {
        if ($object instanceof Asteroid) {
            $asteroids[] = $object;
            continue;
        }
        if ($object instanceof SolarSystem) {
            foreach ($object->getOrbitalBodies() as $body) {
                if ($body->getObject() instanceof Asteroid) {
                    $asteroids[] = $body->getObject();
                }
            }
        }
    }

    return $asteroids;
}

function solarSystemAsteroidStats(SectorContentGenerator $generator, string $worldSeed, int $limit = 5000): array
{
    $stats = [
        'poorSystems' => 0,
        'poorSystemsWithAsteroids' => 0,
        'richSystems' => 0,
        'richSystemsWithAsteroids' => 0,
    ];

    for ($i = 0; $i < $limit; $i++) {
        $sector = $generator->generate(new SectorCoordinates($i * 2, 0, 0), $worldSeed);
        foreach ($sector->getObjects() as $object) {
            if (!$object instanceof SolarSystem) {
                continue;
            }

            $planetCount = 0;
            $asteroidCount = 0;
            foreach ($object->getOrbitalBodies() as $body) {
                $orbitalObject = $body->getObject();
                if ($orbitalObject instanceof Planet) {
                    $planetCount++;
                }
                if ($orbitalObject instanceof Asteroid) {
                    $asteroidCount++;
                }
            }

            if ($planetCount <= 3) {
                $stats['poorSystems']++;
                if ($asteroidCount > 0) {
                    $stats['poorSystemsWithAsteroids']++;
                }
            }
            if ($planetCount >= 8) {
                $stats['richSystems']++;
                if ($asteroidCount > 0) {
                    $stats['richSystemsWithAsteroids']++;
                }
            }
        }
    }

    return $stats;
}

// ============================================================================
// TEST SUITE
// ============================================================================

$test = new TestRunner();

echo "\n>>> Testing SectorCoordinates\n\n";

// Test: (0, 0, 0) is valid
$coord000 = new SectorCoordinates(0, 0, 0);
$test->assert(true, '(0, 0, 0) is valid');

// Test: (1, 0, 0) is invalid
$test->assertThrows(
    fn() => new SectorCoordinates(1, 0, 0),
    InvalidSectorCoordinatesException::class,
    '(1, 0, 0) is invalid (odd sum)'
);

// Test: (1, 1, 0) is valid
$coord110 = new SectorCoordinates(1, 1, 0);
$test->assert(true, '(1, 1, 0) is valid');

// Test: (2, 0, 0) is valid
$coord200 = new SectorCoordinates(2, 0, 0);
$test->assert(true, '(2, 0, 0) is valid');

// Test: getters
$test->assertEquals(2, $coord200->getX(), 'getX() returns correct value');
$test->assertEquals(0, $coord200->getY(), 'getY() returns correct value');
$test->assertEquals(0, $coord200->getZ(), 'getZ() returns correct value');

// Test: equals
$coord000b = new SectorCoordinates(0, 0, 0);
$test->assert($coord000->equals($coord000b), 'equals() returns true for same coords');
$test->assert(!$coord000->equals($coord110), 'equals() returns false for different coords');

// Test: add
$coord202 = $coord200->add(0, 0, 2);
$test->assertEquals(2, $coord202->getX(), 'add() produces correct X');
$test->assertEquals(0, $coord202->getY(), 'add() produces correct Y');
$test->assertEquals(2, $coord202->getZ(), 'add() produces correct Z');

// Test: add with invalid result
$test->assertThrows(
    fn() => $coord110->add(1, 0, 0),
    InvalidSectorCoordinatesException::class,
    'add() throws when result is invalid'
);

// Test: subtract
$diff = $coord200->subtract($coord110);
$test->assertEquals(['x' => 1, 'y' => -1, 'z' => 0], $diff, 'subtract() produces correct vector');

// Test: toArray
$arr = $coord110->toArray();
$test->assertEquals(['x' => 1, 'y' => 1, 'z' => 0], $arr, 'toArray() produces correct array');

// Test: toKey
$key = $coord110->toKey();
$test->assertEquals('1:1:0', $key, 'toKey() produces correct string');

// Test: fromKey
$coordFromKey = SectorCoordinates::fromKey('1:1:0');
$test->assert($coordFromKey->equals($coord110), 'fromKey() reconstructs correct coordinates');

// Test: fromKey with invalid key format
$test->assertThrows(
    fn() => SectorCoordinates::fromKey('invalid'),
    InvalidSectorCoordinatesException::class,
    'fromKey() throws on invalid format'
);

// Test: fromKey with invalid coordinates
$test->assertThrows(
    fn() => SectorCoordinates::fromKey('1:0:0'),
    InvalidSectorCoordinatesException::class,
    'fromKey() throws on invalid parity'
);

// Test: origin()
$origin = SectorCoordinates::origin();
$test->assert($origin->equals($coord000), 'origin() returns (0, 0, 0)');

echo "\n>>> Testing SectorGrid\n\n";

$grid = new SectorGrid();
(function () use ($test, $grid): void {
    $center = new SectorCoordinates(-8, 1, 3);
    foreach ([1, 2, 25, 26] as $radius) {
        $keys = [];
        foreach (\VonNeumannGame\Service\ReliquaryPlacement::shell($center, $radius) as $cell) {
            $keys[] = $cell->toKey();
        }
        $expected = array_map(static fn(SectorCoordinates $c) => $c->toKey(), $grid->getSectorsAtDistance($center, $radius));
        sort($keys);
        sort($expected);
        $test->assert($keys === $expected, "Reliquary search covers the entire shell exactly once at distance $radius");
    }
    $a = SectorDriftingItem::reliquary('itm_' . str_repeat('a', 24), 0.075);
    $b = SectorDriftingItem::reliquary('itm_' . str_repeat('b', 24), 0.075);
    $sector = new SectorContent($center, [$a, $b]);
    $sector->removeObjectById($a->getId());
    $test->assert($sector->getObjects() === [$b] && $b->getContainerSpace() === 0.075,
        'Two Reliquaries keep separate identities and their configured sizes');
})();

// Test: neighbor offsets
$offsets = $grid->getNeighborOffsets();
$test->assertCount(12, $offsets, 'getNeighborOffsets() returns 12 offsets');

// Test: neighbors validity and count
$neighbors = $grid->getNeighbors($coord000);
$test->assertCount(12, $neighbors, 'getNeighbors() from origin returns 12 neighbors');

// Verify all neighbors are valid
$allValid = true;
foreach ($neighbors as $n) {
    if (!($n instanceof SectorCoordinates)) {
        $allValid = false;
        break;
    }
}
$test->assert($allValid, 'all neighbors are SectorCoordinates instances');

// Verify no duplicate neighbors
$neighborKeys = array_map(fn($n) => $n->toKey(), $neighbors);
$uniqueKeys = array_unique($neighborKeys);
$test->assertEquals(count($neighborKeys), count($uniqueKeys), 'no duplicate neighbors');

// Test: distance from origin to (1, 1, 0)
$dist_000_110 = $grid->getDistance($coord000, $coord110);
$test->assertEquals(1, $dist_000_110, 'distance(0,0,0 to 1,1,0) is 1');

// Test: distance from (0, 0, 0) to itself
$dist_000_000 = $grid->getDistance($coord000, $coord000);
$test->assertEquals(0, $dist_000_000, 'distance(0,0,0 to 0,0,0) is 0');

// Test: distance to (2, 0, 0)
$dist_000_200 = $grid->getDistance($coord000, $coord200);
$test->assertEquals(2, $dist_000_200, 'distance(0,0,0 to 2,0,0) is 2');

// Test: distance to (2, 2, 0)
$coord220 = new SectorCoordinates(2, 2, 0);
$dist_000_220 = $grid->getDistance($coord000, $coord220);
$test->assertEquals(2, $dist_000_220, 'distance(0,0,0 to 2,2,0) is 2');

// Test: distance to (4, 0, 0)
$coord400 = new SectorCoordinates(4, 0, 0);
$dist_000_400 = $grid->getDistance($coord000, $coord400);
$test->assertEquals(4, $dist_000_400, 'distance(0,0,0 to 4,0,0) is 4');

// Test: getSectorsAtDistance
$sectorsAtDist0 = $grid->getSectorsAtDistance($coord000, 0);
$test->assertCount(1, $sectorsAtDist0, 'getSectorsAtDistance(0, 0) returns 1 sector');

$sectorsAtDist1 = $grid->getSectorsAtDistance($coord000, 1);
$test->assertCount(12, $sectorsAtDist1, 'getSectorsAtDistance(0, 1) returns 12 sectors');

// Test: getSectorsWithinDistance
$sectorsWithinDist0 = $grid->getSectorsWithinDistance($coord000, 0);
$test->assertCount(1, $sectorsWithinDist0, 'getSectorsWithinDistance(0, 0) returns 1 sector');

$sectorsWithinDist1 = $grid->getSectorsWithinDistance($coord000, 1);
$test->assertCount(13, $sectorsWithinDist1, 'getSectorsWithinDistance(0, 1) returns 13 sectors (1 + 12)');

echo "\n>>> Testing PlayerReferenceFrame\n\n";

// Test: reference frame at origin
$frameAtOrigin = PlayerReferenceFrame::atOrigin();
$test->assert($frameAtOrigin->getGlobalOrigin()->equals($coord000), 'atOrigin() creates frame at (0,0,0)');

// Test: reference frame at custom location
$frame110 = PlayerReferenceFrame::atGlobalCoordinates(1, 1, 0);
$test->assert($frame110->getGlobalOrigin()->equals($coord110), 'atGlobalCoordinates() creates frame at correct location');

// Test: globalToRelative
$relFromOrigin = $frameAtOrigin->globalToRelative($coord110);
$test->assertEquals(['x' => 1, 'y' => 1, 'z' => 0], $relFromOrigin, 'globalToRelative() from origin');

// Test: globalToRelative with offset frame
$relFrom110 = $frame110->globalToRelative($coord000);
$test->assertEquals(['x' => -1, 'y' => -1, 'z' => 0], $relFrom110, 'globalToRelative() from offset frame');

// Test: relativeToGlobal
$globalFromOrigin = $frameAtOrigin->relativeToGlobal(1, 1, 0);
$test->assert($globalFromOrigin->equals($coord110), 'relativeToGlobal() from origin');

$globalFrom110 = $frame110->relativeToGlobal(-1, -1, 0);
$test->assert($globalFrom110->equals($coord000), 'relativeToGlobal() from offset frame');

// Test: round-trip conversion
$coord_test = new SectorCoordinates(3, 2, 1);
$rel = $frameAtOrigin->globalToRelative($coord_test);
$globalRecovered = $frameAtOrigin->relativeToGlobal($rel['x'], $rel['y'], $rel['z']);
$test->assert($globalRecovered->equals($coord_test), 'round-trip conversion works');

echo "\n>>> Testing SectorSeedGenerator\n\n";

$seedGen = SectorSeedGenerator::forWorldSeed('test_world_seed');

// Test: generateSeed returns string
$seed1 = $seedGen->generateSeed($coord000);
$test->assert(is_string($seed1), 'generateSeed() returns string');
$test->assert(strlen($seed1) === 64, 'generateSeed() returns SHA256 (64 chars)');

// Test: determinism
$seed1_again = $seedGen->generateSeed($coord000);
$test->assertEquals($seed1, $seed1_again, 'generateSeed() is deterministic');

// Test: different coordinates produce different seeds
$seed2 = $seedGen->generateSeed($coord110);
$test->assert($seed1 !== $seed2, 'different coordinates produce different seeds');

// Test: generateNumericSeed returns integer
$numSeed = $seedGen->generateNumericSeed($coord000);
$test->assert(is_int($numSeed), 'generateNumericSeed() returns integer');
$test->assert($numSeed >= 0, 'generateNumericSeed() returns non-negative integer');

// Test: numeric seeds are deterministic
$numSeed1_again = $seedGen->generateNumericSeed($coord000);
$test->assertEquals($numSeed, $numSeed1_again, 'generateNumericSeed() is deterministic');

// Test: different world seeds produce different results
$seedGen2 = SectorSeedGenerator::forWorldSeed('different_world_seed');
$seed_diff_world = $seedGen2->generateSeed($coord000);
$test->assert($seed_diff_world !== $seed1, 'different world seeds produce different seeds');

echo "\n>>> Testing Integration Scenarios\n\n";

// Scenario: Navigate from one sector to its neighbor
$start = SectorCoordinates::origin();
$grid = new SectorGrid();
$neighbors = $grid->getNeighbors($start);
$first_neighbor = $neighbors[0];
$dist = $grid->getDistance($start, $first_neighbor);
$test->assertEquals(1, $dist, 'direct neighbor is at distance 1');

// Scenario: Multi-step navigation
$coord_multi = new SectorCoordinates(2, 2, 2);
$step1_neighbors = $grid->getNeighbors($start);
$found_match = false;
foreach ($step1_neighbors as $n) {
    $step2_neighbors = $grid->getNeighbors($n);
    if (in_array($coord_multi, $step2_neighbors, true)) {
        $found_match = true;
        break;
    }
}
// (Note: This verifies the neighbor structure is consistent, not that we can always reach any point in 2 steps)

// Scenario: Player discovering sectors relative to their origin
$player_frame = PlayerReferenceFrame::atGlobalCoordinates(10, 10, 0);
$nearby_coords = new SectorCoordinates(11, 11, 0);
$relative = $player_frame->globalToRelative($nearby_coords);
$test->assertEquals(['x' => 1, 'y' => 1, 'z' => 0], $relative, 'player sees relative coordinates');

echo "\n>>> Testing Sector Content Generation and Storage\n\n";

$contentGenerator = new SectorContentGenerator();
$contentWorldSeed = 'test_content_seed';
$generatedA = $contentGenerator->generate($coord000, $contentWorldSeed);
$generatedB = $contentGenerator->generate($coord000, $contentWorldSeed);
$generatedDifferent = $contentGenerator->generate($coord110, $contentWorldSeed);

$test->assertEquals($generatedA->toArray(), $generatedB->toArray(), 'same seed and coordinates generate the same sector content');
$test->assert($generatedA->toArray() !== $generatedDifferent->toArray(), 'different coordinates generally produce different sector content or metadata');

$constructGenerator = new SectorContentGenerator(['dormantConstruct' => ['chanceDenominator' => 1]]);
$constructSector = $constructGenerator->generate(new SectorCoordinates(20, 0, 0), 'dormant_construct_seed');
$constructObjects = array_values(array_filter(
    $constructSector->getObjects(),
    static fn($object): bool => $object instanceof DormantConstruct,
));
$test->assertCount(1, $constructObjects, 'configured sector generation can add one dormant construct');
$test->assertEquals('dormant_construct', $constructObjects[0]->getType()->value, 'dormant construct uses the public object type');
$test->assert(in_array($constructObjects[0]->getInspectionScenario(), DormantConstruct::inspectionScenarios(), true), 'generated dormant construct stores a deterministic inspection scenario');
$test->assert(in_array(DormantConstruct::INSPECTION_SCENARIO_ANATIFORM_ASTEROID_SCULPTING, DormantConstruct::inspectionScenarios(), true), 'dormant constructs include the anatiform asteroid sculpting discovery');

$blackHoleSector = findGeneratedSector(
    $contentGenerator,
    'black_hole_search_seed',
    static fn(SectorContent $sector): bool => $sector->hasBlackHole()
);
$test->assert($blackHoleSector !== null, 'deterministic search finds a black hole sector');
if ($blackHoleSector !== null) {
    $containsSolarSystem = false;
    foreach ($blackHoleSector->getObjects() as $object) {
        if ($object instanceof SolarSystem) {
            $containsSolarSystem = true;
            break;
        }
    }
    $test->assert(!$containsSolarSystem, 'a sector containing a black hole does not contain a classic solar system');
}

$test->assertEquals(
    'Ice Deut Metal Carb ' . substr(hash('sha256', 'asteroid-name:name-test-seed'), 0, 4),
    Asteroid::generatedName([
        'deuterium' => 3.0,
        'metals' => 2.0,
        'ice' => 5.0,
        'carbon_compounds' => 1.0,
    ], 'name-test-seed'),
    'asteroid generated names list resources by descending quantity before the hash',
);

$asteroidNameSector = findGeneratedSector(
    $contentGenerator,
    'asteroid_name_search_seed',
    static fn(SectorContent $sector): bool => sectorAsteroids($sector) !== []
);
$test->assert($asteroidNameSector !== null, 'deterministic search finds a generated asteroid for naming');
if ($asteroidNameSector !== null) {
    $namedAsteroids = sectorAsteroids($asteroidNameSector);
    $test->assert($namedAsteroids !== [], 'generated asteroid sector exposes asteroid objects');
    foreach ($namedAsteroids as $asteroid) {
        $test->assert(
            is_string($asteroid->getName()) && preg_match('/\A(?:Ice|Deut|Metal|Carb|Inert)(?: (?:Ice|Deut|Metal|Carb))* [a-f0-9]{4}\z/', $asteroid->getName()) === 1,
            'generated asteroids receive a short public content/hash name',
        );
    }
}

$solarSystemSector = findGeneratedSector(
    $contentGenerator,
    'solar_system_search_seed',
    static function (SectorContent $sector): bool {
        foreach ($sector->getObjects() as $object) {
            if ($object instanceof SolarSystem) {
                return true;
            }
        }
        return false;
    }
);
$test->assert($solarSystemSector !== null, 'deterministic search finds a solar system');
if ($solarSystemSector !== null) {
    foreach ($solarSystemSector->getObjects() as $object) {
        if ($object instanceof SolarSystem) {
            $test->assert($object->getPrimaryStar() instanceof Star, 'a solar system contains at least one star');
            $primaryStar = $object->getPrimaryStar();
            $test->assertEquals($primaryStar->getId(), $solarSystemSector->findObjectById($primaryStar->getId())?->getId(), 'solar system primary star can be found by object id');
            $renamedStar = $primaryStar->withWaypointBookmark('Beacon star', [
                'name' => 'Beacon star',
                'playerId' => 1,
                'playerName' => 'tester',
                'createdAt' => '2026-06-01T00:00:00+00:00',
            ]);
            $test->assert($solarSystemSector->replaceObject($renamedStar), 'solar system primary star can be replaced in sector content');
            $test->assertEquals('Beacon star', $solarSystemSector->findObjectById($primaryStar->getId())?->getName(), 'replacing a solar system star persists its bookmark name');
            break;
        }
    }
}

$asteroidStats = solarSystemAsteroidStats($contentGenerator, 'asteroid_scaling_seed');
$test->assert($asteroidStats['poorSystems'] > 0, 'asteroid scaling sample contains low-planet solar systems');
$test->assert($asteroidStats['richSystems'] > 0, 'asteroid scaling sample contains high-planet solar systems');
$poorAsteroidRate = $asteroidStats['poorSystemsWithAsteroids'] / max(1, $asteroidStats['poorSystems']);
$richAsteroidRate = $asteroidStats['richSystemsWithAsteroids'] / max(1, $asteroidStats['richSystems']);
$test->assert($richAsteroidRate > $poorAsteroidRate, 'solar systems with more planets are more likely to contain asteroids');

$binarySector = findGeneratedSector(
    $contentGenerator,
    'binary_system_search_seed',
    static function (SectorContent $sector): bool {
        foreach ($sector->getObjects() as $object) {
            if ($object instanceof SolarSystem && $object->getSecondaryStar() instanceof Star) {
                return true;
            }
        }
        return false;
    }
);
$test->assert($binarySector !== null, 'deterministic search finds a binary system');
if ($binarySector !== null) {
    foreach ($binarySector->getObjects() as $object) {
        if ($object instanceof SolarSystem && $object->getSecondaryStar() instanceof Star) {
            $test->assertCount(2, $object->getStars(), 'a binary system contains two stars');
            break;
        }
    }
}

$tmpBase = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'vng_sector_tests_' . bin2hex(random_bytes(4));
$repository = new SectorFileRepository($tmpBase);
$negativeCoordinates = new SectorCoordinates(-2, 0, 0);
$negativePath = $repository->getPath($negativeCoordinates);
$test->assert(str_contains($negativePath, 'n2'), 'negative coordinates produce a safe file path');
$test->assert(!str_contains(basename($negativePath), '-'), 'negative coordinate file names do not contain raw minus signs');

$roundTripSector = $contentGenerator->generate($negativeCoordinates, 'round_trip_seed');
$repository->save($roundTripSector);
$loadedRoundTrip = $repository->load($negativeCoordinates);
$expectedLoadedRoundTrip = SectorContent::fromDescriptor($roundTripSector->toDescriptor(), 'loaded');
$test->assertEquals($expectedLoadedRoundTrip->toArray(), $loadedRoundTrip->toArray(), 'JSON write then read restores descriptors without mineable stocks');

$constructRoundTripCoordinates = new SectorCoordinates(-4, 0, 0);
$constructRoundTripSector = new SectorContent($constructRoundTripCoordinates, [
    new DormantConstruct('roundtrip-dormant-construct'),
]);
$repository->save($constructRoundTripSector);
$loadedConstructRoundTrip = $repository->load($constructRoundTripCoordinates);
$test->assert($loadedConstructRoundTrip->findObjectById('roundtrip-dormant-construct') instanceof DormantConstruct, 'sector storage preserves dormant construct objects');

$mannySector = new SectorContent($coord000, [
    new SectorManny(SectorManny::objectIdForUid('mny_test'), 'manny-test', 'mny_test', SectorManny::STATE_ABANDONED),
]);
$repository->save($mannySector);
$loadedMannySector = $repository->load($coord000);
$expectedLoadedMannySector = SectorContent::fromArray($mannySector->toArray(), 'loaded');
$test->assertEquals($expectedLoadedMannySector->toArray(), $loadedMannySector->toArray(), 'sector storage preserves abandoned Manny objects');

$legacyDetachedCoordinates = new SectorCoordinates(-6, 0, 0);
$legacyDetachedSector = new SectorContent($legacyDetachedCoordinates, [
    new DormantConstruct('legacy-cleanup-kept-object'),
]);
$repository->save($legacyDetachedSector);
$legacyDetachedPath = $repository->getPath($legacyDetachedCoordinates);
$legacyDetachedData = json_decode((string) file_get_contents($legacyDetachedPath), true, 512, JSON_THROW_ON_ERROR);
$legacyDetachedData['detachedContainers'] = [];
$legacyDetachedData['hiddenDetachedContainers'] = [];
$legacyDetachedData['planetDroppedContainers'] = [];
$legacyDetachedData['objects'][] = ['id' => 'legacy-detached-object', 'type' => 'detached_container'];
file_put_contents($legacyDetachedPath, json_encode($legacyDetachedData, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
$legacyDetachedRejected = false;
$legacyDetachedRejectionMessage = '';
try {
    $repository->load($legacyDetachedCoordinates);
} catch (SectorStorageException $error) {
    $legacyDetachedRejected = true;
    $legacyDetachedRejectionMessage = $error->getMessage();
}
$test->assert($legacyDetachedRejected, 'sector storage rejects legacy detached-container JSON instead of ignoring it');
$test->assert(str_contains($legacyDetachedRejectionMessage, 'cleanup-legacy-detached-container-json.php'), 'legacy detached-container rejection names the required cleanup script');
$legacyDetachedDryRun = cleanupLegacyDetachedContainerJson($tmpBase, true);
$test->assertEquals(1, $legacyDetachedDryRun['filesChanged'], 'legacy detached-container cleanup dry-run detects the affected sector');
$test->assertEquals(3, $legacyDetachedDryRun['collectionsRemoved'], 'legacy detached-container cleanup detects empty historical collections');
$test->assertEquals(1, $legacyDetachedDryRun['objectReferencesRemoved'], 'legacy detached-container cleanup detects object-list references');
$test->assertThrows(
    static fn() => $repository->load($legacyDetachedCoordinates),
    SectorStorageException::class,
    'legacy detached-container cleanup dry-run leaves the sector untouched',
);
$legacyDetachedCleanup = cleanupLegacyDetachedContainerJson($tmpBase);
$test->assertEquals(1, $legacyDetachedCleanup['filesChanged'], 'legacy detached-container cleanup rewrites the affected sector');
$cleanedLegacyDetachedData = json_decode((string) file_get_contents($legacyDetachedPath), true, 512, JSON_THROW_ON_ERROR);
$test->assert(!array_key_exists('detachedContainers', $cleanedLegacyDetachedData), 'legacy detached-container cleanup removes detachedContainers');
$test->assert(!array_key_exists('hiddenDetachedContainers', $cleanedLegacyDetachedData), 'legacy detached-container cleanup removes hiddenDetachedContainers');
$test->assert(!array_key_exists('planetDroppedContainers', $cleanedLegacyDetachedData), 'legacy detached-container cleanup removes planetDroppedContainers');
$test->assertEquals(0, count(array_filter(
    $cleanedLegacyDetachedData['objects'] ?? [],
    static fn(mixed $object): bool => is_array($object) && ($object['type'] ?? null) === 'detached_container',
)), 'legacy detached-container cleanup removes detached_container objects');
$test->assert($repository->load($legacyDetachedCoordinates)->findObjectById('legacy-cleanup-kept-object') instanceof DormantConstruct, 'cleaned sector remains readable and preserves ordinary objects');
$legacyDetachedCleanupRerun = cleanupLegacyDetachedContainerJson($tmpBase);
$test->assertEquals(0, $legacyDetachedCleanupRerun['filesChanged'], 'legacy detached-container cleanup is idempotent');

$hiddenContainerA = new SectorDetachedContainer(
    'detached-container-cache-a',
    'Cache A',
    SectorDetachedContainer::MODE_HIDDEN_ON_ASTEROID,
    1,
    1,
    1,
    'cache-rock',
    1.0,
    'kg',
    '2026-01-01T00:00:00+00:00',
    ['resources' => ['metals' => 0.3]],
);
$hiddenContainerB = $hiddenContainerA->withPayload(['resources' => ['metals' => 0.2]]);
$duplicateHiddenSector = SectorContent::fromArray([
    'coordinates' => $coord000->toArray(),
    'objects' => [],
    'hiddenDetachedContainers' => [
        $hiddenContainerA->toArray(),
        $hiddenContainerB->toArray(),
    ],
]);
$test->assertCount(1, $duplicateHiddenSector->hiddenDetachedContainersForObject('cache-rock'), 'loading sector content deduplicates hidden detached containers by id');
$test->assertEquals(0.3, $duplicateHiddenSector->findHiddenDetachedContainerById('detached-container-cache-a')?->toArray()['payload']['resources']['metals'] ?? null, 'deduplicated hidden detached containers preserve the highest stored resource amount');

$hiddenContainerC = $hiddenContainerA->withPayload(['resources' => ['metals' => 0.35]]);
$duplicateHiddenSector->addHiddenDetachedContainer($hiddenContainerC);
$test->assertCount(1, $duplicateHiddenSector->hiddenDetachedContainersForObject('cache-rock'), 'adding the same hidden detached container id replaces the existing entry');
$hiddenContainerD = $hiddenContainerA->withPayload(['resources' => ['metals' => 0.4]]);
$test->assert($duplicateHiddenSector->replaceDetachedContainer($hiddenContainerD), 'replacing a hidden detached container succeeds');
$test->assertCount(1, $duplicateHiddenSector->hiddenDetachedContainersForObject('cache-rock'), 'replacing a hidden detached container does not duplicate it');
$test->assertEquals(0.4, $duplicateHiddenSector->findHiddenDetachedContainerById('detached-container-cache-a')?->toArray()['payload']['resources']['metals'] ?? null, 'replacing a hidden detached container updates its payload');
$removedHiddenContainer = $duplicateHiddenSector->removeHiddenDetachedContainerById('detached-container-cache-a');
$test->assert($removedHiddenContainer instanceof SectorDetachedContainer, 'removing a hidden detached container returns the removed object');
$test->assertCount(0, $duplicateHiddenSector->hiddenDetachedContainersForObject('cache-rock'), 'removing a hidden detached container removes all duplicates for that id');

$auditBase = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'vng_detached_container_audit_' . bin2hex(random_bytes(4));
$auditRepository = new SectorFileRepository($auditBase);
$auditCoordinatesA = new SectorCoordinates(20, 0, 0);
$auditCoordinatesB = new SectorCoordinates(22, 0, 0);
$auditContainer = new SectorDetachedContainer(
    'detached-container-audit',
    'Audit container',
    SectorDetachedContainer::MODE_DRIFTING,
    1,
    1,
    1,
    null,
    1.0,
    'earth_container_equivalent',
    '2026-01-01T00:00:00+00:00',
    [
        'sourceContainerId' => 'container-itm_audit',
        'container' => ['id' => 'container-itm_audit'],
        'containerItem' => ['uid' => 'itm_audit', 'type' => 'additional_container'],
        'resources' => [],
        'items' => [],
    ],
);
$auditRepository->save(new SectorContent($auditCoordinatesA, [], detachedContainers: [$auditContainer]));
$auditRepository->save(new SectorContent($auditCoordinatesB, [], detachedContainers: [$auditContainer]));
foreach ([$auditCoordinatesA, $auditCoordinatesB] as $auditCoordinates) {
    $auditPath = $auditRepository->getPath($auditCoordinates);
    $auditData = json_decode((string) file_get_contents($auditPath), true, 512, JSON_THROW_ON_ERROR);
    $auditData['detachedContainers'] = [$auditContainer->toArray()];
    file_put_contents($auditPath, json_encode($auditData, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
}
$auditReport = (new DetachedContainerJsonAuditService())->audit($auditBase);
$test->assertEquals(2, $auditReport['filesScanned'], 'detached-container audit scans every sector JSON file');
$test->assertEquals(2, $auditReport['containersScanned'], 'detached-container audit counts raw container entries');
$test->assertEquals(1, $auditReport['summary']['duplicate_container_id'] ?? 0, 'detached-container audit detects duplicate ids across sector files');

$incompletePath = $auditRepository->getPath($auditCoordinatesB);
$incompleteData = json_decode((string) file_get_contents($incompletePath), true, 512, JSON_THROW_ON_ERROR);
$incompleteData['detachedContainers'][0]['id'] = 'detached-container-incomplete';
$incompleteData['detachedContainers'][0]['payload'] = ['sourceContainerId' => 'container-itm_audit'];
file_put_contents($incompletePath, json_encode($incompleteData, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
$incompleteReport = (new DetachedContainerJsonAuditService())->audit($auditBase);
$test->assert(($incompleteReport['summary']['incomplete_payload'] ?? 0) >= 4, 'detached-container audit reports incomplete snapshot payload fields');
$test->assertEquals(1, $incompleteReport['summary']['source_container_uid_collision'] ?? 0, 'detached-container audit detects one source container uid mapped to different detached ids');

$serviceBase = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'vng_sector_service_tests_' . bin2hex(random_bytes(4));
$serviceRepository = new SectorFileRepository($serviceBase);
$sectorServicePdo = new \PDO('sqlite::memory:');
(new \VonNeumannGame\Database\SchemaInitializer('sqlite'))->initialize($sectorServicePdo);
$service = new SectorService($serviceRepository, $contentGenerator, 'service_seed', $sectorServicePdo, $grid);
$createdOrigin = $service->getOrCreateSector($coord000);
$test->assert($serviceRepository->exists($coord000), 'a missing sector is generated then saved');
$creationLog = $service->getCreatedSectorKeys();
$test->assertEquals($coord000->toKey(), $creationLog[0] ?? null, 'getOrCreateSector creates the requested sector before missing neighbors');
$test->assertCount(13, $creationLog, 'creating direct missing neighbors does not recurse infinitely');

$loadedExisting = $service->getOrCreateSector($coord000);
$test->assertEquals('loaded', $loadedExisting->getSource(), 'an existing sector is loaded from storage');
$test->assertCount(13, $service->getCreatedSectorKeys(), 'an existing sector is not regenerated');
$test->assert($createdOrigin->getCoordinates()->equals($loadedExisting->getCoordinates()), 'loaded sector has the requested coordinates');
$firstDriftingMissile = $service->addDriftingItem($coord000, 'others-jettison-test-1', 'missile', 'Missile', 0.05);
$test->assertEquals(1, $firstDriftingMissile->getQuantity(), 'first Others jettison creates a drifting missile');
$replayedDriftingMissile = $service->addDriftingItem($coord000, 'others-jettison-test-1', 'missile', 'Missile', 0.05);
$test->assertEquals(1, $replayedDriftingMissile->getQuantity(), 'replaying a sector jettison effect does not duplicate the missile');
$secondDriftingMissile = $service->addDriftingItem($coord000, 'others-jettison-test-2', 'missile', 'Missile', 0.05);
$test->assertEquals(2, $secondDriftingMissile->getQuantity(), 'separate Others jettisons accumulate in the drifting missile stack');
$test->assertEquals(2, $serviceRepository->load($coord000)->findObjectById(SectorDriftingItem::objectIdForItemType('missile'))?->getQuantity(), 'drifting missile stack survives a sector reload');

echo "\n>>> Testing asteroid trajectory calculators\n\n";

$universeConfig = json_decode((string) file_get_contents(__DIR__ . '/../config/universe.json'), true, 512, JSON_THROW_ON_ERROR);
$calibrationStocks = (new PlanetResourceStockCalculator($universeConfig))->calculate(
    '374af15d3c5787eeeff1', 'ocean', 1.710731, 1.122441, true, 0.495065, [],
);
$test->assertEquals(4, count($calibrationStocks), 'planet stock calculator emits the four canonical resources');
$test->assert(abs(array_sum($calibrationStocks) - 301780.0589) < 0.00011, 'planet stock calibration preserves the exact recoverable volume after rounding');
$dormantAuxiliary = DormantConstruct::fromOthersAuxiliary('aux_test');
$test->assertEquals(5.0, $dormantAuxiliary->getResourceAmounts()['metals'] ?? null, 'dormant Others auxiliary contains exactly 5 ECE of metals');
$test->assertEquals(0.01, $dormantAuxiliary->getResourceAmounts()['deuterium'] ?? null, 'dormant Others auxiliary contains exactly 0.01 ECE of deuterium');
$destroyedAuxiliary = DormantConstruct::fromOthersAuxiliary('aux_test', true);
$test->assertEquals(0.02, $destroyedAuxiliary->getResourceAmounts()['deuterium'] ?? null, 'destroyed Others auxiliary wreck contains exactly 0.02 ECE of deuterium');
$mothershipWreck = DormantConstruct::fromOthersMothership('mother_private_source', [
    'deuterium' => 12.5,
    'metals' => 8000.0,
    'ice' => 400.0,
    'carbon_compounds' => 1200.0,
]);
$sameMothershipWreck = DormantConstruct::fromOthersMothership('mother_private_source');
$test->assertEquals($mothershipWreck->getId(), $sameMothershipWreck->getId(), 'Others mothership wreck factory produces a stable object id');
$test->assert(!str_contains($mothershipWreck->getId(), 'mother_private_source'), 'Others mothership wreck id does not expose the source ship id');
$test->assertEquals('others-mothership-wreck-' . substr(hash('sha256', 'others-mothership-wreck|mother_private_source'), 0, 20), $mothershipWreck->getId(), 'Others mothership wreck id follows the canonical hash derivation');
$restoredMothershipWreck = DormantConstruct::fromArray($mothershipWreck->toArray());
$test->assertEquals($mothershipWreck->toArray(), $restoredMothershipWreck->toArray(), 'Others mothership wreck serialization preserves subtype, scenario, dimensions and resources');
$test->assertEquals(DormantConstruct::SUBTYPE_OTHERS_MOTHERSHIP_WRECK, $restoredMothershipWreck->getSubtype(), 'Others mothership wreck factory persists its canonical subtype');
$test->assertEquals(DormantConstruct::INSPECTION_SCENARIO_RELATIVISTIC_PATH_CLEARING, $restoredMothershipWreck->getInspectionScenario(), 'Others mothership wreck factory persists its inspection scenario');
$test->assertEquals(DormantConstruct::OTHERS_MOTHERSHIP_WRECK_MASS_KG, $restoredMothershipWreck->getMass(), 'Others mothership wreck factory uses its canonical mass');
$test->assertEquals(DormantConstruct::OTHERS_MOTHERSHIP_WRECK_RADIUS_METERS, $restoredMothershipWreck->getRadius(), 'Others mothership wreck factory uses its canonical radius');
$test->assert(in_array(DormantConstruct::INSPECTION_SCENARIO_RELATIVISTIC_PATH_CLEARING, DormantConstruct::inspectionScenarios(), true), 'relativistic path clearing is a valid dormant construct inspection scenario');
$test->assert(!in_array(DormantConstruct::INSPECTION_SCENARIO_RELATIVISTIC_PATH_CLEARING, DormantConstruct::generatableInspectionScenarios(), true), 'relativistic path clearing is excluded from randomly generated dormant construct scenarios');

$gameplayConfig = json_decode((string) file_get_contents(__DIR__ . '/../config/gameplay.json'), true, 512, JSON_THROW_ON_ERROR);
$trajectoryConfig = $gameplayConfig['asteroidTrajectories'];
[$minimumAsteroidMass, $maximumAsteroidMass] = $universeConfig['asteroids']['massRange'];
$kinematics = new TrajectoryKinematicsCalculator(
    (float) $minimumAsteroidMass,
    (float) $maximumAsteroidMass,
    (float) $trajectoryConfig['maximumTargetSpeedC'],
    (int) $trajectoryConfig['minimumAccelerationDurationSeconds'],
    (int) $trajectoryConfig['maximumAccelerationDurationSeconds'],
);
$test->assertEquals(7200, $kinematics->accelerationDurationSeconds((float) $minimumAsteroidMass, 0.5), 'minimum asteroid mass reaches 0.5c in exactly two hours');
$test->assertEquals(259200, $kinematics->accelerationDurationSeconds((float) $maximumAsteroidMass, 0.5), 'maximum asteroid mass reaches 0.5c in exactly 72 hours');
$test->assertEquals(1, $kinematics->accelerationDurationSeconds((float) $minimumAsteroidMass, 0.000001), 'very low target speeds respect the technical duration floor');
$test->assert(abs($kinematics->currentSpeedC(0.5, 3600, 7200) - 0.25) < 1.0e-12, 'public speed progresses linearly during acceleration');
$test->assertThrows(fn() => $kinematics->accelerationDurationSeconds((float) $minimumAsteroidMass, 0.500001), \InvalidArgumentException::class, 'target speeds above 0.5c are rejected');

$energy = new RelativisticEnergyCalculator();
$halfCEnergy = $energy->kineticEnergyJoules((float) $minimumAsteroidMass, 0.5);
$test->assert($halfCEnergy > 0.0 && is_finite($halfCEnergy), 'relativistic impact energy is finite and positive at 0.5c');
$test->assertEquals(0.0, $energy->kineticEnergyJoules((float) $minimumAsteroidMass, 0.0), 'relativistic impact energy is zero at rest');

$revolutions = new RevolutionCalculator($trajectoryConfig['revolutionDurations'], (float) $trajectoryConfig['occultationWindowFraction']);
$test->assertEquals(21600, $revolutions->durationSeconds(0.45), 'revolution table includes the 0.45 solar-mass boundary');
$test->assertEquals(28800, $revolutions->durationSeconds(0.450001), 'revolution table advances immediately above a mass boundary');
$test->assertEquals(129600, $revolutions->durationSeconds(17.0), 'revolution table uses 36 hours above 16 solar masses');
$test->assertEquals(3, $revolutions->plannedRevolutions(259200, 86400), 'planned revolutions use the configured narrative period');
$test->assertEquals(2, $revolutions->completedRevolutions(172800, 86400, 3), 'completed revolutions are derived rather than persisted');
$test->assertEquals(
    $revolutions->isOcculted('atr-deterministic', 12345, 43200),
    $revolutions->isOcculted('atr-deterministic', 12345, 43200),
    'occultation is deterministic for a trajectory phase',
);

$capture = new CaptureCalculator(
    (int) $trajectoryConfig['capture']['penaltyPercentPerStep'],
    (float) $trajectoryConfig['capture']['minimumPlanetMassEarth'],
);
$test->assertEquals(100, $capture->chancePercent(0), 'first eligible capture attempt has 100 percent chance');
$test->assertEquals(0, $capture->chancePercent(10), 'capture chance reaches zero after ten penalty steps');
$captureCandidates = [
    ['id' => 'star-b', 'type' => 'star', 'mass' => 2.0],
    ['id' => 'planet-heavy', 'type' => 'planet', 'mass' => 3.0],
    ['id' => 'planet-light', 'type' => 'planet', 'mass' => 2.999],
];
$firstCapture = $capture->resolve('atr-capture', 1, '1:1:0', 0, $captureCandidates);
$secondCapture = $capture->resolve('atr-capture', 1, '1:1:0', 0, array_reverse($captureCandidates));
$test->assertEquals($firstCapture, $secondCapture, 'capture choice is deterministic and independent of candidate input order');
$blackHoleCapture = $capture->resolve('atr-hole', 9, '2:0:0', 10, [
    ['id' => 'star-a', 'type' => 'star', 'mass' => 40.0],
    ['id' => 'hole-a', 'type' => 'black_hole', 'mass' => 3.0],
]);
$test->assertEquals('hole-a', $blackHoleCapture['id'] ?? null, 'black holes capture regardless of the current probability');

$impactSource = (new Asteroid('impact-source', null, 'iron', ['iron'], 'small', 0.000001, 0.001))->withDeuteriumEngine();
$impactResolver = new ImpactDamageResolver();
$starImpact = $impactResolver->resolve(
    $impactSource,
    new Star('impact-star', null, 'G', 1.0, 5778, 1.0, 1.0),
    0.5,
    new DeterministicRandom('impact-star'),
);
$test->assertEquals('no_effect', $starImpact['outcome'] ?? null, 'stellar impacts always have no effect on the star');
$test->assertEquals(true, $starImpact['sourceDestroyed'] ?? null, 'stellar impacts vaporize the source asteroid');
$gentleAsteroidImpact = $impactResolver->resolve(
    $impactSource,
    new Asteroid('impact-target', null, 'iron', ['iron'], 'large', 0.02, 0.2),
    0.000000001,
    new DeterministicRandom('impact-merge'),
);
$test->assertEquals('merged', $gentleAsteroidImpact['outcome'] ?? null, 'sub-disruption asteroid impacts merge both bodies');
$test->assertEquals(0.0, $gentleAsteroidImpact['unrecoverableMassFraction'] ?? null, 'asteroid fusion preserves the combined mass');

$ordinaryAsteroid = new Asteroid('ordinary-rock', 'Ordinary rock', 'iron', ['iron'], 'small', 0.000001, 0.001);
$test->assert(!array_key_exists('distinctiveFeature', $ordinaryAsteroid->toArray()), 'ordinary asteroids omit the optional distinctive feature');
$duckAsteroid = $ordinaryAsteroid->sculptedInTheShapeOfADuck();
$test->assertEquals(Asteroid::DISTINCTIVE_FEATURE_DUCK_SCULPTURE, $duckAsteroid->toArray()['distinctiveFeature'] ?? null, 'anatiform sculpting persists the public duck-shaped feature');
$test->assertEquals(Asteroid::DISTINCTIVE_FEATURE_DUCK_SCULPTURE, Asteroid::fromArray($duckAsteroid->toArray())->getDistinctiveFeature(), 'duck-shaped asteroid feature survives sector serialization');
$test->assertEquals(Asteroid::DISTINCTIVE_FEATURE_DUCK_SCULPTURE, $duckAsteroid->withResourceAmounts(['metals' => 0.5])->getDistinctiveFeature(), 'mining-compatible resource updates preserve duck sculpting');
$test->assertEquals(Asteroid::DISTINCTIVE_FEATURE_DUCK_SCULPTURE, $duckAsteroid->withDeuteriumEngine()->getDistinctiveFeature(), 'deuterium motorization preserves duck sculpting');

$materials = new MaterialDistributionCalculator();
$test->assert(abs($materials->unrecoverableMassFraction(0.01) - (0.005 / 1.01)) < 1.0e-12, 'material loss is exact at effective ratio 0.01');
$test->assert(abs($materials->unrecoverableMassFraction(0.1) - (0.05 / 1.1)) < 1.0e-12, 'material loss is exact at effective ratio 0.1');
$test->assertEquals(0.25, $materials->unrecoverableMassFraction(1.0), 'material loss is 25 percent at effective ratio 1');
$test->assert($materials->unrecoverableMassFraction(1000000.0) < 0.5 && $materials->unrecoverableMassFraction(1000000.0) > 0.499, 'material loss approaches 50 percent without reaching it');
$distributed = $materials->distribute(12.3456, 10, new DeterministicRandom('material-distribution'));
$test->assertEquals(12.3456, round(array_sum($distributed), 4), 'fragment rounding preserves the exact recoverable total');
$test->assertEquals(
    $distributed,
    $materials->distribute(12.3456, 10, new DeterministicRandom('material-distribution')),
    'fragment material distribution is deterministic',
);

$migrationBase = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'vng_asteroid_format_migration_' . bin2hex(random_bytes(4));
$migrationSectorDirectory = $migrationBase . '/sectors/x_p0/y_p0/z_p0';
mkdir($migrationSectorDirectory, 0775, true);
$migrationPath = $migrationSectorDirectory . '/sector_p0_p0_p0.json';
$legacyMotorized = (new Asteroid('legacy-motorized', null, 'iron', ['iron'], 'small', 0.000001, 0.001))->toArray();
$legacyMotorized['motorized'] = true;
unset($legacyMotorized['motorFuelStatus']);
$alreadyMigrated = (new Asteroid('already-migrated', null, 'iron', ['iron'], 'small', 0.000001, 0.001))
    ->withDeuteriumEngine()
    ->toArray();
$legacyPlain = (new Asteroid('legacy-plain', null, 'iron', ['iron'], 'small', 0.000001, 0.001))->toArray();
file_put_contents($migrationPath, json_encode(['objects' => [$legacyMotorized, $alreadyMigrated, $legacyPlain]], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
$formatMigration = new SectorAsteroidFormatMigration();
$migrationReport = $formatMigration->migrate($migrationBase);
$test->assertEquals(1, $migrationReport['asteroidsChanged'], 'sector migration fills only legacy motorized asteroid fuel state');
$migratedSectorData = json_decode((string) file_get_contents($migrationPath), true, 512, JSON_THROW_ON_ERROR);
$test->assertEquals('full', $migratedSectorData['objects'][0]['motorFuelStatus'] ?? null, 'legacy motorized asteroids migrate with a full tank');
$test->assert(!array_key_exists('motorFuelStatus', $migratedSectorData['objects'][2]), 'non-motorized asteroids do not receive a fuel status');
$secondMigrationReport = $formatMigration->migrate($migrationBase);
$test->assertEquals(0, $secondMigrationReport['filesChanged'], 'sector asteroid format migration is idempotent');
$test->assertThrows(
    fn() => Asteroid::fromArray($legacyMotorized),
    \InvalidArgumentException::class,
    'application deserialization rejects legacy motorized asteroids instead of applying a fallback',
);

$engineMigrationBase = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'vng_engine_space_migration_' . bin2hex(random_bytes(4));
$engineMigrationDirectory = $engineMigrationBase . '/sectors/x_p0/y_p0/z_p0';
mkdir($engineMigrationDirectory, 0775, true);
$engineMigrationPath = $engineMigrationDirectory . '/sector_p0_p0_p0.json';
$legacyEnginePayload = [
    'objects' => [
        [
            'id' => 'drifting-item-deuterium_engine',
            'type' => 'drifting_item',
            'itemType' => 'deuterium_engine',
            'containerSpace' => 0.06,
        ],
        [
            'id' => 'drifting-item-steel_bar',
            'type' => 'drifting_item',
            'itemType' => 'steel_bar',
            'containerSpace' => 0.01,
        ],
    ],
];
file_put_contents($engineMigrationPath, json_encode($legacyEnginePayload, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
$engineSpaceMigration = new DeuteriumEngineContainerSpaceMigration();
$engineDryRun = $engineSpaceMigration->migrateSectorFiles($engineMigrationBase, true);
$test->assertEquals(1, $engineDryRun['driftingItemsChanged'], 'deuterium engine migration dry-run detects legacy drifting engines');
$enginePayloadAfterDryRun = json_decode((string) file_get_contents($engineMigrationPath), true, 512, JSON_THROW_ON_ERROR);
$test->assertEquals(0.06, $enginePayloadAfterDryRun['objects'][0]['containerSpace'] ?? null, 'deuterium engine migration dry-run does not write sector files');
$engineMigrationReport = $engineSpaceMigration->migrateSectorFiles($engineMigrationBase);
$test->assertEquals(1, $engineMigrationReport['filesChanged'], 'deuterium engine migration rewrites the affected sector file');
$migratedEnginePayload = json_decode((string) file_get_contents($engineMigrationPath), true, 512, JSON_THROW_ON_ERROR);
$test->assertEquals(0.05, $migratedEnginePayload['objects'][0]['containerSpace'] ?? null, 'deuterium engine migration lowers legacy drifting-item space');
$test->assertEquals(0.01, $migratedEnginePayload['objects'][1]['containerSpace'] ?? null, 'deuterium engine migration preserves other drifting items');
$test->assertEquals(0, $engineSpaceMigration->migrateSectorFiles($engineMigrationBase)['filesChanged'], 'deuterium engine sector migration is idempotent');
$activeTaskPayload = [
    'output' => ['type' => 'deuterium_engine', 'containerSpace' => 0.06],
    'target' => ['type' => 'drifting_item', 'itemType' => 'deuterium_engine', 'containerSpace' => 0.06],
    'reservedCargoType' => 'deuterium_engine',
    'reservedCargoSpace' => 0.06,
];
$test->assertEquals(3, $engineSpaceMigration->normalizeJsonPayload($activeTaskPayload), 'deuterium engine migration updates active-task JSON values');
$test->assertEquals(0.05, $activeTaskPayload['output']['containerSpace'] ?? null, 'deuterium engine migration updates active-task output space');
$test->assertEquals(0.05, $activeTaskPayload['target']['containerSpace'] ?? null, 'deuterium engine migration updates drifting-item task targets');
$test->assertEquals(0.05, $activeTaskPayload['reservedCargoSpace'] ?? null, 'deuterium engine migration updates active-task reservation space');

removeDirectory($tmpBase);
removeDirectory($serviceBase);
removeDirectory($auditBase);
removeDirectory($migrationBase);
removeDirectory($engineMigrationBase);

// Print summary
require __DIR__ . '/Support/TransferLoadPlannerTests.php';
require __DIR__ . '/Support/MineableObjectStockAuditTests.php';
require __DIR__ . '/Support/MineableObjectStockRepositoryTests.php';
require __DIR__ . '/Support/MineableSectorPublicationTests.php';
require __DIR__ . '/Support/ForgottenMannyTests.php';
require __DIR__ . '/Support/MineableLifecycleTests.php';
require __DIR__ . '/Support/MiningAtomicTests.php';
require __DIR__ . '/Support/MiningCapacityTests.php';
require __DIR__ . '/Support/ProbeLossTests.php';
require __DIR__ . '/Support/MiningRetryTests.php';
require __DIR__ . '/Support/CraftingRetryTests.php';
require __DIR__ . '/Support/CraftingBatchTests.php';
require __DIR__ . '/Support/FailedMannyRecallTests.php';
require __DIR__ . '/Support/MineableStockMigrationTests.php';
require __DIR__ . '/Support/MineableCutoverTests.php';
require __DIR__ . '/Support/ProbeLootingAccessTests.php';
$lootingAccessDb = new \PDO('sqlite::memory:', options: [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC]);
(new \VonNeumannGame\Database\SchemaInitializer('sqlite'))->initialize($lootingAccessDb);
$lootingAccessDb->exec('PRAGMA foreign_keys=ON');
$runProbeLootingAccessTests($lootingAccessDb, static fn(bool $ok, string $message) => $test->assert($ok, $message));
require __DIR__ . '/Support/ProbeInspectionTests.php';
require_once __DIR__ . '/Support/StorageTestPdo.php';
require __DIR__ . '/Support/ProbeLootingStorageTests.php';
$lootingStorageDb = new \StorageTestPdo(new \PDO('sqlite::memory:', options: [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC]));
(new \VonNeumannGame\Database\SchemaInitializer('sqlite'))->initialize($lootingStorageDb);
$runProbeLootingStorageTests($lootingStorageDb, static fn(bool $ok, string $message) => $test->assert($ok, $message));
require __DIR__ . '/Support/ProbeLootingTransferTests.php';
$lootingTransferDb = new \PDO('sqlite::memory:', options: [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC]);
(new \VonNeumannGame\Database\SchemaInitializer('sqlite'))->initialize($lootingTransferDb);
$runProbeLootingTransferTests($lootingTransferDb, static fn(bool $ok, string $message) => $test->assert($ok, $message));
require __DIR__ . '/Support/StorageRetryTests.php';
$storageRetryDb = new \MiningRetryFaultPdo();
(new \VonNeumannGame\Database\SchemaInitializer('sqlite'))->initialize($storageRetryDb);
$runStorageRetryTests($storageRetryDb, static fn(bool $ok, string $message) => $test->assert($ok, $message));
$test->printSummary();
exit($test->getStatus());
