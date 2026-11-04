<?php

declare(strict_types=1);

$runProbeLootingStorageTests = static function (PDO $db, callable $assert): void {
    $players = new \VonNeumannGame\Repository\PlayerRepository($db);
    $probes = new \VonNeumannGame\Repository\NeumannProbeRepository($db);
    $containers = new \VonNeumannGame\Repository\StorageContainerRepository($db);
    $items = new \VonNeumannGame\Repository\ProbeItemRepository($db);
    $rights = new \VonNeumannGame\Repository\PlayerProbeInspectionRepository($db);
    $actor = $players->createPlayer('v4-observer', null);
    $victim = $players->createPlayer('v4-victim', null);
    $sector = new \VonNeumannGame\Sector\SectorCoordinates(780,780,0);
    $observer = $probes->createForPlayer($actor->id, 'Observer', $sector);
    $second = $probes->createForPlayer($actor->id, 'Second observer', $sector);
    $target = $probes->createForPlayer($victim->id, 'Target', $sector);
    $other = $probes->createForPlayer($victim->id, 'Other target', $sector);
    $core = $containers->ensureCoreContainer($target);
    $otherCore = $containers->ensureCoreContainer($other);
    $old = gmdate('c', time()-61*86400);
    $db->prepare('UPDATE players SET last_game_action_at=? WHERE id=?')->execute([$old,$victim->id]);
    $access = new \VonNeumannGame\Service\ProbeLootingAccessService($probes,$players,$rights,$containers);
    $service = (new \VonNeumannGame\AppFactory(dirname(__DIR__,2)))->probeLootingStorageService($db);
    $id = \VonNeumannGame\Service\ProbeLootingAccessService::sourceId($target->id,'probe-core');
    $otherId = \VonNeumannGame\Service\ProbeLootingAccessService::sourceId($other->id,'probe-core');
    $expect = static function (string $code, callable $operation) use ($assert): void {
        try { $operation(); $assert(false, 'expected storage refusal '.$code); }
        catch (\VonNeumannGame\Service\MannyActionException $error) { $assert($error->errorCode===$code, 'storage refuses with '.$code); }
    };
    $assert($service->projection($observer)===[], 'no storage is projected before inspection');
    $expect('not_found', static fn()=>$service->inventory($observer,$id));
    $access->completeInspection($observer,$target->id);
    if ($db instanceof StorageTestPdo) {
        $db->metrics->reset(); $single=$service->projection($observer);
        $assert(count($single)===1 && $db->metrics->queries===3, 'projection budget is three queries for one source container');
    }
    $access->completeInspection($observer,$other->id);
    $projection=$service->projection($observer);
    $assert(count($projection)===2 && $projection[0]['id']!==$projection[1]['id'], 'homonymous container UIDs project distinct source IDs');
    $assert($projection[0]['type']==='probe_storage' && $projection[0]['inventoryAccessible'] && !$projection[0]['targetable'], 'projected storage has access but is not a combat target');
    $assert(count($service->projection($second))===2, 'inspection knowledge is shared across local observing probes');
    $second->currentSector=new \VonNeumannGame\Sector\SectorCoordinates(782,780,0);$probes->save($second);
    $assert($service->projection($second)===[], 'shared knowledge does not project remote stock');
    $expect('not_found',static fn()=>$service->inventory($second,$id));
    $containers->setResourceAmount($core->id,'metals',2);
    $db->prepare('UPDATE storage_container_resources SET reserved_amount=0.5 WHERE container_id=?')->execute([$core->id]);
    $one=$items->create($target->id,'steel_bar','Bar',0.01,['recipe'=>'steel_bar','craftedAt'=>gmdate('c'),'private'=>'SECRET','coordinates'=>['x'=>780,'y'=>780,'z'=>0],'craftingRunId'=>'PRIVATE-RUN'],$core->id);
    $two=$items->create($target->id,'steel_plate','Plate',0.01,[],$core->id);
    $shell=$items->create($target->id,'additional_container','Shell',0.01,[],$core->id);
    $destination=$containers->ensureContainerForItem($target->id,$shell->uid);
    $page=$service->inventory($observer,$id,1);
    $assert($page['resources'][0]['availableAmount']===1.5 && $page['resources'][0]['reservedAmount']===0.5, 'inventory preserves total reserved and available resource amounts');
    $assert($page['items'][0]['id']===$one->uid && $page['items'][0]['available'], 'cargo keeps public identity and availability');
    $assert(isset($page['items'][0]['metadata']['craftedAt']) && $page['items'][0]['metadata']['recipe']==='steel_bar','canonical public crafting metadata is preserved');
    $assert(!str_contains(json_encode($page),'SECRET') && !str_contains(json_encode($page),'PRIVATE-RUN') && !str_contains(json_encode($page),'coordinates'), 'inventory strips audit metadata and private run IDs');
    $db->prepare('UPDATE probe_items SET reserved_transfer_id=999 WHERE id=?')->execute([$two->id]);
    $next=$service->inventory($observer,$id,1,$page['nextCursor']);
    $assert($next['items'][0]['id']===$two->uid && $next['nextCursor']===null, 'next page excludes the backing container and ends cleanly');
    $assert($next['items'][0]['available']===false, 'reserved cargo is individually marked unavailable');
    $db->prepare('UPDATE probe_items SET reserved_transfer_id=NULL WHERE id=?')->execute([$two->id]);
    $expect('bad_request',static fn()=>$service->inventory($observer,$otherId,1,$page['nextCursor']));
    $items->create($target->id,'battery_pack','Battery',0.01,[],$core->id);
    $expect('inventory_changed',static fn()=>$service->inventory($observer,$id,1,$page['nextCursor']));
    $page=$service->inventory($observer,$id,1);
    $items->saveStorageContainer($two,$destination->id);
    $expect('inventory_changed',static fn()=>$service->inventory($observer,$id,1,$page['nextCursor']));
    $page=$service->inventory($observer,$id,1);
    $items->delete($one);
    $expect('inventory_changed',static fn()=>$service->inventory($observer,$id,1,$page['nextCursor']));
    $items->create($target->id,'steel_bar','Extra',0.01,[],$core->id);
    $page=$service->inventory($observer,$id,1);
    $containers->incrementResourceAmount($core->id,'metals',1);
    $expect('inventory_changed',static fn()=>$service->inventory($observer,$id,1,$page['nextCursor']));
    $assert($service->inventory($observer,$id)['resources'][0]['amount']===3.0, 'stock changes are visible without reinspection');
    $missile=$items->create($target->id,'missile','Missile',0.05,[],$core->id);
    $beforeMissile=$service->inventory($observer,$id,1);
    (new \VonNeumannGame\Repository\Others\CombatRepository($db))->deleteProbeMissile(['id'=>$missile->id]);
    $expect('inventory_changed',static fn()=>$service->inventory($observer,$id,1,$beforeMissile['nextCursor']));
    $stable=$service->inventory($observer,$id,1);
    $db->beginTransaction();
    $items->create($target->id,'steel_bar','Rolled back',0.01,[],$core->id);
    $db->rollBack();
    $assert($service->inventory($observer,$id,1,$stable['nextCursor'])['items']!==[], 'rollback restores both inventory and its cursor version');
    $page=$service->inventory($observer,$id,1);
    $db->prepare('UPDATE players SET last_game_action_at=? WHERE id=?')->execute([gmdate('c'),$victim->id]);
    $assert($service->projection($observer)===[], 'wake-up immediately removes projected stock');
    $expect('target_reactivated',static fn()=>$service->inventory($observer,$id,1,$page['nextCursor']));
    $assert((int)$db->query('SELECT COUNT(*) FROM probe_damage_warnings')->fetchColumn()===0, 'GET and revocation emit no wake-up alert');
    $db->prepare('UPDATE players SET last_game_action_at=? WHERE id=?')->execute([$old,$victim->id]);
    // Query budget is for the projection itself, separate from other sector telemetry.
    if ($db instanceof StorageTestPdo) {
        foreach ([10,100] as $count) {
            while (count($service->projection($observer))<$count) {
                $probe=$probes->createForPlayer($victim->id,'Budget target '.$count.'-'.bin2hex(random_bytes(3)),$sector);
                $containers->ensureCoreContainer($probe);$rights->replace($actor->id,$probe->id,gmdate('c'),$old);
            }
            $db->metrics->reset();$rows=$service->projection($observer);
            $assert(count($rows)===$count && $db->metrics->queries===3, 'projection budget is three queries for '.$count.' source containers');
        }
        $db->metrics->reset();$service->inventory($observer,$id,1);
        $assert($db->metrics->queries<=24, 'bounded inventory read uses '.$db->metrics->queries.' queries');
    }
};
