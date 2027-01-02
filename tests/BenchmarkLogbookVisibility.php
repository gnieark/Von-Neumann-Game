<?php

declare(strict_types=1);

use VonNeumannGame\Database\DatabaseConfig;
use VonNeumannGame\Database\DatabaseConnectionFactory;
use VonNeumannGame\Database\SchemaInitializer;
use VonNeumannGame\Domain\ScutRelay;
use VonNeumannGame\Repository\NeumannProbeRepository;
use VonNeumannGame\Repository\ProbeLogbookRepository;
use VonNeumannGame\Sector\SectorCoordinates;
use VonNeumannGame\Sector\SectorGrid;

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/Support/StorageTestPdo.php';
require __DIR__ . '/Support/LogbookSharingFixture.php';

$http = in_array('--http', $argv, true);
$reference = in_array('--reference', $argv, true);
$args = array_values(array_diff(array_slice($argv, 1), ['--http', '--reference']));
if ($args === []) {
    $connection = new PDO('sqlite::memory:', options: [PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $connection->exec('PRAGMA foreign_keys=ON');
} elseif (count($args) === 1 && str_starts_with($args[0], '--mysql-config=')) {
    $config = DatabaseConfig::fromFile(substr($args[0], 15));
    if ($config->driver !== 'mysql') {
        throw new InvalidArgumentException('Expected a MariaDB configuration.');
    }
    $connection = (new DatabaseConnectionFactory($config, dirname(__DIR__)))->create();
    $connection->exec('SET SESSION query_cache_type = OFF');
} else {
    throw new InvalidArgumentException('Usage: php tests/BenchmarkLogbookVisibility.php [--http [--reference]] [--mysql-config=PATH]');
}

function verify(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function seedCoverage(PDO $db): void
{
    $db->exec("INSERT INTO scut_networks (id, name, created_at, updated_at) VALUES (1, 'A', 't', 't'), (2, 'B', 't', 't')");
    $grid = new SectorGrid();
    foreach ([1 => -8, 2 => 8, 3 => 10] as $relay => $x) {
        $network = $relay === 1 ? 1 : 2;
        $db->exec("INSERT INTO scut_relays (id, sector_x, sector_y, sector_z, status, network_id, created_at, updated_at)
            VALUES ($relay, $x, 0, 0, 'on', $network, 't', 't')");
        $sectors = $grid->getSectorsWithinDistance(new SectorCoordinates($x, 0, 0), ScutRelay::RADIUS_SECTORS);
        foreach (array_chunk($sectors, 500) as $chunk) {
            $values = [];
            foreach ($chunk as $s) {
                $values[] = "($network, $relay, {$s->getX()}, {$s->getY()}, {$s->getZ()})";
            }
            $db->exec('INSERT INTO scut_covered_sectors (scut_network_id, scut_relay_id, sector_x, sector_y, sector_z)
                VALUES ' . implode(',', $values));
        }
    }
}

/** All N drones are local and on A+B. Their default probes are outside B. */
function seedJournals(StorageTestPdo $db, int $n, int $owners, int $pages): array
{
    // Reserve id 10001 for the authenticated reader across HTTP runs.
    $db->exec('DELETE FROM probe_logbook_pages');
    $db->exec('DELETE FROM neumann_probes WHERE id < 10001');
    $db->exec('DELETE FROM players WHERE id < 10001');
    $players = $probes = $expected = [];
    for ($i = 1; $i <= $owners; ++$i) {
        $home = $n + $i;
        $x = $i % 7 === 0 ? -30 : -16;
        $players[] = "($i, 'Owner$i', $home, 't', 't')";
        $probes[] = "($home, $i, 'Home$i', $x, 0, 0, 'idle', 't', 't', 't')";
    }
    for ($i = 1; $i <= $n; ++$i) {
        $player = $owners === 1 ? 1 : $i;
        $probes[] = "($i, $player, 'Drone$i', 0, 0, 0, 'idle', 't', 't', 't')";
        $expected[$i] = $i % 5 !== 0 && $player % 7 !== 0;
    }
    $db->exec('INSERT INTO players (id, username, default_probe_id, created_at, updated_at) VALUES ' . implode(',', $players));
    $db->exec('INSERT INTO neumann_probes (id, player_id, name, sector_x, sector_y, sector_z, status, entered_current_sector_at, created_at, updated_at)
        VALUES ' . implode(',', $probes));

    // One fifth of journals are entirely private. Otherwise publish 2/4 or just the last page of 100.
    $numbers = implode(' UNION ALL ', array_map(static fn(int $i): string => "SELECT $i AS seq", range(1, $pages)));
    $firstPublic = $pages === 4 ? 3 : 100;
    $db->exec("INSERT INTO probe_logbook_pages (probe_id, title, content, sort_order, created_at, updated_at, public)
        SELECT p.id, 'Title', 'Body', seq, 't', 't', (p.id % 5 <> 0 AND seq >= $firstPublic)
        FROM neumann_probes p CROSS JOIN ($numbers) numbers WHERE p.id <= $n");
    return $expected;
}

/** One warm-up, then median elapsed time and high-water mark above the pre-call PHP heap. */
function measure(StorageTestPdo $db, int $pdoId, int $n, callable $read, callable $check): array
{
    $elapsed = $peaks = $connections = [];
    $sql = '';
    $db->metrics->onExecute = static function (int $id, string $query) use (&$connections, &$sql): void {
        $connections[$id] = true;
        $sql = $query;
    };
    for ($i = 0; $i <= 5; ++$i) {
        $db->metrics->reset();
        memory_reset_peak_usage();
        $base = memory_get_usage();
        $start = hrtime(true);
        $rows = $read();
        $ms = (hrtime(true) - $start) / 1e6;
        $peak = memory_get_peak_usage() - $base;
        verify($db->metrics->queries === 1 && $db->metrics->rows === $n, 'Expected one execution and N rows');
        verify($db->metrics->maxParameters <= 8 && array_keys($connections) === [$pdoId], 'Unexpected bindings or connection');
        $check($rows);
        unset($rows);
        if ($i > 0) {
            $elapsed[] = $ms;
            $peaks[] = $peak;
        }
    }
    $db->metrics->onExecute = null;
    sort($elapsed);
    return [sprintf('%.3f ms / %.1f KiB', $elapsed[2], max($peaks) / 1024), $sql];
}

function explain(PDO $db, string $name, string $sql, array $params): void
{
    $sqlite = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
    $stmt = $db->prepare(($sqlite ? 'EXPLAIN QUERY PLAN ' : 'EXPLAIN ') . $sql);
    foreach ($params as $key => $value) {
        $stmt->bindValue(":$key", $value, PDO::PARAM_INT);
    }
    $stmt->execute();
    $plan = $stmt->fetchAll();
    echo "\n$name\n";
    foreach ($plan as $row) {
        echo $sqlite ? $row['detail'] : implode(' ', [$row['select_type'], $row['table'], $row['type'], $row['key'], $row['key_len'], $row['rows'], $row['Extra']]);
        echo "\n";
    }
    $keys = implode(' ', array_column($plan, $sqlite ? 'detail' : 'key'));
    verify(str_contains($keys, SchemaInitializer::LOGBOOK_PUBLIC_INDEX), "$name did not use the public index");
    if ($name === 'Summary') {
        verify(!preg_match('/filesort|TEMP B-TREE/i', json_encode($plan)), 'Extra sort on public summary');
    } else {
        verify(!preg_match('/\b(title|content|count)\b/i', $sql), 'Journal data loaded in visibility projection');
    }
}

echo $connection->getAttribute(PDO::ATTR_SERVER_VERSION) . "\n";
LogbookSharingFixture::withSchema($connection, false, static function (StorageTestPdo $db) use ($connection, $http, $reference): void {
    $pdoId = spl_object_id($connection);
    $probes = new NeumannProbeRepository($db);
    $sector = SectorCoordinates::origin();
    $stmt = $db->prepare('SELECT 1');
    $db->metrics->reset();
    for ($i = 0; $i < 2; ++$i) {
        $stmt->execute();
        $stmt->closeCursor();
    }
    verify($db->metrics->queries === 2, 'Counter missed a repeated execute()');
    seedCoverage($db);
    if ($http) {
        require __DIR__ . '/Support/LogbookHttpBenchmark.php';
        benchmarkLogbookResponses($db, $pdoId, $reference);
        return;
    }
    echo "N owners pages | SCUT base | SCUT with visibility | local visibility alone\n";
    foreach ([10, 100, 1000] as $n) {
        foreach ([1, $n] as $owners) {
            foreach ([4, 100] as $pages) {
                $expected = seedJournals($db, $n, $owners, $pages);
                [$base] = measure($db, $pdoId, $n, fn() => $probes->findCoveredByScutNetworkId(2),
                    fn($rows) => verify(array_column($rows, 'id') === array_keys($expected), 'Base membership'));
                [$scut, $networkSql] = measure($db, $pdoId, $n, fn() => iterator_to_array($probes->coveredWithLogbookVisibility(2, 1)),
                    fn($rows) => verify(array_column($rows, 'hasPublicLogbook', 'id') === $expected, 'SCUT membership or visibility'));
                [$local, $localSql] = measure($db, $pdoId, $n, fn() => $probes->localLogbookVisibility($sector, 1),
                    fn($rows) => verify($rows === $expected, 'Local membership or visibility'));
                echo "$n $owners $pages | $base | $scut | $local\n";
            }
        }
    }
    echo "Each selection used 1 execution, 1 existing connection, N rows, at most 8 parameters.\n";
    $viewer = ['viewer_id' => 1, 'owner_viewer_id' => 1];
    explain($db, 'SCUT', $networkSql, $viewer + ['network_id' => 2]);
    explain($db, 'Local', $localSql, $viewer + array_fill_keys(['current_x', 'current_y', 'current_z', 'target_x', 'target_y', 'target_z'], 0));
    $db->metrics->onExecute = static function (int $id, string $sql) use (&$summarySql): void {
        $summarySql = $sql;
    };
    (new ProbeLogbookRepository($db))->listByProbe(1, publicOnly: true);
    $db->metrics->onExecute = null;
    explain($db, 'Summary', $summarySql, ['probe_id' => 1, 'limit' => 10, 'offset' => 0]);
}, withScut: true, fullSchema: $http);
