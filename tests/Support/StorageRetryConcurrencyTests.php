<?php

declare(strict_types=1);
require_once __DIR__ . '/StorageRetryFixture.php';

(static function () use ($connect, $race, $assert, $directory, $mysqlConfig): void {
    foreach (['two_workers','cleanup_recall'] as $scenario) {
        $db = $connect(); $f = probeLootingTransferFixture($db,$directory);
        $db->exec("UPDATE scheduled_events SET run_at='9999-12-31T00:00:00+00:00' WHERE status='pending'");
        $a = probeLootingTransferActors($f,$db,'V6 '.$scenario);
        $t = $f['transfers']->start($a['probe'],$a['manny']->uid,$a['payload'])['transfer'];
        $id = probeLootingTransferDue($f,$db,$t['id']);
        if ($scenario === 'cleanup_recall') {
            $event = $f['events']->findById($id); $context = $f['events']->retryableTaskContext($event);
            $attempt = $f['events']->storageRecovery()->beginAttempt($event,$context);
            $f['events']->storageRecovery()->report($attempt,$event,$context,null,new \VonNeumannGame\Database\SchedulerRetryPolicy(),new RuntimeException('permanent'));
            $db->prepare('UPDATE scheduled_events SET run_at=? WHERE id=?')->execute([gmdate('c',time()-1),$id]);
        }
        $f = $db = null;
        $worker = static fn(PDO $db): array => storageRetryScheduler($db,probeLootingTransferFixture($db,$directory), static function (): void {})->processDueEvents(1);
        $other = $scenario === 'two_workers' ? $worker : static function (PDO $db) use ($directory,$a): bool {
            probeLootingTransferFixture($db,$directory)['mining']->recallManny($a['probe'],$a['manny']->uid); return true;
        };
        $results = $race([$worker,$other]);
        $assert($results[0]['ok'] && $results[1]['ok'], 'V6 concurrent '.$scenario.' serialize: '.json_encode($results));
        $db = $connect(); $f = probeLootingTransferFixture($db,$directory);
        $row = $f['rows']->findByPublicId($t['id']);
        $assert($row['status'] === ($scenario === 'two_workers' ? 'succeeded' : 'failed'), 'V6 concurrent '.$scenario.' has one terminal result');
        $assert($f['containers']->resourceAmounts($a['core']->id,true)['metals'] === ($scenario === 'two_workers' ? 0.15 : 0.2), 'V6 concurrent '.$scenario.' conserves cargo');
        $count = (int)$db->query('SELECT COUNT(*) FROM probe_damage_warnings WHERE probe_id='.$a['target']->id)->fetchColumn();
        $assert($count === ($scenario === 'two_workers' ? 1 : 0), 'V6 concurrent '.$scenario.' emits no duplicate alert');
        if ($scenario === 'cleanup_recall') {
            probeInspectionDue($f,$f['mannies']->findById($a['manny']->id));
            storageRetryScheduler($db,$f,static function (): void {})->processDueEvents(1);
            $assert($f['mannies']->findById($a['manny']->id)->isOnProbe(), 'V6 concurrent recall leaves one return that completes');
        }
        $f = $db = null;
    }
    foreach (['before_commit','after_commit'] as $phase) {
        $db=$connect(); $f=probeLootingTransferFixture($db,$directory);
        $db->exec("UPDATE scheduled_events SET run_at='9999-12-31T00:00:00+00:00' WHERE status='pending'");
        $a=probeLootingTransferActors($f,$db,'V6 crash '.$phase);
        $t=$f['transfers']->start($a['probe'],$a['manny']->uid,$a['payload'])['transfer'];
        $eventId=probeLootingTransferDue($f,$db,$t['id']);
        $f=$db=null;
        $pid=pcntl_fork();
        if ($pid === -1) { throw new RuntimeException('Cannot fork crash test'); }
        if ($pid === 0) {
            $db=$connect(); $faults=new StorageRetryFaults();
            $faults->after=static function (string $sql) use ($db,$phase): void {
                // Exit bypasses exception/finally cleanup, as a terminated worker does.
                if (($phase === 'before_commit' && str_contains($sql,' SET amount=ROUND(amount-CAST'))
                    || ($phase === 'after_commit' && str_contains($sql,'DELETE FROM ') && str_contains($sql,' WHERE token=?') && !$db->inTransaction())) { exit(86); }
            };
            $db->setAttribute(PDO::ATTR_STATEMENT_CLASS,[StorageRetryStatement::class,[$faults]]);
            storageRetryScheduler($db,probeLootingTransferFixture($db,$directory),static function (): void {})->processDueEvents(1);
            exit(87);
        }
        pcntl_waitpid($pid,$status);
        $assert(pcntl_wifexited($status) && pcntl_wexitstatus($status)===86,'V6 worker really exits '.$phase);
        $db=$connect(); $f=probeLootingTransferFixture($db,$directory);
        $guard=$f['events']->storageRecovery()->find($eventId);
        if ($phase === 'before_commit') {
            $assert($guard !== null && $f['rows']->findByPublicId($t['id'])['status']==='queued','V6 crash rolls back business but preserves committed intent');
            $db->prepare('UPDATE manny_task_recoveries SET expires_at=0 WHERE event_id=?')->execute([$eventId]);
            storageRetryScheduler($db,$f,static function (): void {})->processDueEvents(1);
            $assert($f['transfers']->get($a['probe'],$t['id'])['error']['code']==='technical_failure','V6 restart after crash executes cleanup only');
        } else {
            $assert($guard === null && $f['rows']->findByPublicId($t['id'])['status']==='succeeded','V6 crash after commit preserves delivered result and removes intent');
            $assert(storageRetryScheduler($db,$f,static function (): void {})->processDueEvents(1)['due']===0,'V6 committed crash cannot deliver again');
        }
        $assert($f['containers']->resourceAmounts($a['core']->id,true)['metals']===($phase==='before_commit'?0.2:0.15),'V6 '.$phase.' crash conserves cargo');
        $f=$db=null;
    }
    if ($mysqlConfig === null) { return; }
    $wait = static function (string $path): void {
        $until = microtime(true)+15;
        while (!is_file($path)) { if (microtime(true)>$until) { throw new RuntimeException('V6 SQL contention timeout'); } usleep(10000); clearstatcache(true,$path); }
    };
    foreach ([1205,1213] as $code) {
        $db = $connect(); $f = probeLootingTransferFixture($db,$directory);
        $db->exec("UPDATE scheduled_events SET run_at='9999-12-31T00:00:00+00:00' WHERE status='pending'");
        $a = probeLootingTransferActors($f,$db,'V6 real '.$code);
        $t = $f['transfers']->start($a['probe'],$a['manny']->uid,$a['payload'])['transfer'];
        $eventId = probeLootingTransferDue($f,$db,$t['id']); $containerId = $a['core']->id;
        $held=$directory.'/v6-held-'.$code; $requested=$directory.'/v6-requested-'.$code; $finished=$directory.'/v6-finished-'.$code;
        $f=$db=null;
        $results=$race([
            static function (PDO $db) use ($code,$containerId,$eventId,$held,$requested,$finished,$wait): bool {
                $db->beginTransaction();
                try {
                    $db->prepare('SELECT id FROM storage_containers WHERE id=? FOR UPDATE')->execute([$containerId]);
                    if ($code === 1213) {
                        $insert=$db->prepare('INSERT INTO sector_effect_locks(sector_x,sector_y,sector_z) VALUES(?,?,?)');
                        for ($i=0;$i<100;$i++) { $insert->execute([961213,$i,0]); }
                    }
                    file_put_contents($held,'held');
                    if ($code === 1205) { $wait($finished); }
                    else { $wait($requested); usleep(100000); $db->prepare('UPDATE scheduled_events SET updated_at=updated_at WHERE id=?')->execute([$eventId]); }
                    $db->commit();
                } finally { if ($db->inTransaction()) { $db->rollBack(); } }
                return true;
            },
            static function (PDO $db) use ($directory,$containerId,$code,$held,$requested,$finished,$wait): array {
                $wait($held); $db->exec('SET SESSION innodb_lock_wait_timeout='.($code===1205?1:10));
                $db->setAttribute(PDO::ATTR_STATEMENT_CLASS,[MiningRetrySignalStatement::class,[$containerId,$requested]]);
                $records=[];
                $scheduler=storageRetryScheduler($db,probeLootingTransferFixture($db,$directory),static function (array $r) use (&$records): void {$records[]=$r;});
                try { $stats=$scheduler->processDueEvents(1); } finally { file_put_contents($finished,'done'); }
                return compact('stats','records');
            }
        ]);
        $assert($results[0]['ok'] && $results[1]['ok'],'V6 native contention workers settle '.$code.': '.json_encode($results));
        $r=$results[1]['result'];
        $assert($r['stats']['deferred']===1 && $r['records'][0]['sql_code']===$code,'V6 reports actual MariaDB '.$code);
        $db=$connect(); $f=probeLootingTransferFixture($db,$directory);
        $assert($f['rows']->findByPublicId($t['id'])['status']==='queued' && $f['containers']->resourceAmounts($a['core']->id,true)['metals']===0.15,'V6 SQL victim rolls back delivery and preserves reservation');
        $assert($f['events']->storageRecovery()->find($eventId)===null,'V6 known native rollback permits delivery retry');
        $db->prepare('UPDATE scheduled_events SET run_at=? WHERE id=?')->execute([gmdate('c',time()-1),$eventId]);
        storageRetryScheduler($db,$f,static function (): void {})->processDueEvents(1);
        $assert($f['rows']->findByPublicId($t['id'])['status']==='succeeded','V6 native conflict recovers automatically');
        $f=$db=null;
    }
})();
