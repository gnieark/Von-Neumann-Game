<?php

declare(strict_types=1);

namespace VonNeumannGame\Service;

use VonNeumannGame\Config\Config;
use VonNeumannGame\Domain\Manny;
use VonNeumannGame\Domain\NeumannProbe;
use VonNeumannGame\Domain\Player;
use VonNeumannGame\Domain\ProbeStatus;
use VonNeumannGame\Repository\MannyRepository;
use VonNeumannGame\Repository\NeumannProbeRepository;
use VonNeumannGame\Repository\PlayerRepository;
use VonNeumannGame\Repository\ProbeDamageWarningRepository;
use VonNeumannGame\Repository\VisitedSectorRepository;
use VonNeumannGame\Sector\Asteroid;
use VonNeumannGame\Sector\SectorContent;
use VonNeumannGame\Sector\SectorCoordinates;
use VonNeumannGame\Sector\SectorGrid;
use VonNeumannGame\Sector\SectorManny;
use VonNeumannGame\Sector\SectorService;

final class ProbeReinstantiationService
{
    public const TERMINAL_REASON_BLACK_HOLE = 'black_hole_trap';
    public const TERMINAL_REASON_COLLISION = 'movement_collision';
    public const TERMINAL_REASON_DUST = 'intersector_dust';
    public const TERMINAL_REASON_MISSILE = 'missile_impact';
    public const TERMINAL_REASON_LASER = 'laser_damage';
    public const TERMINAL_REASON_ASTEROID = 'asteroid_impact';

    private readonly SectorGrid $grid;

    public function __construct(
        private readonly \VonNeumannGame\Repository\ProbeReinstantiationRepository $persistence,
        private readonly PlayerRepository $players,
        private readonly NeumannProbeRepository $probes,
        private readonly MannyRepository $mannies,
        private readonly VisitedSectorRepository $visitedSectors,
        private readonly ProbeStorageService $storage,
        private readonly ?SectorService $sectors = null,
        private readonly ?ProbeDamageWarningRepository $damageWarnings = null,
        ?SectorGrid $grid = null,
        private readonly array $gameplayConfig = [],
        private readonly array $universeConfig = [],
        private readonly ?OthersSectorService $sectorChanges = null,
        private readonly ?MannyService $mannyService = null,
    ) {
        $this->grid = $grid ?? new SectorGrid();
    }

    /**
     * @return array{previousProbeId:int, player:Player, probe:NeumannProbe}
     */
    public function reassignMindSnapshot(Player $player, NeumannProbe $terminalProbe): array
    {
        if ($terminalProbe->playerId !== $player->id) {
            throw new ProbeReinstantiationException('This probe does not belong to the authenticated player.', 403, 'forbidden');
        }

        if (!in_array($terminalProbe->status, [ProbeStatus::Dead, ProbeStatus::TrappedByBlackHole], true)) {
            throw new ProbeReinstantiationException('Mind snapshot reassignment is only available after probe destruction or black-hole entrapment.');
        }

        if (count($this->probes->findAllByPlayerId($player->id)) !== 1) {
            throw new ProbeReinstantiationException('Mind snapshot reassignment to a new probe is only available after losing your only probe.');
        }

        $this->handleTerminalProbeLoss($terminalProbe, self::TERMINAL_REASON_COLLISION);
        if (!$this->persistence->completed($terminalProbe->id)) {
            throw new ProbeReinstantiationException('Probe cleanup is still draining active operations. Please retry.');
        }
        $newHome = $this->preparedHomeSector();
        return $this->persistence->operations()->internal([$terminalProbe->id], fn(): array => $this->probes->withProbeLock($terminalProbe->id, function () use ($player, $terminalProbe, $newHome): array {
            if ($this->probes->findById($terminalProbe->id) === null) { throw new ProbeReinstantiationException('Probe already reassigned.'); }
            $detachedMannies = $this->detachedManniesForProbe($terminalProbe->id);
            $player = clone $player;
            $this->abandonDetachedMannies($detachedMannies, 'Manny abandoned after its probe was destroyed.');
            $this->persistence->deleteProbeData($terminalProbe->id);

            $player->homeSector = $newHome;
            $this->players->save($player);
            $this->persistence->deleteVisitedSectors($player->id);

            $newProbe = $this->probes->createForPlayer($player->id, 'Probe of ' . $player->username, $newHome);
            $this->mannies->ensureDefaultsForProbe($newProbe);
            $this->storage->initializeProbeStorage($newProbe);
            $this->visitedSectors->markVisited($player, $newProbe, $newHome);
            $this->persistence->recordReassignment($terminalProbe->id, $newProbe->id);

            $updatedPlayer = $this->players->findById($player->id) ?? $player;
            return [
                'previousProbeId' => $terminalProbe->id,
                'player' => $updatedPlayer,
                'probe' => $newProbe,
            ];
        }));
    }

    public function switchDefaultProbeAfterTerminalLoss(NeumannProbe $terminalProbe, string $reason): ?NeumannProbe
    {
        return $this->handleTerminalProbeLoss($terminalProbe, $reason);
    }

    public function handleTerminalProbeLoss(NeumannProbe $terminalProbe, string $reason, ?string $causalAt = null): ?NeumannProbe
    {
        if (!in_array($terminalProbe->status, [ProbeStatus::Dead, ProbeStatus::TrappedByBlackHole], true)) {
            throw new ProbeReinstantiationException('Probe terminal-loss cleanup is only available after probe destruction or black-hole entrapment.');
        }

        $id = $terminalProbe->id;
        $this->persistence->requestLoss($id, $reason, function () use ($id): void {
            // Durable event remains available if opportunistic finalization fails.
            try { $this->resumeLoss($id); }
            catch (\Throwable $error) { error_log('Probe loss ' . $id . ': ' . $error->getMessage()); }
        }, $causalAt);
        $replacementId = $this->persistence->loss($id)['replacement_probe_id'] ?? null;
        return $replacementId === null ? null : $this->probes->findById((int) $replacementId);
    }

    public function resumeLoss(int $probeId): bool
    {
        $this->persistence->finalizeLoss($probeId, function (array $loss) use ($probeId): ?int {
            $terminalProbe = $this->probes->findById($probeId);
            if ($terminalProbe === null) { return null; }
            $player = $this->players->findById($terminalProbe->playerId);
            if ($player === null) { return null; }
            $reason = $loss['reason'];
            foreach ($this->persistence->incomingMannyIds($probeId) as $id) {
                $candidate = $this->mannies->findById($id);
                if ($candidate?->probeId === null || $candidate->probeId === $probeId) { continue; }
                $source = $this->probes->findById($candidate->probeId);
                if ($source === null) { continue; }
                $this->persistence->operations()->internal([$source->id], fn() => $this->probes->withProbeLock($source->id, function () use ($id, $source, $probeId, $loss): void {
                    $source = $this->probes->findById($source->id) ?? throw new \RuntimeException('Incoming source disappeared.');
                    $this->mannies->withMannyLock($id, function (Manny $manny) use ($source, $probeId, $loss): void {
                        if ($manny->probeId !== $source->id || \VonNeumannGame\Repository\ScheduledEventRepository::targetProbeId($manny->taskPayload) !== $probeId) { return; }
                        ($this->mannyService ?? throw new \LogicException('Loss requires business cancellation.'))->cancelForProbeLoss($source, $manny, $loss['causal_at']);
                    });
                }));
            }
            // All decisions, including Manny location, follow the drain and current locks.
            foreach ($this->mannies->findByProbeId($probeId) as $candidate) {
                $this->mannies->withMannyLock($candidate->id, function (Manny $manny) use ($terminalProbe, $loss): void {
                    if ($manny->probeId !== $terminalProbe->id || $manny->currentTask === null) { return; }
                    if ($this->mannyService === null) { throw new \LogicException('Probe loss needs Manny business cancellation.'); }
                    $this->mannyService->cancelForProbeLoss($terminalProbe, $manny, $loss['causal_at']);
                });
            }
            $this->persistence->cancelDeferredSchedules($probeId);
            $released = $this->storage->releaseReliquaries($terminalProbe, $reason === self::TERMINAL_REASON_BLACK_HOLE);
            if ($released !== []) {
                $this->sectors->changeObjectsAfterCommit($terminalProbe->currentSector, static function (SectorContent $sector) use ($released): void {
                    foreach ($released as $object) { $sector->addObject($object); }
                });
            }
            $survivors = $this->replacementProbesFor($player, $terminalProbe);
            // Keep the final terminal probe as the public mind-reassignment anchor.
            if ($survivors === []) { return null; }
            $terminalWasDefault = $player->defaultProbeId === $probeId;
            $alertProbe = $terminalWasDefault ? $this->nearestReplacementProbe($survivors, $terminalProbe) : $this->currentDefaultProbe($player, $terminalProbe, $survivors);
            if ($player->defaultProbeId !== $alertProbe->id) {
                $player->defaultProbeId = $alertProbe->id;
                $this->players->save($player);
            }
            if ($terminalWasDefault) {
                $this->damageWarnings?->createMindSnapshotTransferredAlert($alertProbe->id, $alertProbe->currentSector, $probeId, $reason,
                    $this->mindSnapshotTransferMessage($reason) . ' ' . $this->probeDestroyedMessage($player, $terminalProbe, $reason));
            } else {
                $this->damageWarnings?->createProbeDestroyedAlert($alertProbe->id, $alertProbe->currentSector, $probeId, $reason, $this->probeDestroyedMessage($player, $terminalProbe, $reason));
            }
            $this->abandonDetachedMannies($this->detachedManniesForProbe($probeId), 'Manny abandoned after its probe was destroyed.');
            $this->persistence->deleteProbeData($probeId);
            return $alertProbe->id;
        });
        return $this->persistence->completed($probeId);
    }

    /**
     * @return array<NeumannProbe>
     */
    private function replacementProbesFor(Player $player, NeumannProbe $terminalProbe): array
    {
        $replacements = [];
        foreach ($this->probes->findAllByPlayerId($player->id) as $probe) {
            if ($probe->id === $terminalProbe->id) {
                continue;
            }
            if (in_array($probe->status, [ProbeStatus::Dead, ProbeStatus::TrappedByBlackHole], true)) {
                continue;
            }

            $replacements[] = $probe;
        }

        return $replacements;
    }

    /**
     * @param array<NeumannProbe> $survivors
     */
    private function nearestReplacementProbe(array $survivors, NeumannProbe $terminalProbe): NeumannProbe
    {
        usort(
            $survivors,
            fn(NeumannProbe $left, NeumannProbe $right): int => [
                $this->grid->getDistance($left->currentSector, $terminalProbe->currentSector),
                $left->id,
            ] <=> [
                $this->grid->getDistance($right->currentSector, $terminalProbe->currentSector),
                $right->id,
            ],
        );

        return $survivors[0] ?? throw new \RuntimeException('No replacement probe available.');
    }

    /**
     * @param array<NeumannProbe> $survivors
     */
    private function currentDefaultProbe(Player $player, NeumannProbe $terminalProbe, array $survivors): NeumannProbe
    {
        foreach ($survivors as $probe) {
            if ($probe->id === $player->defaultProbeId) {
                return $probe;
            }
        }

        return $this->nearestReplacementProbe($survivors, $terminalProbe);
    }

    private function mindSnapshotTransferMessage(string $reason): string
    {
        return match ($reason) {
            self::TERMINAL_REASON_BLACK_HOLE => 'Instance switch complete: the last stable backup of your mind has been transferred into this probe after your default probe was trapped beyond a black-hole escape threshold.',
            self::TERMINAL_REASON_COLLISION => 'Instance switch complete: the last stable backup of your mind has been transferred into this probe after your default probe was destroyed by a high-velocity collision during intersector movement.',
            default => 'Instance switch complete: the last stable backup of your mind has been transferred into this probe after your default probe was lost.',
        };
    }

    private function probeDestroyedMessage(Player $player, NeumannProbe $terminalProbe, string $reason): string
    {
        $cause = match ($reason) {
            self::TERMINAL_REASON_BLACK_HOLE => 'black-hole entrapment beyond the escape threshold',
            self::TERMINAL_REASON_COLLISION => 'a high-velocity collision during intersector movement',
            self::TERMINAL_REASON_DUST => 'intersector dust damage exhausting its remaining hull integrity',
            self::TERMINAL_REASON_MISSILE => 'a missile impact',
            self::TERMINAL_REASON_LASER => 'an Others laser',
            self::TERMINAL_REASON_ASTEROID => 'a motorized asteroid impact',
            default => 'an unrecoverable terminal event',
        };
        $movement = in_array($reason, [self::TERMINAL_REASON_COLLISION, self::TERMINAL_REASON_DUST, self::TERMINAL_REASON_BLACK_HOLE], true)
            ? $this->latestMovementAttemptForProbe($terminalProbe->id)
            : null;
        $movementSummary = $movement !== null
            ? ' Attempted movement: from relative sector '
                . $this->relativeSectorKey($movement['origin'], $player)
                . ' to relative sector '
                . $this->relativeSectorKey($movement['target'], $player)
                . '.'
            : '';

        return "Probe lost: {$terminalProbe->name} (#{$terminalProbe->id}) was destroyed by {$cause}. The destroyed probe has been removed from your fleet.{$movementSummary}";
    }

    /**
     * @return array{origin:SectorCoordinates,target:SectorCoordinates}|null
     */
    private function latestMovementAttemptForProbe(int $probeId): ?array
    {
        $row = $this->persistence->latestMovementAttemptForProbe($probeId);
        if (!is_array($row)) {
            return null;
        }

        return [
            'origin' => new SectorCoordinates((int) $row['origin_x'], (int) $row['origin_y'], (int) $row['origin_z']),
            'target' => new SectorCoordinates((int) $row['target_x'], (int) $row['target_y'], (int) $row['target_z']),
        ];
    }

    private function relativeSectorKey(SectorCoordinates $sector, Player $player): string
    {
        $relative = $sector->subtract($player->homeSector);

        return $relative['x'] . ':' . $relative['y'] . ':' . $relative['z'];
    }

    /**
     * @return array<Manny>
     */
    private function detachedManniesForProbe(int $probeId): array
    {
        return array_values(array_filter(
            $this->mannies->findByProbeId($probeId),
            static fn(Manny $manny): bool => !$manny->isOnProbe() && $manny->sector !== null,
        ));
    }

    /**
     * @param array<Manny> $mannies
     */
    private function abandonDetachedMannies(array $mannies, string $description): void
    {
        foreach ($mannies as $manny) {
            $this->mannies->withMannyLock($manny->id, function (Manny $current) use ($description): void {
                if ($current->probeId === null || $current->isOnProbe() || $current->sector === null) { return; }
                $this->registerAbandonedManny($current, $description);
                $this->persistence->detachManny($current);
            });
        }
    }

    private function registerAbandonedManny(Manny $manny, string $description): void
    {
        if ($this->sectors === null || $manny->sector === null) {
            return;
        }

        $changes = $this->sectorChanges ?? throw new \LogicException('Probe cleanup requires durable sector effects.');
        $sector = $changes->getOrCreateSector($manny->sector);
        $object = new SectorManny(
            SectorManny::objectIdForUid($manny->uid),
            $manny->name,
            $manny->uid,
            SectorManny::STATE_ABANDONED,
            $manny->cargoArray(),
            $description,
        );

        if (!$sector->replaceObject($object)) {
            $sector->addObject($object);
        }
        $changes->saveSector($sector);
    }

    private function preparedHomeSector(): SectorCoordinates
    {
        $home = $this->randomHomeSector();
        if ($this->sectors === null) {
            return $home;
        }

        $neighbors = $this->grid->getNeighbors($home);
        $existedBefore = $this->sectorExistenceMap([$home, ...$neighbors]);
        $sector = $this->getOrCreateStarterSector($home, $existedBefore[$home->toKey()] ?? false);

        if (!$sector->hasBlackHole()) {
            return $home;
        }

        foreach ($neighbors as $neighbor) {
            $neighborSector = $this->getOrCreateStarterSector($neighbor, $existedBefore[$neighbor->toKey()] ?? false);
            if (!$neighborSector->hasBlackHole()) {
                return $neighbor;
            }
        }

        throw new \RuntimeException('Unable to place reassigned mind snapshot outside a neighboring black hole sector.');
    }

    private function randomHomeSector(): SectorCoordinates
    {
        $min = Config::int($this->gameplayConfig, 'player.spawnCoordinateMin', -1000);
        $max = Config::int($this->gameplayConfig, 'player.spawnCoordinateMax', 1000);
        if ($min > $max) {
            [$min, $max] = [$max, $min];
        }

        do {
            $x = random_int($min, $max);
            $y = random_int($min, $max);
            $z = random_int($min, $max);
        } while (($x + $y + $z) % 2 !== 0);

        return new SectorCoordinates($x, $y, $z);
    }

    /**
     * @param array<SectorCoordinates> $coordinates
     * @return array<string, bool>
     */
    private function sectorExistenceMap(array $coordinates): array
    {
        $map = [];
        foreach ($coordinates as $coordinate) {
            $map[$coordinate->toKey()] = $this->sectors?->sectorExists($coordinate) ?? false;
        }

        return $map;
    }

    private function getOrCreateStarterSector(SectorCoordinates $coordinates, bool $existedBefore): SectorContent
    {
        if ($this->sectors === null) {
            throw new \RuntimeException('Sector service is not configured.');
        }

        $sector = $this->sectors->getOrCreateSector($coordinates);
        if (!$existedBefore && $sector->getObjects() === [] && Config::bool($this->gameplayConfig, 'player.starterAsteroid.enabledForNewEmptySectors', true)) {
            $this->sectors->createMineable($coordinates, 'starter-asteroid-' . hash('sha256', $coordinates->toKey()), $this->starterIronAsteroid($coordinates));
            $sector = $this->sectors->getOrCreateSector($coordinates);
        }

        return $sector;
    }

    private function starterIronAsteroid(SectorCoordinates $coordinates): Asteroid
    {
        $prefix = (string) Config::value($this->gameplayConfig, 'player.starterAsteroid.idPrefix', 'starter-iron');
        $composition = (string) Config::value($this->gameplayConfig, 'player.starterAsteroid.composition', 'iron');
        $resources = Config::getArray($this->gameplayConfig, 'player.starterAsteroid.estimatedResources', ['iron', 'nickel']);
        $sizeCategory = (string) Config::value($this->gameplayConfig, 'player.starterAsteroid.sizeCategory', 'small');
        $mass = Config::float($this->gameplayConfig, 'player.starterAsteroid.mass', 0.00005);
        $radius = Config::float($this->gameplayConfig, 'player.starterAsteroid.radius', 0.012);
        $description = (string) Config::value($this->gameplayConfig, 'player.starterAsteroid.description', 'Metallic asteroid seeded in a newly reactivated probe sector.');

        $objectId = $prefix . '-' . substr(hash('sha256', $coordinates->toKey()), 0, 16);
        $asteroid = new Asteroid(
            $objectId,
            null,
            $composition,
            $resources,
            $sizeCategory,
            $mass,
            $radius,
            $description,
            resourceContainersPerEarthMass: Config::float($this->universeConfig, 'resourceContainersPerEarthMass', 1000000.0),
        );

        return $asteroid->withGeneratedName('starter:' . $coordinates->toKey() . ':' . $objectId);
    }

    /**
     * @param array<string, mixed> $params
     */

}
