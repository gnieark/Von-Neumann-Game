<?php

declare(strict_types=1);
require_once __DIR__ . '/ProbeLootingTransferFixture.php';

$runProbeLootingTransferTests = static function (PDO $db, callable $assert): void {
    $dir = sys_get_temp_dir().'/vng-v5-'.bin2hex(random_bytes(5)); mkdir($dir, 0700);
    $f = probeLootingTransferFixture($db, $dir);
    $expect = static function (string $code, callable $call) use ($assert): void {
        try { $call(); $assert(false, 'expected '.$code); }
        catch (\VonNeumannGame\Service\MannyActionException|\VonNeumannGame\Service\OthersActionException $e) { $assert($e->errorCode === $code, 'V5 refuses '.$code.' (got '.$e->errorCode.')'); }
    };
    $start = static fn(array $a): array => $f['transfers']->start($a['probe'], $a['manny']->uid, $a['payload'])['transfer'];
    $a = probeLootingTransferActors($f, $db, 'success');
    $db->exec('DELETE FROM mannies WHERE id='.$a['victimManny']->id);
    $t = $start($a);
    $row = $f['rows']->findByPublicId($t['id']);
    $assert($row['source_activity_at'] === $a['old'] && (int)$row['source_probe_id'] === $a['target']->id, 'V5 persists immutable source generation even without victim Manny/fuel');
    $assert($f['containers']->resourceAmounts($a['core']->id, true)['metals'] === 0.15, 'V5 reserves source stock');
    $expect('storage_reserved', static fn() => $f['containers']->assertNoStorageTransfer($a['core']->id));
    $a['probe']->name='Renamed probe'; $f['probes']->save($a['probe']);
    $m=$f['mannies']->findById($a['manny']->id);$m->name='Renamed Manny';$f['mannies']->save($m);
    probeLootingTransferExecute($f, probeLootingTransferDue($f, $db, $t['id']));
    $result=$f['transfers']->get($a['probe'],$t['id']);
    $assert($result['status']==='succeeded' && $result['result']['delivered']['resources']['metals']===0.05, 'V5 scheduler delivers reserved resources');
    $assert($f['mannies']->findById($m->id)->isOnProbe(), 'V5 successful Manny docks');
    $alerts=$db->query("SELECT message FROM probe_damage_warnings WHERE probe_id=".$a['target']->id)->fetchAll(PDO::FETCH_COLUMN);
    $assert(count($alerts)===1 && str_contains($alerts[0], 'V5 pillard success') && !str_contains($alerts[0], 'Renamed') && str_contains($alerts[0], '0.05 ECE'), 'V5 alert freezes actor names and actual cargo');
    $db->exec('DELETE FROM probe_damage_warnings WHERE probe_id='.$a['target']->id);
    $f['transfers']->complete($t['id'],gmdate('c'));
    $assert((int)$db->query('SELECT COUNT(*) FROM probe_damage_warnings WHERE probe_id='.$a['target']->id)->fetchColumn()===0, 'V5 replay after alert deletion does not notify again');
    $db->prepare('UPDATE players SET last_game_action_at=? WHERE id=?')->execute([gmdate('c'),$a['target']->playerId]);
    $f['external']->transfers->cleanPlayer($a['target']->playerId);
    $assert($f['transfers']->get($a['probe'],$t['id'])['status']==='succeeded', 'V5 wakeup keeps committed loot');

    $a=probeLootingTransferActors($f,$db,'invalidated');$t=$start($a);
    $m=$f['mannies']->findById($a['manny']->id);$event=$f['events']->findById($m->taskScheduledEventId);
    $before=(int)$db->query('SELECT COUNT(*) FROM probe_damage_warnings')->fetchColumn();
    $db->prepare('UPDATE players SET last_game_action_at=? WHERE id=?')->execute([gmdate('c'),$a['target']->playerId]);
    $expect('target_reactivated', static fn()=>$f['external']->inventory($a['probe'],$a['payload']['objectId']));
    $row=$f['rows']->findByPublicId($t['id']);
    $assert($row['status']==='queued' && $row['invalidation_reason']==='target_reactivated' && $row['reservations_released_at']!==null,'V5 refusal commits invalidation and release without completing transfer');
    $assert($f['events']->findById($event->id)->runAt===$event->runAt && $f['mannies']->findById($m->id)->currentTask===\VonNeumannGame\Service\MannyStorageTransferService::TASK,'V5 cleanup leaves actor and deadline unchanged');
    $assert((int)$db->query('SELECT COUNT(*) FROM probe_damage_warnings')->fetchColumn()===$before,'V5 GET cleanup emits no wakeup alert');
    $f['containers']->assertNoStorageTransfer($a['core']->id);
    $assert($f['containers']->resourceAmounts($a['core']->id,true)['metals']===0.2,'V5 released source can be reused/detached');
    $second=$f['probes']->createForPlayer($a['probe']->playerId,'Second local',$a['probe']->currentSector);
    $remote=$f['probes']->createForPlayer($a['probe']->playerId,'Remote',new \VonNeumannGame\Sector\SectorCoordinates(634,640,0));
    $db->prepare('UPDATE players SET last_game_action_at=? WHERE id=?')->execute([gmdate('c',time()-62*86400),$a['target']->playerId]);
    $f['access']->completeInspection($a['probe'],$a['target']->id);
    $db->prepare('DELETE FROM player_probe_inspections WHERE probe_id=?')->execute([$a['target']->id]);
    probeLootingTransferExecute($f,probeLootingTransferDue($f,$db,$t['id']));
    $failed=$f['transfers']->get($a['probe'],$t['id']);
    $assert($failed['status']==='failed' && $failed['error']['code']==='target_reactivated','V5 new inspection/deleted knowledge cannot revive invalidated transfer');
    $assert($f['containers']->resourceAmounts($a['core']->id,true)['metals']===0.2,'V5 invalidated transfer never debits reused stock');
    $proof=$db->prepare('SELECT probe_id FROM probe_looting_alert_deliveries WHERE event_key=? ORDER BY probe_id');$proof->execute(['transfer:'.$t['id'].':target_reactivated']);
    $assert(array_map('intval',$proof->fetchAll(PDO::FETCH_COLUMN))===[$a['probe']->id,$second->id],'V5 wakeup notifies exactly local pillager probes');
    $m=$f['mannies']->findById($m->id);
    $assert($m->currentTask===\VonNeumannGame\Domain\Manny::TASK_RETURNING && $f['events']->findById($m->taskScheduledEventId)->status==='pending','V5 failure schedules automatic return');
    probeLootingTransferExecute($f,probeInspectionDue($f,$m));
    $assert($f['mannies']->findById($m->id)->isOnProbe(),'V5 failed Manny returns without manual recall');

    foreach (['late_wake','recall','destroyed_wake','source_missing','destination_missing','moved','dead','cargo_missing','no_space','departure','departure_wake','capacity_lost','reservation_lost'] as $scenario) {
        $a=probeLootingTransferActors($f,$db,$scenario);$t=$start($a);$id=$t['id'];
        $eventId=probeLootingTransferDue($f,$db,$id);
        if (in_array($scenario,['late_wake','destroyed_wake','no_space','departure_wake'],true)) {$db->prepare('UPDATE players SET last_game_action_at=? WHERE id=?')->execute([gmdate('c'),$a['target']->playerId]);}
        if ($scenario==='source_missing') {$db->exec('DELETE FROM storage_container_resources WHERE container_id='.$a['core']->id);$db->exec('DELETE FROM storage_containers WHERE id='.$a['core']->id);}
        if ($scenario==='destination_missing') {$dest=$f['containers']->findByUidForProbe($a['probe']->id,'probe-core');$db->exec('DELETE FROM storage_container_resources WHERE container_id='.$dest->id);$db->exec('UPDATE mannies SET storage_container_id=NULL WHERE storage_container_id='.$dest->id);$db->exec('DELETE FROM storage_containers WHERE id='.$dest->id);}
        if ($scenario==='moved') {$a['target']->currentSector=new \VonNeumannGame\Sector\SectorCoordinates(632,640,0);$f['probes']->save($a['target']);}
        if ($scenario==='dead') {$a['target']->status=\VonNeumannGame\Domain\ProbeStatus::Dead;$f['probes']->save($a['target']);}
        if ($scenario==='cargo_missing') {$db->exec('DELETE FROM storage_container_resources WHERE container_id='.$a['core']->id);}
        if ($scenario==='capacity_lost') {$dest=$f['containers']->findByUidForProbe($a['probe']->id,'probe-core');$db->exec('UPDATE storage_containers SET capacity=0.01 WHERE id='.$dest->id);}
        if ($scenario==='reservation_lost') {$row=$f['rows']->findByPublicId($id);$db->exec('DELETE FROM sector_storage_capacity_reservations WHERE transfer_id='.$row['id']);}
        if ($scenario==='no_space') {$dest=$f['containers']->findByUidForProbe($a['probe']->id,'probe-core');$f['containers']->setResourceAmount($dest->id,'ice',1);}
        if ($scenario==='recall') {$f['mining']->recallManny($a['probe'],$a['manny']->uid);}
        elseif ($scenario==='destroyed_wake') {$f['transfers']->interruptManny($a['manny']->id,gmdate('c'));$db->exec('DELETE FROM mannies WHERE id='.$a['manny']->id);}
        elseif (in_array($scenario,['departure','departure_wake'],true)) {$f['transfers']->interruptProbe($a['probe']->id,gmdate('c'));}
        else {probeLootingTransferExecute($f,$eventId);}
        $r=$f['transfers']->get($a['probe'],$id);
        $assert($r['status']==='failed' && $r['error']!==null,'V5 '.$scenario.' is a durable business failure');
        $assert((array)$r['result']['delivered']['resources']===[], 'V5 '.$scenario.' credits nothing');
        $row=$f['rows']->findByPublicId($id);
        $q=$db->prepare('SELECT COUNT(*) FROM sector_storage_capacity_reservations WHERE transfer_id=?');$q->execute([$row['id']]);$assert((int)$q->fetchColumn()===0,'V5 '.$scenario.' releases capacity');
        if ($scenario==='destroyed_wake') {$assert((array)$r['result']['lost']['resources']===[] && $f['mannies']->findById($a['manny']->id)===null,'V5 destruction after wake neither debits nor recreates actor');}
        if (in_array($scenario,['departure','departure_wake'],true)) {$assert($f['mannies']->findById($a['manny']->id)->isForgotten,'V5 departure leaves surviving Manny forgotten');}
        if ($scenario==='no_space') {
            probeLootingTransferExecute($f,probeInspectionDue($f,$f['mannies']->findById($a['manny']->id)));
            $assert($f['mannies']->findById($a['manny']->id)->currentTask===\VonNeumannGame\Domain\Manny::TASK_WAITING_FOR_SPACE,'V5 automatic return persists waiting for space');
        }
    }

    $a=probeLootingTransferActors($f,$db,'protected');
    $expect('invalid_direction',static fn()=>$f['transfers']->start($a['probe'],$a['manny']->uid,array_replace($a['payload'],['direction'=>'to_storage'])));
    $expect('protected_cargo',static fn()=>$f['transfers']->start($a['probe'],$a['manny']->uid,array_replace($a['payload'],['resources'=>['deuterium'=>1]])));
    $expect('protected_cargo',static fn()=>$f['transfers']->startDeuteriumFromExternalStorage($a['probe'],$a['manny']->uid,['objectId'=>$a['payload']['objectId'],'amount'=>1]));
    $shell=$f['items']->create($a['target']->id,'additional_container','Shell',0.01,[],$a['core']->id);
    $itemPayload=['objectId'=>$a['payload']['objectId'],'containerId'=>'probe-core','direction'=>'from_storage','kind'=>'items','itemIds'=>[$shell->uid]];
    $expect('protected_cargo',static fn()=>$f['transfers']->start($a['probe'],$a['manny']->uid,$itemPayload));
    $expect('protected_cargo',static fn()=>$f['transfers']->start($a['probe'],$a['manny']->uid,array_replace($itemPayload,['itemIds'=>[$a['victimManny']->uid]])));
    $expect('protected_cargo',static fn()=>$f['transfers']->start($a['probe'],$a['manny']->uid,array_replace($itemPayload,['itemIds'=>['probe-'.$a['target']->id.'-atomic-3d-printer']])));
    $item=$f['items']->create($a['target']->id,'steel_bar','630:640:0',0.01,['recipe'=>'steel_bar','private'=>'VICTIM-PRIVATE','coordinates'=>['x'=>630,'y'=>640,'z'=>0]],$a['core']->id);
    $t=$f['transfers']->start($a['probe'],$a['manny']->uid,array_replace($itemPayload,['itemIds'=>[$item->uid]]))['transfer'];
    probeLootingTransferExecute($f,probeLootingTransferDue($f,$db,$t['id']));
    $assert($f['transfers']->get($a['probe'],$t['id'])['result']['delivered']['itemIds']===[$item->uid],'V5 transfers whole item identity');
    $q=$db->prepare('SELECT probe_id FROM probe_items WHERE uid=?');$q->execute([$item->uid]);$assert((int)$q->fetchColumn()===$a['probe']->id,'V5 item belongs to receiving probe');
    $publicCargo=$f['storage']->inventoryForProbe($a['probe'])->toArray();
    $assert(!str_contains(json_encode($publicCargo),'VICTIM-PRIVATE') && !str_contains(json_encode($publicCargo),'630:640:0'),'V5 transferred items cannot expose former owner audit or absolute coordinates');

    // Early release really allows a new transfer, without the old one freeing its claim.
    $a=probeLootingTransferActors($f,$db,'stock-reused');$oldTransfer=$start($a);
    $db->prepare('UPDATE players SET last_game_action_at=? WHERE id=?')->execute([gmdate('c'),$a['target']->playerId]);
    $f['external']->transfers->cleanPlayer($a['target']->playerId);
    $db->prepare('UPDATE players SET last_game_action_at=? WHERE id=?')->execute([gmdate('c',time()-62*86400),$a['target']->playerId]);
    $f['access']->completeInspection($a['probe'],$a['target']->id);
    $newManny=$f['mannies']->createForProbe($a['probe']->id,'New stock claimant');
    $newTransfer=$f['transfers']->start($a['probe'],$newManny->uid,$a['payload'])['transfer'];
    probeLootingTransferExecute($f,probeLootingTransferDue($f,$db,$oldTransfer['id']));
    $assert($f['containers']->resourceAmounts($a['core']->id,true)['metals']===0.15,'V5 old failure cannot release the new stock reservation');
    $oldRow=$f['rows']->findByPublicId($oldTransfer['id']);
    $debitRejected=false;
    try {
        (new \VonNeumannGame\Database\StorageTransaction($db))->run(function()use($db,$a,$oldRow):void {
            (new \VonNeumannGame\Repository\Storage\StorageLockRepository($db))->lock('container',$a['core']->id);
            (new \VonNeumannGame\Repository\Storage\InventoryTransferRepositoryFactory($db))->create('container',$a['core']->id)->debit((int)$oldRow['id'],0,['metals'=>0.05],[],gmdate('c'));
        });
    } catch (RuntimeException $e) {$debitRejected=$e->getMessage()==='Reserved resource debit invariant violated.';}
    $assert($debitRejected,'V5 conditional debit requires the exact transfer reservation');
    probeLootingTransferExecute($f,probeLootingTransferDue($f,$db,$newTransfer['id']));
    $assert($f['transfers']->get($a['probe'],$newTransfer['id'])['status']==='succeeded','V5 reused stock is delivered only to its new claimant');

    $a=probeLootingTransferActors($f,$db,'laden-destruction');$t=$start($a);$row=$f['rows']->findByPublicId($t['id']);
    $db->prepare('UPDATE sector_storage_transfers SET started_at=? WHERE id=?')->execute([gmdate('c',time()-10),$row['id']]);
    $f['transfers']->interruptManny($a['manny']->id,gmdate('c'));
    $r=$f['transfers']->get($a['probe'],$t['id']);
    $assert($r['result']['lost']['resources']['metals']===0.05 && $f['containers']->resourceAmounts($a['core']->id)['metals']===0.15,'V5 eligible laden destruction debits only theoretical lost cargo');
    $assert($f['mannies']->findById($a['manny']->id)->currentTask===null,'V5 destroyed actor has no automatic return');

    // Cleanup participates in a batch transaction and cannot commit through its rollback.
    $a=probeLootingTransferActors($f,$db,'batch-rollback');$t=$start($a);
    $db->prepare('UPDATE players SET last_game_action_at=? WHERE id=?')->execute([gmdate('c'),$a['target']->playerId]);
    $db->beginTransaction();
    $f['external']->transfers->cleanPlayer($a['target']->playerId);
    $assert($db->inTransaction(),'V5 cleanup does not commit its owning batch');
    $db->rollBack();
    $assert($f['rows']->findByPublicId($t['id'])['invalidated_at']===null && $f['containers']->resourceAmounts($a['core']->id,true)['metals']===0.15,'V5 batch rollback restores invalidation and reservations together');
    $f['external']->transfers->cleanPlayer($a['target']->playerId);

    // Source deletion keeps the transfer history and cleans only surviving reservations.
    $a=probeLootingTransferActors($f,$db,'account-deleted');$t=$start($a);
    (new \VonNeumannGame\Auth\AccountDeletionService($db,$f['probes'],$f['mannies'],$f['sectors'],$f['mining']))->deletePlayer($f['players']->findById($a['target']->playerId));
    probeLootingTransferExecute($f,probeLootingTransferDue($f,$db,$t['id']));
    $assert($f['transfers']->get($a['probe'],$t['id'])['status']==='failed' && $f['mannies']->findById($a['manny']->id)->currentTask==='returning','V5 deleted victim account produces failure and automatic return');
    $assert($f['probes']->findById($a['target']->id)===null,'V5 settlement never recreates deleted victim');

    $a=probeLootingTransferActors($f,$db,'internal-move');
    $vm=$a['victimManny'];$vm->currentTask=\VonNeumannGame\Domain\Manny::TASK_MOVING_STORAGE;$vm->taskStartedAt=gmdate('c');$vm->taskEndsAt=gmdate('c',time()+300);
    $vm->taskPayload=['kind'=>'resource','fromContainerId'=>'probe-core','toContainerId'=>'unused','resourceType'=>'metals','amount'=>0.19];$f['mannies']->save($vm);
    $expect('insufficient_resources',static fn()=>$start($a));

    // An error after debit/credit and proof insertion rolls the whole worker unit back.
    $a=probeLootingTransferActors($f,$db,'alert-atomicity');$t=$start($a);$eventId=probeLootingTransferDue($f,$db,$t['id']);
    $trigger='v5_alert_fault_'.bin2hex(random_bytes(4));
    $sql=$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'
        ? "CREATE TRIGGER $trigger AFTER INSERT ON probe_damage_warnings FOR EACH ROW BEGIN IF NEW.probe_id=".$a['target']->id." THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='V5 injected alert failure'; END IF; END"
        : "CREATE TRIGGER $trigger AFTER INSERT ON probe_damage_warnings WHEN NEW.probe_id=".$a['target']->id." BEGIN SELECT RAISE(ABORT,'V5 injected alert failure'); END";
    $db->exec($sql);
    try {probeLootingTransferExecute($f,$eventId);$assert(false,'V5 injected alert fault must propagate');}
    catch (PDOException $e) {$assert(str_contains($e->getMessage(),'V5 injected'),'V5 alert fault propagates');}
    finally {$db->exec('DROP TRIGGER '.$trigger);}
    $assert($f['rows']->findByPublicId($t['id'])['status']==='queued' && $f['containers']->resourceAmounts($a['core']->id)['metals']===0.2,'V5 alert fault rolls back settlement and source debit');
    $assert($f['events']->findById($eventId)->status==='pending' && $f['mannies']->findById($a['manny']->id)->currentTask===\VonNeumannGame\Service\MannyStorageTransferService::TASK,'V5 alert fault rolls back actor and event claim');
    $q=$db->prepare('SELECT COUNT(*) FROM probe_looting_alert_deliveries WHERE event_key=?');$q->execute(['transfer:'.$t['id'].':succeeded']);
    $assert((int)$q->fetchColumn()===0,'V5 alert fault rolls back delivery proof');
    probeLootingTransferExecute($f,$eventId);
    $assert($f['transfers']->get($a['probe'],$t['id'])['status']==='succeeded','V5 retry after rolled back fault settles once');

    $a=probeLootingTransferActors($f,$db,'bounded-cleanup');$a['payload']['resources']['metals']=0.0001;
    $ids=[];
    for($i=0;$i<101;$i++) {
        if($i>0){$a['manny']=$f['mannies']->createForProbe($a['probe']->id,'Bounded Manny '.$i);}
        $ids[]=$start($a)['id'];
    }
    $db->prepare('UPDATE players SET last_game_action_at=? WHERE id=?')->execute([gmdate('c'),$a['target']->playerId]);
    $count=$f['external']->transfers->cleanPlayer($a['target']->playerId);
    $assert($count===100 && $f['rows']->findByPublicId($ids[100])['reservations_released_at']===null,'V5 one cleanup passage releases at most 100 transfers');
    probeLootingTransferExecute($f,probeLootingTransferDue($f,$db,$ids[100]));
    $assert($f['rows']->findByPublicId($ids[100])['status']==='failed','V5 transfer beyond cleanup limit enforces wakeup itself');
    $assert($f['containers']->resourceAmounts($a['core']->id,true)['metals']===0.2,'V5 all bounded cleanup reservations release exactly once');

};
