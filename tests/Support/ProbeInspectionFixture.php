<?php

declare(strict_types=1);
require_once __DIR__ . '/MiningAtomicFixture.php';

function probeInspectionFixture(PDO $db, string $directory): array
{
    $f = mineableLifecycleFixture($db, $directory);
    $f['alerts'] = new \VonNeumannGame\Repository\ProbeDamageWarningRepository($db);
    $f['knowledge'] = new \VonNeumannGame\Repository\PlayerProbeInspectionRepository($db);
    $f['access'] = new \VonNeumannGame\Service\ProbeLootingAccessService($f['probes'], $f['players'], $f['knowledge'], new \VonNeumannGame\Repository\StorageContainerRepository($db));
    $f['inspections'] = new \VonNeumannGame\Service\ProbeInspectionService($f['access'], new \VonNeumannGame\Repository\ProbeLootingAlertDeliveryRepository($db), $f['alerts'], new \VonNeumannGame\Repository\ProbeMovementRepository($db), new \VonNeumannGame\Database\StorageTransaction($db));
    $f['mining'] = new \VonNeumannGame\Service\MannyService($f['mannies'], $f['probes'], $f['sectors'], $f['items'], $f['storage'],
        ['manny' => ['actions' => ['miningTravelSeconds' => 7]]], alerts: $f['alerts'], scheduledEvents: $f['events'], probeInspections: $f['inspections']);
    return $f;
}

function probeInspectionDue(array $f, \VonNeumannGame\Domain\Manny $manny): int
{
    $manny = $f['mannies']->findById($manny->id);
    $manny->taskEndsAt = gmdate('c', time() - 1);
    $f['mannies']->save($manny);
    return $manny->taskScheduledEventId;
}

/** Same admission/claim/handler/ack transaction as the worker, for one known event. */
function probeInspectionExecute(array $f, int $eventId): void
{
    $event = $f['events']->findById($eventId);
    $f['events']->withAdmission($event, static function () use ($f, $event): void {
        $claimed = $f['events']->claim($event);
        if ($claimed === null) { return; }
        $f['mining']->refreshScheduledMannyTask($claimed);
        $f['events']->markDone($claimed);
    });
}
