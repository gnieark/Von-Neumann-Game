<?php

declare(strict_types=1);

use VonNeumannGame\Service\ProbeLootingAccessService;
use VonNeumannGame\Service\MannyActionException;

$runProbeLootingAccessTests = static function (PDO $db, callable $assert): void {
    $players = new \VonNeumannGame\Repository\PlayerRepository($db);
    $probes = new \VonNeumannGame\Repository\NeumannProbeRepository($db);
    $containers = new \VonNeumannGame\Repository\StorageContainerRepository($db);
    $knowledge = new \VonNeumannGame\Repository\PlayerProbeInspectionRepository($db);
    $observerPlayer = $players->createPlayer('v2-observer', null);
    $victim = $players->createPlayer('v2-victim', null);
    $local = new \VonNeumannGame\Sector\SectorCoordinates(0, 0, 0);
    $observer = $probes->createForPlayer($observerPlayer->id, 'Observer', $local);
    $otherObserver = $probes->createForPlayer($observerPlayer->id, 'Other observer', $local);
    $target = $probes->createForPlayer($victim->id, 'Target', $local);
    $otherTarget = $probes->createForPlayer($victim->id, 'Other target', $local);
    $core = $containers->ensureCoreContainer($target);
    $containers->ensureCoreContainer($otherTarget);
    $now = new DateTimeImmutable('2026-11-03T12:00:00+00:00');
    $clock = static function () use (&$now): DateTimeImmutable { return $now; };
    $access = new ProbeLootingAccessService($probes, $players, $knowledge, $containers, $clock);
    $id = ProbeLootingAccessService::sourceId($target->id, 'probe-core');
    $old = $now->modify('-60 days -1 second')->format('c');
    $activity = static function (?string $value) use ($db, $victim): void {
        $db->prepare('UPDATE players SET last_game_action_at=? WHERE id=?')->execute([$value, $victim->id]);
    };
    $expect = static function (string $code, callable $operation) use ($assert): void {
        try { $operation(); $assert(false, 'expected ' . $code); }
        catch (MannyActionException $error) {
            $assert($error->errorCode === $code, 'authorization error is ' . $code);
            $status = ['not_found' => 404, 'target_reactivated' => 409, 'inspection_required' => 409, 'protected_cargo' => 422, 'bad_request' => 400][$code];
            $assert($error->httpStatus === $status, 'authorization HTTP status for ' . $code);
            $assert(!str_contains($error->getMessage(), '2026-') && !str_contains($error->getMessage(), '0:0:0'), 'errors disclose no activity timestamp or absolute coordinates');
        }
    };
    foreach (['probe-0-container-probe-core', 'probe--1-container-probe-core', 'probe-01-container-probe-core',
        'probe-1-container-', 'probe-1-container-a/b', 'probe-1-container-a b', "probe-1-container-a\n",
        'probe-999999999999999999999999-container-x', 'probe-+1-container-x', 'probe-1-container-x/ignored'] as $invalid) {
        $expect('not_found', static fn() => ProbeLootingAccessService::parseSourceId($invalid));
    }
    $parsed = ProbeLootingAccessService::parseSourceId('probe-42-container-uid-with-container-separator-probe-core');
    $assert($parsed === ['probeId' => 42, 'containerUid' => 'uid-with-container-separator-probe-core'], 'parser preserves the entire UID including separators and hyphens');
    $assert($access->resolveSource($id)['container']->id === $core->id, 'resolver finds canonical source without granting rights');
    $assert($access->resolveSource(ProbeLootingAccessService::sourceId($otherTarget->id, 'probe-core'))['container']->id !== $core->id, 'same container UID on another probe resolves separately');
    $activity($old);
    $expect('not_found', static fn() => $access->requireSourceAccess($observer, $id));
    $assert($access->inspectionTarget($observer, $target->id)->id === $target->id, 'inspection does not require previous knowledge');
    $activity($now->modify('-60 days')->format('c'));
    $assert($access->completeInspection($observer, $target->id) === 'active', 'exactly sixty UTC days is protected');
    $assert($knowledge->findForPlayer($observerPlayer->id, [$target->id]) === [], 'active inspection grants no knowledge');
    $activity(null);
    $assert($access->completeInspection($observer, $target->id) === 'active', 'NULL activity grants no access');
    $activity('invalid-date');
    $assert($access->completeInspection($observer, $target->id) === 'active', 'noncanonical activity fails closed');
    $activity($old);
    $assert($access->completeInspection($observer, $target->id) === 'inactive', 'sixty days plus one second grants inspection knowledge');
    $grant = $access->requireSourceAccess($observer, $id);
    $assert($grant['sourceActivityAt'] === $old && $grant['sourcePlayerId'] === $victim->id, 'internal grant captures the owner activity reference');
    $assert($access->requireSourceAccess($otherObserver, $id)['container']->id === $core->id, 'knowledge is shared by the observing player');
    $assert($knowledge->findForPlayer($observerPlayer->id, [$target->id])[$target->id]['inspected_at'] === $now->format('c'), 'inspection date uses the injected UTC clock');
    $now = $now->setTimezone(new DateTimeZone('Pacific/Auckland'));
    $assert($access->requireSourceAccess($observer, $id)['sourceActivityAt'] === $old, 'eligibility uses UTC elapsed seconds regardless of clock timezone');
    $now = $now->setTimezone(new DateTimeZone('UTC'));
    $containers->rename($core, 'Renamed container');
    $target->name = 'Renamed target'; $probes->save($target);
    $assert($access->requireSourceAccess($observer, $id)['container']->id === $core->id, 'renames preserve composite source identity');
    $expect('not_found', static fn() => $access->inspectionTarget($observer, $otherObserver->id));
    $staleObserver = clone $otherObserver;
    $otherObserver->currentSector = new \VonNeumannGame\Sector\SectorCoordinates(2, 0, 0); $probes->save($otherObserver);
    $expect('not_found', static fn() => $access->requireSourceAccess($otherObserver, $id));
    // A stale observer argument cannot bypass its actual current location.
    $expect('not_found', static fn() => $access->inspectionTarget($staleObserver, $target->id));
    $target->status = \VonNeumannGame\Domain\ProbeStatus::Dead; $probes->save($target);
    $expect('not_found', static fn() => $access->requireSourceAccess($observer, $id));
    $target->status = \VonNeumannGame\Domain\ProbeStatus::Idle; $probes->save($target);
    // Activity is owned by the player, independent of which of their probes was used.
    $assert($otherTarget->playerId === $victim->id, 'activity on another target probe belongs to the same owner');
    $activity($now->format('c'));
    $expect('target_reactivated', static fn() => $access->requireSourceAccess($observer, $id));
    $assert($access->completeInspection($observer, $target->id) === 'active', 'target waking during inspection grants no new reference');
    $expect('not_found', static fn() => $access->requireSourceAccess($observer, ProbeLootingAccessService::sourceId($target->id, 'nonexistent')));
    $assert($knowledge->findForPlayer($observerPlayer->id, [$target->id])[$target->id]['observed_activity_at'] === $old, 'active inspection cannot refresh old access rights');
    // No read during the new inactivity period: the old reference must still fail.
    $wokeAt = $players->findById($victim->id)->lastGameActionAt;
    $now = (new DateTimeImmutable($wokeAt))->modify('+60 days +1 second');
    $expect('inspection_required', static fn() => $access->requireSourceAccess($observer, $id));
    $access->completeInspection($observer, $target->id);
    $assert(!$access->forgetInspectionIfActivityMatches($observerPlayer->id, $target->id, $old), 'stale cleanup cannot erase a new inspection');
    $assert($access->requireSourceAccess($observer, $id)['sourceActivityAt'] === $wokeAt, 'new inspection restores current rights');
    $expect('inspection_required', static fn() => $access->requireSourceAccess($observer, $id, $old, $victim->id));
    $assert($access->forgetInspectionIfActivityMatches($observerPlayer->id, $target->id, $wokeAt), 'cleanup deletes only its matching reference');
    $expect('not_found', static fn() => $access->requireSourceAccess($observer, $id));
    $activity($now->format('c'));
    $expect('target_reactivated', static fn() => $access->requireSourceAccess($observer, $id, $old, $victim->id));
    $activity($old);
    $access->completeInspection($observer, $target->id);
    $expect('not_found', static fn() => $access->requireSourceAccess($observer, $id, $old, $observerPlayer->id));
    $db->beginTransaction();
    $activity($now->format('c'));
    $expect('target_reactivated', static fn() => $access->requireSourceAccess($observer, $id));
    $db->rollBack();
    $assert($access->requireSourceAccess($observer, $id)['sourceActivityAt'] === $old, 'retry after rollback reloads current activity and rights');
    $access->assertCargoAllowed(['metals' => 1, 'ice' => 2, 'carbon_compounds' => 3], ['atomic_3d_printer', 'steel_bar']);
    $assert(true, 'transported equipment and resources remain allowed');
    // There are no Mannys in this fixture and no minimum fuel is required.
    $db->prepare('UPDATE neumann_probes SET deuterium_stock=0 WHERE id=?')->execute([$target->id]);
    $assert($access->requireSourceAccess($observer, $id)['container']->id === $core->id, 'no fuel or Manny reserve threshold blocks cargo');
    $expect('protected_cargo', static fn() => $access->assertCargoAllowed(['deuterium' => 1], []));
    $expect('protected_cargo', static fn() => $access->assertCargoAllowed([], ['manny']));
    $expect('protected_cargo', static fn() => $access->assertCargoAllowed([], ['additional_container']));
    $expect('bad_request', static fn() => $access->assertCargoAllowed(['unobtainium' => 1], []));
    $db->prepare('UPDATE storage_containers SET probe_id=? WHERE id=?')->execute([$observer->id, $core->id]);
    $expect('not_found', static fn() => $access->requireSourceAccess($observer, $id));
    $db->prepare('UPDATE storage_containers SET probe_id=? WHERE id=?')->execute([$target->id, $core->id]);
    $db->prepare('DELETE FROM storage_containers WHERE id=?')->execute([$core->id]);
    $expect('not_found', static fn() => $access->requireSourceAccess($observer, $id));
    $expect('not_found', static fn() => $access->resolveSource($id));
    $db->prepare('DELETE FROM storage_containers WHERE probe_id=?')->execute([$otherTarget->id]);
    $db->prepare('DELETE FROM neumann_probes WHERE player_id=?')->execute([$victim->id]);
    $db->prepare('DELETE FROM players WHERE id=?')->execute([$victim->id]);
    $expect('not_found', static fn() => $access->inspectionTarget($observer, $target->id));
    $expect('not_found', static fn() => $access->requireSourceAccess($observer, $id, $old, $victim->id));
};
