<?php
declare(strict_types=1);

use VonNeumannGame\AppFactory;
use VonNeumannGame\Database\StorageTransaction;
use VonNeumannGame\Domain\ProbeItem;
use VonNeumannGame\Repository\{ApiKeyRepository, NeumannProbeRepository, OthersRepository, PlayerRepository, ProbeItemRepository, ReliquaryRepository};
use VonNeumannGame\Sector\{SectorCoordinates, SectorContent, SectorFileRepository, SectorGrid};

(function () use ($test,$tmp) {
    $root = "$tmp/transport";
    mkdir("$root/config",0700,true);
    $risk = ['enabled'=>true,'intervalSeconds'=>21600,'probabilityPercent'=>100,'cooldownSeconds'=>86400];
    foreach (['app'=>['worldSeed'=>'transport','universePath'=>'universe'],'universe'=>[],
        'gameplay'=>['intelligentLife'=>['scenarios'=>['ancestral_reliquary'=>['transport'=>$risk]]]],
        'redis'=>['rateLimit'=>['enabled'=>false]],'database'=>['driver'=>'sqlite','path'=>'game.sqlite']] as $name=>$data) {
        file_put_contents("$root/config/$name.json",json_encode($data));
    }
    $factory = new AppFactory($root);
    $db = $factory->pdo(initializeSchema:true);
    $db->exec('PRAGMA foreign_keys=ON');
    $players = new PlayerRepository($db);
    $owner = $players->createPlayer('system',null,null,new SectorCoordinates(20,22,10));
    $players->setOthersControl($owner->id,true);
    $db->exec("INSERT INTO system_accounts VALUES('others_missions',{$owner->id})");
    $sender = $players->createPlayer('sender',null);
    $carrier = $players->createPlayer('carrier',null);
    $source = new SectorCoordinates(100,100,0);
    $files = new SectorFileRepository("$root/universe");
    foreach ([$source,...(new SectorGrid())->getNeighbors($source)] as $sector) { $files->save(new SectorContent($sector)); }
    $probe = (new NeumannProbeRepository($db))->createForPlayer($carrier->id,'carrier',$source);
    $deliveries = new ReliquaryRepository($db);
    $deliveries->register($source,'reliquary-world-test',new SectorCoordinates(120,100,0),'reliquary-world-target');
    $uid = 'itm_'.bin2hex(random_bytes(12));
    (new StorageTransaction($db))->run(fn()=>$deliveries->launch(1,$sender->id,$uid));
    (new ProbeItemRepository($db))->create($probe->id,ProbeItem::TYPE_RELIQUARY,'object',0.05,uid:$uid);
    $value = fn($sql)=>$db->query($sql)->fetchColumn();
    $test->assertEquals(1,(int)$value("SELECT count(*) FROM probe_messages WHERE recipient_probe_id=$probe->id"),'planet informs new local carrier');
    $scheduler = $factory->schedulerService($db);
    $scheduler->processDueEvents();
    $test->assertEquals(0,(int)$value('SELECT count(*) FROM others_interventions'),'no risk on boarding');
    $advance = function (int $hours) use ($db,$scheduler) {
        $db->exec('UPDATE reliquary_transport_stays SET started_at='.(time()-3600*$hours));
        $db->exec("UPDATE scheduled_events SET run_at='2001-01-01' WHERE type='reliquary.transport_risk' AND status='pending'");
        $scheduler->processDueEvents();
    };
    $stay = fn()=> $db->query('SELECT * FROM reliquary_transport_stays WHERE current_delivery=1')->fetch(PDO::FETCH_ASSOC);
    $prior = $stay();
    $db->exec('UPDATE reliquary_transport_stays SET started_at='.(time()-20400));
    $items = new ProbeItemRepository($db);
    $items->delete($items->findByUidForProbe($probe->id,$uid),'drifting');
    $paused = $stay();
    $test->assert($paused['started_at'] === null && $paused['elapsed'] >= 20400, 'outside cargo pauses after 5h40');
    $items->create($probe->id,ProbeItem::TYPE_RELIQUARY,'object',0.05,uid:$uid);
    $resumed = $stay();
    $test->assert($resumed['id']===$prior['id'] && $resumed['revision']>$prior['revision']
        && $resumed['elapsed']===$paused['elapsed'], 'same sector custody resumes elapsed time');
    $test->assertEquals(1,(int)$value("SELECT count(*) FROM probe_messages WHERE recipient_probe_id=$probe->id"),'planet warns only once');
    $scheduler->processDueEvents();
    $test->assertEquals(0,(int)$value('SELECT count(*) FROM others_interventions'),'stale custody event ignored');
    $db->exec('UPDATE reliquary_transport_stays SET started_at='.(time()-1201));
    $db->exec("UPDATE scheduled_events SET run_at='2001-01-01' WHERE type='reliquary.transport_risk' AND status='pending'");
    $scheduler->processDueEvents();
    $test->assertEquals(1,(int)$value('SELECT count(*) FROM others_interventions'),'six hour risk reserves intervention');
    $payload = [];
    $result = 503;
    $request = function ($method,$path,$data=null,$key=null) use (&$payload,&$result) {
        if ($path==='/health/ready') { return [200,['ready'=>true,'game'=>'available','apiVersion'=>160]]; }
        if ($path==='/v1/directives') { $payload = $data; return [202,[]]; }
        if (str_ends_with($path,'/stop')) { return [200,['directiveId'=>'dir','status'=>'stopped']]; }
        return [$result,['directiveId'=>'dir','status'=>'queued']+$payload];
    };
    file_put_contents("$root/key",random_bytes(32));
    chmod("$root/key",0600);
    $worker = $factory->interventionWorker($db,$request,['baseUrl'=>'https://test.invalid','keyFile'=>"$root/key"]);
    $now = time();
    $worker->tick($now);
    $worker->tick($now);
    $test->assertEquals(['x'=>80,'y'=>78,'z'=>-10],$payload['targetSector']['relative'] ?? null,'directive relative to Others owner');
    $test->assert(!$worker->tick($now+9),'no early admission check');
    $worker->tick($now+10);
    $test->assertEquals(0,(int)$value('SELECT count(*) FROM others_fleets'),'uncertain first GET destroys fleet');
    $test->assertEquals(1,(int)$value('SELECT count(*) FROM api_keys WHERE revoked_at IS NOT NULL'),'pilot token revoked');
    $result = 200;
    $db->exec('UPDATE reliquary_transport_stays SET elapsed=0');
    $advance(12);
    $test->assertEquals('retry',$value('SELECT outcome FROM reliquary_transport_checks WHERE milestone=2'),'retry without new roll');
    for ($i=0;$i<5;$i++) { $worker->tick($now+20); }
    $worker->tick($now+30);
    $test->assertEquals(1,(int)$value('SELECT engaged FROM reliquary_transport_stays'),'queued counts as admitted');
    $n = (int)$value('SELECT escorts FROM others_interventions WHERE failed_at IS NULL');
    $test->assert($n>=3 && $n<=6,'carrier and two to five escorts');
    $test->assertEquals(7*$n,(int)$value('SELECT count(*) FROM others_inventory_items'),'mission ammunition');
    $test->assertEquals(2*$n,(int)$value('SELECT count(*) FROM others_auxiliaries'),'mission auxiliaries');
    $test->assertEquals(0,(int)$value('SELECT count(*) FROM others_ships WHERE deuterium_stock<>deuterium_capacity'),'mission fuel');
    $api = $factory->apiKernel($db);
    $headers = ['Authorization'=>'Bearer '.$payload['apiKey']];
    $path = '/api/others/fleets/'.$payload['fleetId'];
    $test->assertEquals(403,$api->handle('POST','/api/me/api-key',$headers)->status,'system token cannot create tokens');
    $test->assertEquals(true,$api->handle('GET',$path,$headers)->body['fleet']['temporary'] ?? false,'temporary fleet visible');
    $result = 503;
    $worker->tick($now+61);
    $test->assertEquals(200,$api->handle('GET',$path,$headers)->status,'followup timeout does not purge a confirmed fleet');
    $other = ['Authorization'=>'Bearer vng_second'];
    (new ApiKeyRepository($db))->createKey($owner->id,'vng_second','test');
    $permanent = (new OthersRepository($db))->createFleet($owner->id,200,200,0);
    $test->assertEquals(403,$api->handle('DELETE','/api/others/fleets/'.$permanent['public_id'],$headers+['Idempotency-Key'=>'forbidden'])->status,'permanent fleet protected');
    $test->assertEquals(400,$api->handle('DELETE',$path,$headers)->status,'withdrawal requires key');
    $withdraw = $api->handle('DELETE',$path,$other+['Idempotency-Key'=>'withdraw']);
    $test->assertEquals(202,$withdraw->status,'withdrawal accepted with another owner token');
    $test->assertEquals($withdraw->body,$api->handle('DELETE',$path,$headers+['Idempotency-Key'=>'again'])->body,'withdrawal stable across keys');
    $test->assertEquals($n+1,(int)$value("SELECT count(*) FROM others_ships WHERE status='preparing'"),'all survivors depart');
    $ship = $value("SELECT public_id FROM others_ships WHERE status='preparing' LIMIT 1");
    $test->assertEquals(409,$api->handle('DELETE',"/api/others/ships/$ship/move",$headers)->status,'withdrawal cannot be cancelled');
    for ($i=0;$i<2;$i++) {
        $db->exec("UPDATE scheduled_events SET run_at='2001-01-01' WHERE entity_type='others_action' AND status='pending'");
        $scheduler->processDueEvents();
    }
    $test->assertEquals('others_fleet_gone',$api->handle('GET',$path,$other)->body['error']['code'] ?? null,'owner receives explicit disappearance');
    $test->assertEquals(202,$api->handle('DELETE',$path,$other+['Idempotency-Key'=>'withdraw'])->status,'withdrawal receipt survives purge');
    $test->assertEquals(1,(int)$value('SELECT count(*) FROM others_fleets'),'only permanent fleet remains');
    $test->assertEquals(1,(int)$value('SELECT count(*) FROM others_ships'),'no orphan ship after purge');
    $test->assertEquals(0,(int)$value("SELECT count(*) FROM scheduled_events WHERE entity_type='others_action'"),'purge removes departure events');
    (new ApiKeyRepository($db))->createKey($carrier->id,'vng_foreign','test');
    $players->setOthersControl($carrier->id,true);
    $test->assertEquals('others_fleet_not_found',$api->handle('GET',$path,['Authorization'=>'Bearer vng_foreign'])->body['error']['code'] ?? null,'foreign account cannot see past fleet');
    $test->assertEquals(0,(int)$value('SELECT count(*) FROM others_inventory_items'),'mission inventory purged');
    $test->assertEquals(0,(int)$value("SELECT count(*) FROM scheduled_events WHERE status='failed'"),'no failed scheduler events');
})();
