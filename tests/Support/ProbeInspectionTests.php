<?php

declare(strict_types=1);
require_once __DIR__ . '/ProbeInspectionFixture.php';
require_once __DIR__ . '/MiningRetryFixture.php';

(static function () use ($test): void {
    $db = new MiningRetryFaultPdo();
    (new \VonNeumannGame\Database\SchemaInitializer('sqlite'))->initialize($db);
    $directory = sys_get_temp_dir() . '/vng-inspection-' . bin2hex(random_bytes(6));
    $f = probeInspectionFixture($db, $directory);
    $sector = new \VonNeumannGame\Sector\SectorCoordinates(510, 510, 0);
    [$observer, $manny] = miningAtomicActor($f, 'Inspection origin', $sector);
    [$victim] = miningAtomicActor($f, 'Inspection victim', $sector);
    $objectId = 'probe-' . $victim->id;
    $db->prepare('UPDATE players SET last_game_action_at=? WHERE id=?')->execute([gmdate('c', time() - 60*86400 - 10), $victim->playerId]);
    $manny = $f['mining']->startInspectSectorObject($observer, $manny->uid, $objectId);
    $test->assertEquals(14, strtotime($manny->taskEndsAt) - strtotime($manny->taskStartedAt), 'probe inspection uses twice configured travel duration');
    $public = $f['mining']->publicArray($observer, $manny);
    $test->assertEquals('probe', $public['task']['target']['type'], 'inspection exposes probe target');
    $test->assert(!isset($public['task']['inspectionActor']), 'frozen delivery metadata is private');
    $id = probeInspectionDue($f, $manny);
    $test->assertEquals([$observer->id], $f['events']->probeIdsFor($f['events']->findById($id)), 'inspection admission never locks the victim');
    // Fail after alert INSERT: proof, rights, claim and task must all roll back.
    $db->faultSql = 'INSERT INTO probe_damage_warnings'; $db->faultCode = 19;
    try { probeInspectionExecute($f, $id); $test->assert(false, 'fault must propagate'); }
    catch (PDOException) { $test->assert(true, 'fault after alert insertion propagates'); }
    $test->assertEquals(0, (int) $db->query('SELECT COUNT(*) FROM probe_looting_alert_deliveries')->fetchColumn(), 'failed alert rolls back proof');
    $test->assertEquals([], $f['knowledge']->findForPlayer($observer->playerId, [$victim->id]), 'failed alert rolls back knowledge');
    $test->assertEquals(0, (int) $db->query('SELECT COUNT(*) FROM probe_damage_warnings')->fetchColumn(), 'failed alert rolls back alert');
    $test->assertEquals('pending', $f['events']->findById($id)->status, 'failed alert rolls back event claim');
    $test->assertEquals('inspecting_sector_object', $f['mannies']->findById($manny->id)->currentTask, 'failed alert preserves task');
    // A disappearance observed only after claiming the delivery proof is a
    // business failure: its savepoint must not commit a phantom proof/knowledge.
    $db->exec("CREATE TRIGGER inspection_target_loss AFTER INSERT ON probe_looting_alert_deliveries BEGIN UPDATE neumann_probes SET status='dead' WHERE id=" . $victim->id . "; END");
    probeInspectionExecute($f, $id);
    $db->exec('DROP TRIGGER inspection_target_loss');
    $test->assertEquals('target_unavailable', $f['mannies']->findById($manny->id)->taskPayload['failureReason'], 'disappearance after proof insert becomes terminal inspection failure');
    $test->assertEquals(0, (int) $db->query('SELECT COUNT(*) FROM probe_looting_alert_deliveries')->fetchColumn(), 'business failure rolls back its partial delivery proof');
    $test->assertEquals([], $f['knowledge']->findForPlayer($observer->playerId, [$victim->id]), 'business failure grants no partial knowledge');
    $manny = $f['mining']->startInspectSectorObject($observer, $manny->uid, $objectId);
    $id = probeInspectionDue($f, $manny);
    $db->prepare('UPDATE neumann_probes SET name=? WHERE id=?')->execute(['renamed-origin', $observer->id]);
    $db->prepare('UPDATE mannies SET name=? WHERE id=?')->execute(['renamed-manny', $manny->id]);
    probeInspectionExecute($f, $id);
    $done = $f['mannies']->findById($manny->id);
    $test->assertEquals('inactive', $done->taskPayload['probeReport']['activityStatus'], 'inactive inspection records binary report');
    $test->assert($done->isOnProbe() && $done->currentTask === null, 'inspection returns its Manny aboard');
    $test->assertEquals('done', $f['events']->findById($id)->status, 'completion acknowledges event');
    $test->assertEquals(1, count($f['knowledge']->findForPlayer($observer->playerId, [$victim->id])), 'completed inspection grants shared knowledge');
    $test->assertEquals(2, (int) $db->query('SELECT COUNT(*) FROM probe_damage_warnings')->fetchColumn(), 'one victim alert and one observer report');
    $message = $db->query('SELECT message FROM probe_damage_warnings WHERE probe_id=' . $victim->id)->fetchColumn();
    $test->assert(str_contains($message, $observer->name) && str_contains($message, $manny->name) && str_contains($message, 'systèmes de sécurité'), 'victim alert names actor and origin with wake-up invitation');
    $f['alerts']->deleteAllForProbe($victim->id);
    probeInspectionExecute($f, $id);
    $test->assertEquals(1, (int) $db->query('SELECT COUNT(*) FROM probe_damage_warnings')->fetchColumn(), 'replay after deleted alert does not deliver again');
    $again = $f['mining']->startInspectSectorObject($observer, $manny->uid, $objectId);
    probeInspectionExecute($f, probeInspectionDue($f, $again));
    $test->assertEquals(1, count($f['knowledge']->findForPlayer($observer->playerId, [$victim->id])), 'repeated inactive inspection grants no additional rights');
    $test->assertEquals(3, (int) $db->query('SELECT COUNT(*) FROM probe_damage_warnings')->fetchColumn(), 'distinct inactive inspections do not coalesce identical reports');
    // Another inspection at the same deadline is a distinct event, not text-deduplicated.
    $repeat = $f['mining']->startInspectSectorObject($observer, $manny->uid, $objectId);
    $repeatId = probeInspectionDue($f, $repeat);
    $db->prepare('UPDATE players SET last_game_action_at=? WHERE id=?')->execute([gmdate('c'), $victim->playerId]);
    probeInspectionExecute($f, $repeatId);
    $test->assertEquals('active', $f['mannies']->findById($manny->id)->taskPayload['probeReport']['activityStatus'], 'wake during inspection produces active result');
    $test->assertEquals(5, (int) $db->query('SELECT COUNT(*) FROM probe_damage_warnings')->fetchColumn(), 'new event emits both alerts even when texts coincide');
    $oldReference = $f['knowledge']->findForPlayer($observer->playerId, [$victim->id])[$victim->id]['observed_activity_at'];
    $test->assert($oldReference !== $f['players']->findById($victim->playerId)->lastGameActionAt, 'active inspection grants no refreshed knowledge');
    // Local probes with a remote Manny cannot inherit generic SCUT access.
    $remote = $f['mannies']->findById($manny->id);
    $remote->locationType = 'sector'; $remote->sector = new \VonNeumannGame\Sector\SectorCoordinates(512,510,0); $remote->storageContainerId = null; $f['mannies']->save($remote);
    try { $f['inspections']->target($observer, $remote, $objectId, new DateTimeImmutable()); $test->assert(false, 'remote inspection must refuse'); }
    catch (\VonNeumannGame\Service\MannyActionException $error) { $test->assertEquals('not_found', $error->errorCode, 'probe branch rejects remote Manny regardless of SCUT'); }
    $remote->locationType = 'probe'; $remote->sector = null; $f['storage']->placeMannyOnProbe($observer, $remote); $f['mannies']->save($remote);
    $lost = $f['mining']->startInspectSectorObject($observer, $remote->uid, $objectId);
    $lostId = probeInspectionDue($f, $lost);
    $victim->status = \VonNeumannGame\Domain\ProbeStatus::Dead; $f['probes']->save($victim);
    probeInspectionExecute($f, $lostId);
    $failed = $f['mannies']->findById($manny->id);
    $test->assertEquals('target_unavailable', $failed->taskPayload['failureReason'], 'terminal target fails inspection without inventory');
    $test->assert(!isset($failed->taskPayload['probeReport']) && $failed->isOnProbe(), 'missing target still returns the Manny');
    $test->assertEquals(5, (int) $db->query('SELECT COUNT(*) FROM probe_damage_warnings')->fetchColumn(), 'missing target emits no completed inspection alert');
    $removedPlayer = $f['players']->createPlayer('inspection-removed-target', null);
    $removed = $f['probes']->createForPlayer($removedPlayer->id, 'Removed target', $sector);
    $pending = $f['mining']->startInspectSectorObject($observer, $manny->uid, 'probe-' . $removed->id);
    $pendingId = probeInspectionDue($f, $pending);
    $db->prepare('DELETE FROM neumann_probes WHERE id=?')->execute([$removed->id]);
    probeInspectionExecute($f, $pendingId);
    $test->assertEquals('target_unavailable', $f['mannies']->findById($manny->id)->taskPayload['failureReason'], 'physically deleted target fails inspection');
    $test->assertEquals(5, (int) $db->query('SELECT COUNT(*) FROM probe_damage_warnings')->fetchColumn(), 'physically deleted target is never recreated for an alert');
    $json = json_encode($f['mining']->publicArray($observer, $failed), JSON_THROW_ON_ERROR);
    $test->assert(!str_contains($json, $sector->toKey()) && !str_contains($json, 'last_game_action_at'), 'inspection output exposes no absolute key or activity date');
})();
