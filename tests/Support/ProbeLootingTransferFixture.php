<?php

declare(strict_types=1);
require_once __DIR__ . '/ProbeInspectionFixture.php';

function probeLootingTransferFixture(PDO $db, string $directory): array
{
    $f = probeInspectionFixture($db, $directory);
    $f['containers'] = new \VonNeumannGame\Repository\StorageContainerRepository($db);
    $f['rows'] = new \VonNeumannGame\Repository\Storage\SectorStorageTransferRepository($db);
    $f['external'] = (new \VonNeumannGame\AppFactory(dirname(__DIR__, 2)))->probeLootingStorageService($db);
    $config = ['manny' => ['actions' => ['miningTravelSeconds' => 7]]];
    $f['transfers'] = new \VonNeumannGame\Service\MannyStorageTransferService(
        new \VonNeumannGame\Database\StorageTransaction($db, readCommitted: true),
        new \VonNeumannGame\Repository\Storage\StorageLockRepository($db), $f['rows'],
        new \VonNeumannGame\Repository\Storage\StorageReservationRepository($db),
        new \VonNeumannGame\Repository\Storage\InventoryTransferRepositoryFactory($db),
        new \VonNeumannGame\Repository\GerminationDepotRepository($db),
        new \VonNeumannGame\Repository\DetachedStorageContainerRepository($db), $f['containers'], $f['mannies'], $f['probes'], $f['storage'],
        $config, probeLootingStorage: $f['external']);
    $f['mining'] = new \VonNeumannGame\Service\MannyService($f['mannies'], $f['probes'], $f['sectors'], $f['items'], $f['storage'],
        $config, alerts: $f['alerts'], scheduledEvents: $f['events'], sectorStorageTransfers: $f['transfers'], probeInspections: $f['inspections']);
    return $f;
}

function probeLootingTransferActors(array $f, PDO $db, string $suffix): array
{
    $sector = new \VonNeumannGame\Sector\SectorCoordinates(630, 640, 0);
    [$probe, $manny] = miningAtomicActor($f, 'V5 pillard '.$suffix, $sector);
    [$target, $victimManny] = miningAtomicActor($f, 'V5 victime '.$suffix, $sector);
    $old = gmdate('c', time() - 61*86400);
    $db->prepare('UPDATE players SET last_game_action_at=? WHERE id=?')->execute([$old, $target->playerId]);
    $f['access']->completeInspection($probe, $target->id);
    $core = $f['containers']->findByUidForProbe($target->id, 'probe-core');
    $f['containers']->setResourceAmount($core->id, 'metals', 0.2);
    $payload = ['objectId' => 'probe-'.$target->id.'-container-probe-core', 'containerId' => 'probe-core',
        'direction' => 'from_storage', 'kind' => 'resources', 'resources' => ['metals' => 0.05]];
    return compact('probe', 'manny', 'target', 'victimManny', 'old', 'core', 'payload');
}

function probeLootingTransferDue(array $f, PDO $db, string $id): int
{
    $row = $f['rows']->findByPublicId($id);
    $plan = json_decode($row['manifest_json'], true);
    $db->prepare('UPDATE sector_storage_transfers SET started_at=?,ends_at=? WHERE id=?')
        ->execute([gmdate('c', time()-$plan['durationSeconds']-1), gmdate('c', time()-1), $row['id']]);
    return probeInspectionDue($f, $f['mannies']->findById((int) $row['manny_id']));
}

/** Mirrors the ordinary scheduler's requeue/ack behavior for returning and waiting actors. */
function probeLootingTransferExecute(array $f, int $eventId): void
{
    $event = $f['events']->findById($eventId);
    $f['events']->withAdmission($event, static function () use ($f, $event): void {
        $claimed = $f['events']->claim($event);
        if ($claimed === null) { return; }
        $manny = $f['mining']->refreshScheduledMannyTask($claimed);
        if ($manny === null || $manny->currentTask === null || $manny->taskScheduledEventId !== $claimed->id) {
            $f['events']->markDone($claimed);
        } else {
            $f['events']->release($claimed, $manny->taskEndsAt ?? \VonNeumannGame\Repository\ScheduledEventRepository::UNSCHEDULED_RUN_AT, $manny->taskPayload);
        }
    });
}
