<?php

declare(strict_types=1);

namespace VonNeumannGame\Auth;

use PDO;
use VonNeumannGame\Domain\Manny;
use VonNeumannGame\Domain\Player;
use VonNeumannGame\Repository\MannyRepository;
use VonNeumannGame\Repository\NeumannProbeRepository;
use VonNeumannGame\Sector\SectorManny;
use VonNeumannGame\Sector\SectorService;

final class AccountDeletionService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly NeumannProbeRepository $probes,
        private readonly MannyRepository $mannies,
        private readonly ?SectorService $sectors = null,
        private readonly ?\VonNeumannGame\Service\MannyService $mannyService = null,
    ) {}

    /**
     * @return array<string, int>
     */
    public function deletePlayer(Player $player, bool $dryRun = false): array
    {
        $ownedProbes = $this->probes->findAllByPlayerId($player->id);
        $probeIds = array_map(static fn($probe): int => $probe->id, $ownedProbes);
        $probeMannies = [];
        foreach ($probeIds as $probeId) {
            array_push($probeMannies, ...$this->mannies->findByProbeId($probeId));
        }
        $detachedMannies = array_values(array_filter(
            $probeMannies,
            static fn(Manny $manny): bool => !$manny->isOnProbe() && $manny->sector !== null,
        ));

        $stats = $this->deletionStats($player->id, $probeIds, count($detachedMannies));
        if ($dryRun) {
            return $stats;
        }

        (new \VonNeumannGame\Database\StorageTransaction($this->pdo, maxAttempts: 1))->run(function () use ($probeIds, $player): void {
            $operations = new \VonNeumannGame\Repository\ProbeOperationRepository($this->pdo);
            foreach ($probeIds as $probeId) {
                if (!$operations->close($probeId) || !$operations->drained($probeId)) {
                    throw new \RuntimeException('Account deletion must retry after active probe operations have drained.');
                }
            }
            $operations->internal($probeIds, function () use ($probeIds, $player): void {
                foreach ($probeIds as $probeId) {
                    $this->probes->withProbeLock($probeId, function () use ($probeId): void {
                        $probe = $this->probes->findById($probeId) ?? throw new \RuntimeException('Probe disappeared during account deletion.');
                        $persistence = new \VonNeumannGame\Repository\ProbeReinstantiationRepository($this->pdo);
                        foreach ($persistence->incomingMannyIds($probeId) as $id) {
                            $incoming = $this->mannies->findById($id);
                            if ($incoming?->probeId === null || $incoming->probeId === $probeId) { continue; }
                            $source = $this->probes->findById($incoming->probeId);
                            if ($source === null) { continue; }
                            (new \VonNeumannGame\Repository\ProbeOperationRepository($this->pdo))->internal([$source->id], fn() => $this->probes->withProbeLock($source->id, function () use ($source, $id, $probeId): void {
                                $source = $this->probes->findById($source->id) ?? throw new \RuntimeException('Incoming source disappeared.');
                                $this->mannies->withMannyLock($id, function (Manny $current) use ($source, $probeId): void {
                                    if ($current->probeId === $source->id && \VonNeumannGame\Repository\ScheduledEventRepository::targetProbeId($current->taskPayload) === $probeId) {
                                        ($this->mannyService ?? throw new \LogicException('Account deletion requires business cancellation.'))->cancelForProbeLoss($source, $current);
                                    }
                                });
                            }));
                        }
                        foreach ($this->mannies->findByProbeId($probeId) as $manny) {
                            if ($manny->currentTask !== null) {
                                $this->mannies->withMannyLock($manny->id, fn(Manny $current) => ($this->mannyService ?? throw new \LogicException('Account deletion requires business cancellation.'))->cancelForProbeLoss($probe, $current));
                                $manny = $this->mannies->findById($manny->id);
                            }
                            if ($manny->isOnProbe() || $manny->sector === null) { continue; }
                            $this->mannies->withMannyLock($manny->id, function (Manny $manny): void {
                                $this->detachManny($manny);
                                $this->registerAbandonedManny($manny);
                            });
                        }
                        $this->deleteProbeData($probeId);
                    });
                }
                $this->deletePlayerData($player->id);
            });
        });

        return $stats;
    }

    /**
     * @return array<string, int>
     * @param array<int> $probeIds
     */
    private function deletionStats(int $playerId, array $probeIds, int $detachedMannyCount): array
    {
        $stats = [
            'players' => $this->count('SELECT COUNT(*) FROM players WHERE id = :player_id', ['player_id' => $playerId]),
            'authMethods' => $this->count('SELECT COUNT(*) FROM player_auth_methods WHERE player_id = :player_id', ['player_id' => $playerId]),
            'sessions' => $this->count('SELECT COUNT(*) FROM sessions WHERE player_id = :player_id', ['player_id' => $playerId]),
            'apiKeys' => $this->count('SELECT COUNT(*) FROM api_keys WHERE player_id = :player_id', ['player_id' => $playerId]),
            'visitedSectors' => $this->count('SELECT COUNT(*) FROM visited_sectors WHERE player_id = :player_id', ['player_id' => $playerId]),
            'probes' => count($probeIds),
            'manniesDetachedAsAbandoned' => $detachedMannyCount,
            'manniesDeleted' => 0,
            'probeItems' => 0,
            'storageContainers' => 0,
            'storageContainerResources' => 0,
            'probeMovements' => 0,
            'probeLogbookPages' => 0,
            'probeMessagesSent' => 0,
            'probeMessagesReceived' => 0,
            'probeDamageWarnings' => 0,
            'playerMissions' => $this->count('SELECT COUNT(*) FROM probe_missions WHERE player_id = :player_id', ['player_id' => $playerId]),
            'playerMissionSteps' => $this->count(
                'SELECT COUNT(*) FROM probe_mission_steps WHERE mission_id IN (SELECT id FROM probe_missions WHERE player_id = :player_id)',
                ['player_id' => $playerId],
            ),
            'scheduledEvents' => 0,
        ];

        if ($probeIds === []) {
            return $stats;
        }

        foreach ($probeIds as $probeId) {
            $stats['manniesDeleted'] += $this->count(
                'SELECT COUNT(*) FROM mannies WHERE probe_id = :probe_id AND NOT (location_type = :sector_location AND sector_x IS NOT NULL AND sector_y IS NOT NULL AND sector_z IS NOT NULL)',
                ['probe_id' => $probeId, 'sector_location' => Manny::LOCATION_SECTOR],
            );
            $stats['probeItems'] += $this->count('SELECT COUNT(*) FROM probe_items WHERE probe_id = :probe_id', ['probe_id' => $probeId]);
            $stats['storageContainers'] += $this->count('SELECT COUNT(*) FROM storage_containers WHERE probe_id = :probe_id', ['probe_id' => $probeId]);
            $stats['storageContainerResources'] += $this->count(
                'SELECT COUNT(*) FROM storage_container_resources WHERE container_id IN (SELECT id FROM storage_containers WHERE probe_id = :probe_id)',
                ['probe_id' => $probeId],
            );
            $stats['probeMovements'] += $this->count('SELECT COUNT(*) FROM probe_movements WHERE probe_id = :probe_id', ['probe_id' => $probeId]);
            $stats['probeLogbookPages'] += $this->count('SELECT COUNT(*) FROM probe_logbook_pages WHERE probe_id = :probe_id', ['probe_id' => $probeId]);
            $stats['probeMessagesSent'] += $this->count('SELECT COUNT(*) FROM probe_messages WHERE sender_probe_id = :probe_id', ['probe_id' => $probeId]);
            $stats['probeMessagesReceived'] += $this->count('SELECT COUNT(*) FROM probe_messages WHERE recipient_probe_id = :probe_id', ['probe_id' => $probeId]);
            $stats['probeDamageWarnings'] += $this->count('SELECT COUNT(*) FROM probe_damage_warnings WHERE probe_id = :probe_id', ['probe_id' => $probeId]);
            $stats['scheduledEvents'] += $this->countScheduledEvents($probeId);
        }

        return $stats;
    }

    private function registerAbandonedManny(Manny $manny): void
    {
        if ($this->sectors === null || $manny->sector === null) {
            return;
        }

        $object = new SectorManny(
            SectorManny::objectIdForUid($manny->uid),
            $manny->name,
            $manny->uid,
            SectorManny::STATE_ABANDONED,
            $manny->cargoArray(),
            'Manny abandoned after its owner account was deleted.',
        );

        $this->sectors->publishAbandonedManny($manny->sector, $object);
    }

    private function detachManny(Manny $manny): void
    {
        $this->execute(
            'DELETE FROM scheduled_events WHERE entity_type = :entity_type AND entity_id = :manny_id',
            ['entity_type' => 'manny', 'manny_id' => $manny->id],
        );

        $stmt = $this->pdo->prepare(
            'UPDATE mannies
             SET probe_id = NULL,
                 is_forgotten = 0,
                 storage_container_id = NULL,
                 location_type = :location_type,
                 current_task = NULL,
                 task_started_at = NULL,
                 task_ends_at = NULL,
                 task_scheduled_event_id = NULL,
                 updated_at = :updated_at
             WHERE id = :id'
        );
        $stmt->execute([
            'id' => $manny->id,
            'location_type' => Manny::LOCATION_SECTOR,
            'updated_at' => gmdate('c'),
        ]);
    }

    private function deleteProbeData(int $probeId): void
    {
        $this->execute(
            'DELETE FROM scheduled_events
             WHERE entity_type = :entity_type
             AND entity_id IN (SELECT id FROM probe_movements WHERE probe_id = :probe_id)',
            ['entity_type' => 'probe_movement', 'probe_id' => $probeId],
        );
        $this->execute(
            'DELETE FROM scheduled_events WHERE entity_type = :entity_type AND entity_id = :probe_id',
            ['entity_type' => 'probe', 'probe_id' => $probeId],
        );
        $this->execute(
            'DELETE FROM scheduled_events
             WHERE entity_type = :entity_type
             AND entity_id IN (SELECT id FROM probe_damage_warnings WHERE probe_id = :probe_id)',
            ['entity_type' => 'probe_damage_warning', 'probe_id' => $probeId],
        );
        $this->execute(
            'DELETE FROM scheduled_events
             WHERE entity_type = :entity_type
             AND entity_id IN (SELECT id FROM mannies WHERE probe_id = :probe_id)',
            ['entity_type' => 'manny', 'probe_id' => $probeId],
        );
        $this->execute('DELETE FROM probe_damage_warnings WHERE probe_id = :probe_id', ['probe_id' => $probeId]);
        $this->execute('DELETE FROM probe_movements WHERE probe_id = :probe_id', ['probe_id' => $probeId]);
        $this->execute('DELETE FROM probe_logbook_pages WHERE probe_id = :probe_id', ['probe_id' => $probeId]);
        $this->execute(
            'DELETE FROM mannies WHERE probe_id = :probe_id',
            ['probe_id' => $probeId],
        );
        $this->execute(
            'DELETE FROM probe_messages WHERE sender_probe_id = :probe_id OR recipient_probe_id = :probe_id',
            ['probe_id' => $probeId],
        );
        $this->execute('DELETE FROM probe_items WHERE probe_id = :probe_id', ['probe_id' => $probeId]);
        $this->execute('DELETE FROM probe_improvement_installations WHERE probe_id = :probe_id', ['probe_id' => $probeId]);
        $this->execute('DELETE FROM visited_sectors WHERE probe_id = :probe_id', ['probe_id' => $probeId]);
        $this->execute(
            'DELETE FROM storage_container_resources
             WHERE container_id IN (SELECT id FROM storage_containers WHERE probe_id = :probe_id)',
            ['probe_id' => $probeId],
        );
        $this->execute('DELETE FROM storage_containers WHERE probe_id = :probe_id', ['probe_id' => $probeId]);
        $this->execute('DELETE FROM neumann_probes WHERE id = :probe_id', ['probe_id' => $probeId]);
    }

    private function deletePlayerData(int $playerId): void
    {
        $params = ['player_id' => $playerId];
        $this->execute('DELETE FROM sessions WHERE player_id = :player_id', $params);
        $this->execute('DELETE FROM api_keys WHERE player_id = :player_id', $params);
        $this->execute('DELETE FROM visited_sectors WHERE player_id = :player_id', $params);
        $this->execute('DELETE FROM probe_improvement_blueprints WHERE player_id = :player_id', $params);
        $this->execute(
            'DELETE FROM probe_mission_steps WHERE mission_id IN (SELECT id FROM probe_missions WHERE player_id = :player_id)',
            $params,
        );
        $this->execute('DELETE FROM probe_missions WHERE player_id = :player_id', $params);
        $this->execute('DELETE FROM player_auth_methods WHERE player_id = :player_id', $params);
        $this->execute('DELETE FROM players WHERE id = :player_id', $params);
    }

    /**
     * @param array<string, mixed> $params
     */
    private function count(string $sql, array $params): int
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return (int) $stmt->fetchColumn();
    }

    private function countScheduledEvents(int $probeId): int
    {
        return $this->count(
            'SELECT COUNT(*) FROM scheduled_events
             WHERE (entity_type = :probe_entity_type AND entity_id = :probe_id)
             OR (entity_type = :movement_entity_type AND entity_id IN (SELECT id FROM probe_movements WHERE probe_id = :movement_probe_id))
             OR (entity_type = :damage_warning_entity_type AND entity_id IN (SELECT id FROM probe_damage_warnings WHERE probe_id = :damage_warning_probe_id))
             OR (entity_type = :manny_entity_type AND entity_id IN (SELECT id FROM mannies WHERE probe_id = :manny_probe_id))',
            [
                'probe_entity_type' => 'probe',
                'movement_entity_type' => 'probe_movement',
                'damage_warning_entity_type' => 'probe_damage_warning',
                'manny_entity_type' => 'manny',
                'probe_id' => $probeId,
                'movement_probe_id' => $probeId,
                'damage_warning_probe_id' => $probeId,
                'manny_probe_id' => $probeId,
            ],
        );
    }

    /**
     * @param array<string, mixed> $params
     */
    private function execute(string $sql, array $params): void
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
    }
}
