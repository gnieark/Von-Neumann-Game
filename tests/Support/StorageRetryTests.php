<?php

declare(strict_types=1);
require_once __DIR__ . '/StorageRetryFixture.php';

$runStorageRetryTests = static function (PDO $db, callable $assert, array $tables = []): void {
    $directory = sys_get_temp_dir().'/vng-v6-'.bin2hex(random_bytes(6));
    $f = probeLootingTransferFixture($db, $directory);
    // The MariaDB runner shares isolated tables with earlier fixtures that leave active tasks.
    $db->exec("UPDATE scheduled_events SET run_at='9999-12-31T00:00:00+00:00' WHERE status='pending'");
    $faults = new StorageRetryFaults($tables);
    $oldStatement = $db->getAttribute(PDO::ATTR_STATEMENT_CLASS);
    $db->setAttribute(PDO::ATTR_STATEMENT_CLASS, [StorageRetryStatement::class, [$faults]]);
    $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
    $temporary = $driver === 'mysql' ? 1205 : 5;
    $permanent = $driver === 'mysql' ? 1064 : 19;
    $records = [];
    $scheduler = storageRetryScheduler($db, $f, static function (array $r) use (&$records): void { $records[] = $r; });
    $due = static function (int $id) use ($db): void { $db->prepare('UPDATE scheduled_events SET run_at=? WHERE id=?')->execute([gmdate('c', time()-1), $id]); };
    $start = static function (string $name, bool $inspection = false) use ($db, $f): array {
        $a = probeLootingTransferActors($f, $db, 'V6 '.$name);
        if ($inspection) {
            $db->prepare('DELETE FROM player_probe_inspections WHERE player_id=?')->execute([$a['probe']->playerId]);
            $m = $f['mining']->startInspectSectorObject($a['probe'], $a['manny']->uid, 'probe-'.$a['target']->id);
            $a['eventId'] = probeInspectionDue($f, $m);
        } else {
            $a['transfer'] = $f['transfers']->start($a['probe'], $a['manny']->uid, $a['payload'])['transfer'];
            $a['eventId'] = probeLootingTransferDue($f, $db, $a['transfer']['id']);
        }
        return $a;
    };
    $alerts = static function (array $a) use ($db): int { return (int)$db->query('SELECT COUNT(*) FROM probe_damage_warnings WHERE probe_id='.$a['target']->id)->fetchColumn(); };
    $checkRollback = static function (array $a, bool $inspection) use ($assert, $f, $alerts): void {
        $assert($alerts($a) === 0, 'V6 rollback removes partial victim alerts');
        if ($inspection) { $assert($f['knowledge']->findForPlayer($a['probe']->playerId, [$a['target']->id]) === [], 'V6 rollback removes inspection rights'); }
        else {
            $assert($f['rows']->findByPublicId($a['transfer']['id'])['status'] === 'queued', 'V6 rollback restores queued transfer');
            $assert($f['containers']->resourceAmounts($a['core']->id, true)['metals'] === 0.15, 'V6 rollback preserves reserved source cargo');
        }
    };
    try {
        // Replay additive migration against active tasks; counters, dates and reservations stay untouched.
        $a = $start('migration');
        $snapshot = $f['rows']->findByPublicId($a['transfer']['id']);
        foreach ([1,2] as $_) { foreach ((new \VonNeumannGame\Database\SchemaInitializer($driver))->schedulerStorageRecoveryStatements() as $sql) { $db->exec($sql); } }
        $assert($snapshot === $f['rows']->findByPublicId($a['transfer']['id']), 'V6 additive migration replay preserves active transfers');
        $scheduler->processDueEvents();
        foreach ([false, true] as $inspection) {
            $phases = ['intent' => 'INSERT INTO manny_task_recoveries', 'admission' => 'INSERT INTO probe_operations',
                'claim' => "SET status = 'running'", 'proof' => 'INSERT INTO probe_looting_alert_deliveries',
                'alert' => 'INSERT INTO probe_damage_warnings', 'task' => 'UPDATE mannies SET',
                'ack' => "SET status = 'done'", 'intent_finish' => 'DELETE FROM manny_task_recoveries WHERE event_id=? AND task_identity=?'];
            if ($inspection) { $phases['knowledge'] = 'INSERT INTO player_probe_inspections'; }
            else { $phases += ['debit' => ' SET amount=ROUND(amount-CAST', 'credit' => 'INSERT INTO storage_container_resources(',
                'reservation' => 'DELETE FROM sector_storage_resource_reservations', 'settlement' => 'SET status=?,version=version+1']; }
            $phases['commit'] = null;
            foreach ($phases as $phase => $sql) {
                $a = $start(($inspection ? 'inspection ' : 'transfer ').$phase, $inspection);
                $task = $f['mannies']->findById($a['manny']->id);
                if ($phase === 'commit') {
                    $faults->after = static function (string $sql) use ($db, $faults, $temporary): void {
                        if (!str_contains($sql, 'DELETE FROM manny_task_recoveries WHERE event_id=? AND task_identity=?')) { return; }
                        $faults->after = null;
                        $db->beforeCommit = static function () use ($db, $temporary): void {
                            $db->beforeCommit = null;
                            $error = new PDOException('PRIVATE commit'); $error->errorInfo = ['HY000',$temporary,'PRIVATE']; throw $error;
                        };
                    };
                } else { $faults->once($sql, $temporary); }
                $stats = $scheduler->processDueEvents();
                $assert($faults->after === null && $stats['deferred'] === 1, 'V6 native conflict deferred after '.$phase);
                $checkRollback($a, $inspection);
                $after = $f['mannies']->findById($task->id);
                $assert([$task->taskStartedAt,$task->taskEndsAt,$task->taskPayload] === [$after->taskStartedAt,$after->taskEndsAt,$after->taskPayload], 'V6 backoff preserves business deadline and task');
                $assert($f['events']->storageRecovery()->find($a['eventId']) === null, 'V6 known rollback releases execution intent');
                $due($a['eventId']); $scheduler->processDueEvents();
                $assert($alerts($a) === 1, 'V6 '.$phase.' retry commits exactly one alert');
                if (!$inspection) { $assert($f['rows']->findByPublicId($a['transfer']['id'])['status'] === 'succeeded', 'V6 retries deliver once'); }
                $assert($scheduler->processDueEvents()['due'] === 0, 'V6 completed event cannot replay');
            }
        }
        $a = $start('backoff'); $records = [];
        foreach (range(1,6) as $i) {
            $due($a['eventId']);
            if ($i === 5) { $db->prepare('UPDATE scheduled_events SET conflict_started_at=? WHERE id=?')->execute([gmdate('c',time()-901),$a['eventId']]); }
            $faults->once('UPDATE mannies SET', $driver === 'mysql' ? [1205,1213,3572][$i%3] : [5,6][$i%2]);
            $scheduler->processDueEvents();
            $event = $f['events']->findById($a['eventId']);
            $assert($event->conflictCount === $i && $event->attempts === 0, 'V6 native conflict series persists across rolled-back claims');
            $assert(strtotime($event->runAt)-time() <= 300, 'V6 backoff is bounded');
        }
        $assert(count(array_filter($records, static fn($r) => $r['alert'] ?? false)) === 1, 'V6 prolonged conflict emits one diagnostic alert');
        $assert($records[0]['metric'] === 'scheduler_storage' && !str_contains(json_encode($records), 'PRIVATE'), 'V6 sanitized storage diagnostics');
        // A fresh read after a known rollback must see wakeup, not deliver the old reservation.
        $db->prepare('UPDATE players SET last_game_action_at=? WHERE id=?')->execute([gmdate('c'),$a['target']->playerId]);
        $due($a['eventId']); $scheduler->processDueEvents();
        $assert($f['transfers']->get($a['probe'],$a['transfer']['id'])['error']['code'] === 'target_reactivated', 'V6 retry reloads source eligibility');
        probeInspectionDue($f,$f['mannies']->findById($a['manny']->id)); $scheduler->processDueEvents();

        foreach ([false,true] as $inspection) {
            $a = $start('permanent'.(int)$inspection,$inspection);
            $faults->once('UPDATE mannies SET',$permanent);
            $stats = $scheduler->processDueEvents();
            $assert($stats['failed'] === 1, 'V6 permanent failure is diagnosed');
            $checkRollback($a,$inspection);
            $guard = $f['events']->storageRecovery()->find($a['eventId']);
            $assert($guard['state'] === 'cleanup' && $guard['owner_token'] === null, 'V6 permanent failure durably records cleanup');
            $due($a['eventId']); $faults->once('UPDATE mannies SET',$temporary); $scheduler->processDueEvents();
            $assert($f['events']->storageRecovery()->find($a['eventId'])['state'] === 'cleanup', 'V6 cleanup conflict retains abandonment');
            $checkRollback($a,$inspection);
            $due($a['eventId']); $faults->once('UPDATE mannies SET',$permanent); $scheduler->processDueEvents();
            $assert($f['events']->storageRecovery()->find($a['eventId'])['state'] === 'cleanup', 'V6 permanent cleanup error remains scheduled');
            $due($a['eventId']); $scheduler->processDueEvents();
            $m = $f['mannies']->findById($a['manny']->id);
            $assert($m->currentTask === 'returning', 'V6 permanent failure automatically schedules survivor return');
            $assert($alerts($a) === 0, 'V6 abandonment never announces a delivery');
            if ($inspection) {
                $public = $f['mining']->publicArray($a['probe'],$m);
                $assert(($public['task']['failureReason'] ?? null) === 'technical_failure' && !isset($public['task']['probeReport']), 'V6 abandoned inspection exposes reason without success report');
            }
            if (!$inspection) {
                $result = $f['transfers']->get($a['probe'],$a['transfer']['id']);
                $assert($result['status'] === 'failed' && $result['error']['code'] === 'technical_failure', 'V6 public durable technical failure');
                $assert($f['containers']->resourceAmounts($a['core']->id,true)['metals'] === 0.2, 'V6 cleanup releases rather than debits');
                $f['transfers']->complete($a['transfer']['id'],gmdate('c'));
                $assert($m->taskEndsAt === $f['mannies']->findById($m->id)->taskEndsAt, 'V6 duplicate cleanup cannot schedule another return');
            }
            probeInspectionDue($f,$m); $faults->once('UPDATE mannies SET',$temporary); $scheduler->processDueEvents();
            $assert($f['mannies']->findById($m->id)->currentTask === 'returning', 'V6 return conflict rolls back docking');
            $due($a['eventId']); $scheduler->processDueEvents();
            $assert($f['mannies']->findById($m->id)->isOnProbe(), 'V6 automatic return recovers without manual recall');
        }

        foreach (['missing_source','waiting','depot'] as $scenario) {
            $a = probeLootingTransferActors($f,$db,'V6 '.$scenario);
            if ($scenario === 'depot') {
                $depot = (new \VonNeumannGame\Repository\GerminationDepotRepository($db))->create(960001,$a['probe']->currentSector,gmdate('c'));
                $db->prepare('INSERT INTO germination_depot_resources(depot_id,resource_type,amount,reserved_amount) VALUES(?,?,?,0)')->execute([$depot['id'],'metals',0.2]);
                $db->prepare("UPDATE germination_depots SET state='open' WHERE id=?")->execute([$depot['id']]);
                (new \VonNeumannGame\Repository\GerminationDepotRepository($db))->recordInspection((int)$depot['id'],$a['probe']->id,gmdate('c'),gmdate('c'));
                $a['payload']['objectId'] = $depot['public_id'];
            }
            $a['transfer'] = $f['transfers']->start($a['probe'],$a['manny']->uid,$a['payload'])['transfer'];
            $a['eventId'] = probeLootingTransferDue($f,$db,$a['transfer']['id']);
            $faults->once('UPDATE mannies SET',$permanent); $scheduler->processDueEvents();
            if ($scenario === 'missing_source') { $db->exec('DELETE FROM storage_container_resources WHERE container_id='.$a['core']->id); }
            if ($scenario === 'waiting') {
                $destination = $f['containers']->findByUidForProbe($a['probe']->id,'probe-core');
                $f['containers']->setResourceAmount($destination->id,'ice',1);
            }
            $due($a['eventId']); $scheduler->processDueEvents();
            $assert($f['transfers']->get($a['probe'],$a['transfer']['id'])['error']['code'] === 'technical_failure', 'V6 '.$scenario.' cleanup completes without delivery');
            if ($scenario === 'missing_source') { $assert($f['containers']->resourceAmounts($a['core']->id) === [], 'V6 cleanup never recreates missing cargo'); }
            if ($scenario === 'depot') {
                $q = $db->prepare('SELECT amount,reserved_amount FROM germination_depot_resources WHERE depot_id=?'); $q->execute([$depot['id']]); $stock=$q->fetch();
                $assert((float)$stock['amount'] === 0.2 && (float)$stock['reserved_amount'] === 0.0, 'V6 ordinary depot cleanup preserves stock and releases reservation');
            }
            probeInspectionDue($f,$f['mannies']->findById($a['manny']->id)); $scheduler->processDueEvents();
            if ($scenario === 'waiting') {
                $m = $f['mannies']->findById($a['manny']->id);
                $assert($m->currentTask === 'waiting_for_space','V6 cleanup return retains waiting for room');
                $f['containers']->setResourceAmount($destination->id,'ice',0);
                $due($a['eventId']); $faults->once('UPDATE mannies SET',$temporary); $scheduler->processDueEvents();
                $assert($f['mannies']->findById($m->id)->currentTask === 'waiting_for_space','V6 waiting conflict preserves task');
                $due($a['eventId']); $scheduler->processDueEvents();
            }
            $assert($f['mannies']->findById($a['manny']->id)->isOnProbe(),'V6 '.$scenario.' survivor returns automatically');
        }

        // An identical event ID and task type do not authorize an old worker after replacement.
        $a = $start('replacement fence');
        $event = $f['events']->findById($a['eventId']); $context = $f['events']->retryableTaskContext($event);
        $attempt = $f['events']->storageRecovery()->beginAttempt($event,$context);
        $m = $f['mannies']->findById($a['manny']->id); $m->taskPayload['replacementIdentity'] = 'new task'; $f['mannies']->save($m);
        $db->beginTransaction();
        try {
            $f['events']->claim($f['events']->findById($event->id));
            $f['events']->storageRecovery()->lockOwned($attempt);
            $assert(false,'V6 replaced task must reject old intent');
        } catch (\VonNeumannGame\Repository\ScheduledEventLeaseLostException) { $assert(true,'V6 same-type replacement rejects old intent before business writes'); }
        finally { $db->rollBack(); }
        $report = $f['events']->storageRecovery()->report($attempt,$event,$context,null,new \VonNeumannGame\Database\SchedulerRetryPolicy(),new RuntimeException());
        $assert($report === null,'V6 old reporter cannot abandon replacement');
        $scheduler->processDueEvents();
        $assert($f['rows']->findByPublicId($a['transfer']['id'])['status'] === 'succeeded','V6 replacement owns fresh execution');

        // A reporting outage leaves the precommitted intent. New workers must never redeliver.
        $a = $start('reporting outage');
        $faults->once('UPDATE mannies SET',$permanent, static function (string $sql) use ($faults): void {
            if (!str_contains($sql,"SET state='cleanup'")) { return; }
            $faults->after = null;
            throw new RuntimeException('database unavailable while reporting');
        });
        try { $scheduler->processDueEvents(); $assert(false,'V6 reporting outage must surface'); }
        catch (RuntimeException $e) { $assert($e->getMessage() === 'database unavailable while reporting','V6 does not pretend cleanup was recorded during outage'); }
        $guard = $f['events']->storageRecovery()->find($a['eventId']);
        $assert($guard['state'] === 'executing', 'V6 precommitted obligation survives reporting outage');
        $assert($scheduler->processDueEvents()['deferred'] === 1, 'V6 another worker respects intent lease');
        $db->prepare('UPDATE manny_task_recoveries SET expires_at=0 WHERE event_id=?')->execute([$a['eventId']]);
        $scheduler->processDueEvents();
        $assert($f['transfers']->get($a['probe'],$a['transfer']['id'])['error']['code'] === 'technical_failure','V6 expired uncertain execution only cleans up');
        probeInspectionDue($f,$f['mannies']->findById($a['manny']->id)); $scheduler->processDueEvents();

        // Crash before claiming, stale reporter after recall, and replaced recovery token.
        $a = $start('crash recall');
        $event = $f['events']->findById($a['eventId']); $context = $f['events']->retryableTaskContext($event);
        $attempt = $f['events']->storageRecovery()->beginAttempt($event,$context);
        $f['mining']->recallManny($a['probe'],$a['manny']->uid);
        $m = $f['mannies']->findById($a['manny']->id);
        $report = $f['events']->storageRecovery()->report($attempt,$event,$context,null,new \VonNeumannGame\Database\SchedulerRetryPolicy(),new RuntimeException('old worker'));
        $assert($report === null && $m->taskPayload === $f['mannies']->findById($m->id)->taskPayload, 'V6 stale worker cannot overwrite recall');
        $assert($f['transfers']->get($a['probe'],$a['transfer']['id'])['error']['code'] === 'technical_failure', 'V6 recall after uncertain execution cannot complete delivery');
        probeInspectionDue($f,$m); $scheduler->processDueEvents();
        $a = $start('lost lease'); $event = $f['events']->findById($a['eventId']); $context = $f['events']->retryableTaskContext($event);
        $old = $f['events']->storageRecovery()->beginAttempt($event,$context);
        $db->prepare('UPDATE manny_task_recoveries SET expires_at=0 WHERE event_id=?')->execute([$event->id]);
        $new = $f['events']->storageRecovery()->beginAttempt($event,$context);
        $db->beginTransaction();
        try { $f['events']->storageRecovery()->lockOwned($old); $assert(false,'V6 stale intent rejected'); }
        catch (\VonNeumannGame\Repository\ScheduledEventLeaseLostException) { $assert(true,'V6 stale intent rejected'); }
        finally { $db->rollBack(); }
        $assert($new['cleanup'] && $f['events']->storageRecovery()->report($old,$event,$context,null,new \VonNeumannGame\Database\SchedulerRetryPolicy(),new RuntimeException()) === null, 'V6 replaced intent fences old reporter');
        $db->prepare('UPDATE manny_task_recoveries SET expires_at=0 WHERE event_id=?')->execute([$event->id]);
        $scheduler->processDueEvents();
        $assert($f['containers']->resourceAmounts($a['core']->id,true)['metals'] === 0.2, 'V6 crashed worker recovery never debits');
        probeInspectionDue($f,$f['mannies']->findById($a['manny']->id)); $scheduler->processDueEvents();
        $assert((int)$db->query('SELECT COUNT(*) FROM manny_task_recoveries')->fetchColumn() === 0, 'V6 all completed recovery obligations removed atomically');
    } finally {
        $faults->after = null;
        $db->setAttribute(PDO::ATTR_STATEMENT_CLASS, $oldStatement);
    }
};
