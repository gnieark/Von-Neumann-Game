<?php

declare(strict_types=1);

require_once __DIR__.'/../vendor/autoload.php';

use VonNeumannGame\Database\DatabaseConfig;
use VonNeumannGame\Database\DatabaseConnectionFactory;
use VonNeumannGame\Database\SchemaInitializer;
use VonNeumannGame\Repository\OthersRepository;
use VonNeumannGame\Repository\ScheduledEventRepository;
use VonNeumannGame\Repository\GerminationDepotRepository;
use VonNeumannGame\Sector\SectorCoordinates;
use VonNeumannGame\Sector\SectorFileRepository;
use VonNeumannGame\Sector\SectorService;
use VonNeumannGame\Sector\SectorContent;
use VonNeumannGame\Sector\SectorContentGenerator;
use VonNeumannGame\Service\GerminationDepotService;
use VonNeumannGame\Service\SectorStorageTransferService;
use VonNeumannGame\Service\SectorEffectService;
use VonNeumannGame\Service\AnomalyBroadcastService;

require_once __DIR__.'/Support/StorageTestPdo.php';

if (!function_exists('pcntl_fork')) { throw new RuntimeException('pcntl is required for actual multiprocess races.'); }
$mysqlConfig=null;
foreach(array_slice($argv,1) as $arg){
    if(str_starts_with($arg,'--mysql-config=')){$mysqlConfig=substr($arg,15);}
    else{throw new InvalidArgumentException('Usage: php tests/StorageConcurrencyTests.php [--mysql-config=PATH]');}
}
$directory=sys_get_temp_dir().'/vng-storage-race-'.bin2hex(random_bytes(6));mkdir($directory,0700);
$tables=[];
if($mysqlConfig!==null){
    $config=DatabaseConfig::fromFile($mysqlConfig);
    if($config->driver!=='mysql'){throw new RuntimeException('The configured database must use MySQL/MariaDB.');}
    $statements=(new ReflectionMethod(SchemaInitializer::class,'statements'))->invoke(new SchemaInitializer('mysql'));
    $prefix='storage_test_'.bin2hex(random_bytes(5)).'_';
    foreach($statements as $sql){if(preg_match('/CREATE TABLE IF NOT EXISTS (\\w+)/',$sql,$match)){$tables[$match[1]]=$prefix.count($tables);}}
}else{$config=new DatabaseConfig('sqlite',path:$directory.'/race.sqlite');}
$factory=new DatabaseConnectionFactory($config,dirname(__DIR__));
$connect=static function()use($factory,$tables):PDO{
    $db=$factory->create();
    if($db->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'){$db->exec('PRAGMA busy_timeout=5000');return $db;}
    return new StorageTestPdo($db,$tables);
};
$services=static function(PDO $db)use($directory):array{
    $others=new OthersRepository($db);$events=new ScheduledEventRepository($db);$depots=new GerminationDepotRepository($db);
    $detached=new \VonNeumannGame\Repository\DetachedStorageContainerRepository($db);$sectors=new SectorService(new SectorFileRepository($directory),new SectorContentGenerator(),'concurrency-fixture',pdo:$db,detachedContainers:$detached,germinationDepots:$depots);
    $transaction=new \VonNeumannGame\Database\StorageTransaction($db);$locks=new \VonNeumannGame\Repository\Storage\StorageLockRepository($db);$transfers=new \VonNeumannGame\Repository\Storage\SectorStorageTransferRepository($db);$inventories=new \VonNeumannGame\Repository\Storage\InventoryTransferRepositoryFactory($db);
    $effects=new SectorEffectService(new \VonNeumannGame\Repository\Storage\SectorEffectRepository($db),$events,$sectors);$waves=new AnomalyBroadcastService(new \VonNeumannGame\Repository\Storage\AnomalyBroadcastRepository($db),$transaction,$locks,$events,new \VonNeumannGame\Repository\OthersAuditRepository($db));
    $construction=new GerminationDepotService($others,$events,$sectors,$effects,$waves,$transaction,$locks,new \VonNeumannGame\Repository\Storage\StorageActorRepository($db),$depots,$detached);
    return [$others,$construction,new SectorStorageTransferService($transaction,$locks,$transfers,$inventories,$depots,$construction)];
};
$assert=static function(bool $condition,string $message):void{if(!$condition){throw new RuntimeException($message);}echo 'PASS '.$message.PHP_EOL;};
// Each child owns a distinct connection and waits on a pipe barrier after connecting.
$race=static function(array $operations)use($connect):array{
    $children=[];
    foreach($operations as $operation){
        $pair=stream_socket_pair(STREAM_PF_UNIX,STREAM_SOCK_STREAM,0);
        if($pair===false){throw new RuntimeException('Unable to create race barrier.');}
        $pid=pcntl_fork();
        if($pid===-1){throw new RuntimeException('Unable to fork worker.');}
        if($pid===0){
            fclose($pair[0]);stream_set_timeout($pair[1],20);
            try{
                $db=$connect();fwrite($pair[1],"ready\n");fgets($pair[1]);
                try{$result=['ok'=>true,'result'=>$operation($db)];}
                catch(Throwable $error){$result=['ok'=>false,'class'=>get_class($error),'message'=>$error->getMessage(),'cause'=>$error->getPrevious()?->getMessage(),'code'=>$error->errorCode??null];}
                fwrite($pair[1],json_encode($result,JSON_THROW_ON_ERROR)."\n");fclose($pair[1]);exit(0);
            }catch(Throwable $error){fwrite($pair[1],json_encode(['ok'=>false,'message'=>$error->getMessage()])."\n");exit(1);}
        }
        fclose($pair[1]);stream_set_timeout($pair[0],20);$children[]=[$pid,$pair[0]];
    }
    foreach($children as [$pid,$pipe]){if(trim((string)fgets($pipe))!=='ready'){throw new RuntimeException('Worker did not reach the race barrier.');}}
    foreach($children as [$pid,$pipe]){fwrite($pipe,"go\n");}
    $results=[];
    foreach($children as [$pid,$pipe]){$results[]=json_decode((string)fgets($pipe),true,512,JSON_THROW_ON_ERROR);fclose($pipe);pcntl_waitpid($pid,$status);}
    return $results;
};
try{
    $db=$connect();(new SchemaInitializer($config->driver))->initialize($db);
    if ($mysqlConfig !== null) {
        // Exercise the maintenance upgrade against the actual MariaDB DDL, on
        // this suite's isolated tables, while no worker is running.
        $db->exec('ALTER TABLE sector_effects MODIFY COLUMN effect_type VARCHAR(255) NOT NULL');
        $db->exec("ALTER TABLE sector_effects ADD CONSTRAINT old_effect_type CHECK(effect_type IN ('add_object','consume_object','patch_objects'))");
        $migration = new \VonNeumannGame\Database\Migration\SectorCreationSchemaMigration($db);
        $assert($migration->run(false)['changeRequired'], 'MariaDB schema dry run detects the old sector effect constraint');
        $migration->run(true);
        $assert(!$migration->run(true)['changeRequired'], 'MariaDB sector creation schema upgrade is resumable');
        $db->exec('ALTER TABLE sector_storage_transfers MODIFY COLUMN actor_kind VARCHAR(255) NOT NULL');
        $db->exec("ALTER TABLE sector_storage_transfers ADD CONSTRAINT old_transfer_actor CHECK(actor_kind IN ('others_auxiliary','manny'))");
        $migration = new \VonNeumannGame\Database\Migration\CollectiveDepotSchemaMigration($db);
        $assert($migration->run(false)['changeRequired'], 'MariaDB collective deposit migration detects the old actor constraint');
        $migration->run(true);
        $assert(!$migration->run(true)['changeRequired'], 'MariaDB collective deposit migration is replayable');
    }
    $now=gmdate('c');$db->prepare('INSERT INTO players(username,created_at,updated_at) VALUES(?,?,?)')->execute(['race-player',$now,$now]);
    $others=new OthersRepository($db);$fleet=$others->createFleet(1,3,4,5);$ship=$others->findShipsByFleetId((int)$fleet['id'])[0];
    $standard=$others->createStandardShip($ship);$actors=[$others->createAuxiliary((int)$ship['id']),$others->createAuxiliary((int)$standard['id'])];
    $ships=[$others->findShipForPlayer($ship['public_id'],1),$others->findShipForPlayer($standard['public_id'],1)];
    $depots=new GerminationDepotRepository($db);$depot=$depots->create(999,new SectorCoordinates(3,4,5),$now);
    $db->prepare('INSERT INTO germination_depot_items(depot_id,public_id,type,name,container_space,metadata_json,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?)')->execute([$depot['id'],'race-last-item','steel_bar','Barre',0.01,'{}',$now,$now]);
    (new SectorFileRepository($directory))->save(new SectorContent(new SectorCoordinates(3,4,5)));
    // Release parent sockets before forking, avoiding inherited MySQL connection shutdowns.
    $db=null;$others=null;$depots=null;
    $operations=[];
    foreach([0,1] as $index){$operations[]=static function(PDO $db)use($services,$ships,$actors,$index,$depot):array{
        [,,$transfers]=$services($db);
        $action=$transfers->startOthers($ships[$index],$actors[$index],'from_storage',['depotId'=>$depot['public_id'],'resources'=>[],'itemIds'=>['race-last-item']]);
        return ['actionId'=>(int)$action['id'],'endsAt'=>$action['ends_at']];
    };}
    $results=$race($operations);$success=array_values(array_filter($results,static fn(array $r):bool=>$r['ok']));
    $assert(count($success)===1,'two connections reserve the last item exactly once: '.json_encode($results));
    $winner=$success[0]['result'];
    $complete=static function(PDO $db)use($services,$winner):bool{[,,$transfers]=$services($db);$transfers->completeOthers($winner['actionId'],$winner['endsAt']);return true;};
    $results=$race([$complete,$complete]);
    $assert($results[0]['ok']&&$results[1]['ok'],'concurrent terminal workers both finish without duplicate settlement');
    $db=$connect();
    $assert((int)$db->query("SELECT COUNT(*) FROM others_inventory_items WHERE public_id='race-last-item'")->fetchColumn()===1,'one physical destination identity remains');
    $assert((int)$db->query('SELECT COUNT(*) FROM sector_storage_item_claims')->fetchColumn()===0,'no item claims remain after concurrent completion');
    $assert((float)$db->query('SELECT SUM(inventory_reserved) FROM others_ships')->fetchColumn()===0.0,'no capacity remains reserved after concurrent completion');
    [$collectiveOthers] = $services($db);
    $collectiveShip = $collectiveOthers->createStandardShip($ships[0]);
    $collectiveShip = $collectiveOthers->findShipByPublicId($collectiveShip['public_id']);
    $collectiveOthers->createAuxiliary((int) $collectiveShip['id']);
    $collectiveOthers->createAuxiliary((int) $collectiveShip['id']);
    $db->prepare("UPDATE others_inventory_resources SET amount=10 WHERE ship_id=? AND resource_type='metals'")->execute([$collectiveShip['id']]);
    $collectiveOthers = null; $db = null;
    $startCollective = static function (PDO $db) use ($services, $collectiveShip, $depot): array {
        [, , $transfers] = $services($db);
        $action = $transfers->startCollectiveDeposit($collectiveShip, ['depotId' => $depot['public_id'], 'resources' => ['metals' => 10], 'itemIds' => [], 'auxiliaryCount' => 2]);
        return ['id' => (int) $action['id'], 'endsAt' => $action['ends_at']];
    };
    $results = $race([$startCollective, $startCollective]);
    $successful = array_values(array_filter($results, static fn(array $r): bool => $r['ok']));
    $assert(count($successful) === 1, 'two collective commands cannot reserve the same participants: ' . json_encode($results));
    $collectiveWinner = $successful[0]['result'];
    $db = $connect();
    $assert((int) $db->query('SELECT COUNT(*) FROM others_auxiliaries WHERE current_action_id=' . $collectiveWinner['id'])->fetchColumn() === 2, 'concurrent collective acceptance reserves exactly two participants');
    $db = null;
    $finishCollective = static function (PDO $db) use ($services, $collectiveWinner): bool {
        [, , $transfers] = $services($db);
        $transfers->completeOthers($collectiveWinner['id'], $collectiveWinner['endsAt']);
        return true;
    };
    $results = $race([$finishCollective, $finishCollective]);
    $assert($results[0]['ok'] && $results[1]['ok'], 'concurrent collective settlements are idempotent');
    $db = $connect();
    $assert((float) $db->query("SELECT amount FROM others_inventory_resources WHERE ship_id=" . (int) $collectiveShip['id'] . " AND resource_type='metals'")->fetchColumn() === 0.0, 'collective cargo is debited once after concurrent completion');
    $assert((int) $db->query('SELECT COUNT(*) FROM others_auxiliaries WHERE current_action_id=' . $collectiveWinner['id'])->fetchColumn() === 0, 'concurrent collective settlement releases all participants');
    $mannyServices=static function(PDO $pdo):array{
        $probes=new \VonNeumannGame\Repository\NeumannProbeRepository($pdo);
        $mannies=new \VonNeumannGame\Repository\MannyRepository($pdo);
        $containers=new \VonNeumannGame\Repository\StorageContainerRepository($pdo);$storage=new \VonNeumannGame\Service\ProbeStorageService($containers,new \VonNeumannGame\Repository\ProbeItemRepository($pdo),$mannies,$probes);
        $transaction=new \VonNeumannGame\Database\StorageTransaction($pdo);$locks=new \VonNeumannGame\Repository\Storage\StorageLockRepository($pdo);
        return [$probes,$mannies,$storage,new \VonNeumannGame\Service\MannyStorageTransferService($transaction,$locks,new \VonNeumannGame\Repository\Storage\SectorStorageTransferRepository($pdo),new \VonNeumannGame\Repository\Storage\StorageReservationRepository($pdo),new \VonNeumannGame\Repository\Storage\InventoryTransferRepositoryFactory($pdo),new GerminationDepotRepository($pdo),new \VonNeumannGame\Repository\DetachedStorageContainerRepository($pdo),$containers,$mannies,$probes,$storage)];
    };
    $fixture=static function(PDO $pdo)use($mannyServices,$services,$depot,$now):array{
        [$probes,$mannies,$storage]=$mannyServices($pdo);
        $probe=$probes->createForPlayer(1,'Race probe',new SectorCoordinates(3,4,5));
        $second=$probes->createForPlayer(1,'Second race probe',new SectorCoordinates(3,4,5));
        $manny=$mannies->createForProbe($probe->id,'Race Manny');$storage->initializeProbeStorage($probe);
        [, $construction]=$services($pdo);$construction->impact($depot['public_id']);$construction->inspect($probe,$depot['public_id'],$now);
        $pdo->prepare('INSERT INTO germination_depot_items(depot_id,public_id,type,name,container_space,metadata_json,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?)')->execute([$depot['id'],'race-cross-item','steel_bar','Cross bar',0.01,'{}',$now,$now]);
        $next=(new GerminationDepotRepository($pdo))->create(1000,new SectorCoordinates(3,4,5),$now);$construction->impact($next['public_id']);
        return [$probe,$second,$manny,$next];
    };
    [$probe,$secondProbe,$manny,$nextDepot]=$fixture($db);$db=null;
    $results=$race([
        static function(PDO $pdo)use($services,$ships,$actors,$depot):array{
            [,,$transfers]=$services($pdo);$action=$transfers->startOthers($ships[0],$actors[0],'from_storage',['depotId'=>$depot['public_id'],'resources'=>[],'itemIds'=>['race-cross-item']]);
            return ['kind'=>'others','id'=>(int)$action['id'],'endsAt'=>$action['ends_at']];
        },
        static function(PDO $pdo)use($mannyServices,$probe,$manny,$depot):array{
            [,,,$transfers]=$mannyServices($pdo);$created=$transfers->start($probe,$manny->uid,['objectId'=>$depot['public_id'],'containerId'=>'probe-core','direction'=>'from_storage','kind'=>'items','itemIds'=>['race-cross-item']]);
            return ['kind'=>'manny','id'=>$created['transfer']['id'],'endsAt'=>$created['transfer']['endsAt']];
        },
    ]);
    $success=array_values(array_filter($results,static fn(array $r):bool=>$r['ok']));
    $assert(count($success)===1,'Manny and Others race for one identity: '.json_encode($results));
    $winner=$success[0]['result'];
    $settle=static function(PDO $pdo)use($winner,$services,$mannyServices):void{
        if($winner['kind']==='others'){[,,$transfers]=$services($pdo);$transfers->completeOthers($winner['id'],$winner['endsAt']);}
        else{[,,,$transfers]=$mannyServices($pdo);$transfers->complete($winner['id'],$winner['endsAt']);}
    };
    $db=$connect();$settle($db);
    $copies=(int)$db->query("SELECT (SELECT COUNT(*) FROM others_inventory_items WHERE public_id='race-cross-item')+(SELECT COUNT(*) FROM probe_items WHERE uid='race-cross-item')+(SELECT COUNT(*) FROM germination_depot_items WHERE public_id='race-cross-item')")->fetchColumn();
    $assert($copies===1,'cross-system settlement preserves exactly one identity');$db=null;
    $db=$connect();$coreId=(int)$db->query("SELECT id FROM storage_containers WHERE probe_id=".$probe->id." AND uid='probe-core'")->fetchColumn();
    $db->prepare("INSERT INTO storage_container_resources(container_id,resource_type,amount,reserved_amount,updated_at) VALUES(?,'metals',0.1,0,?)")->execute([$coreId,$now]);$db=null;
    $consume=static function(PDO $pdo)use($mannyServices,$probe):float{[,,$storage]=$mannyServices($pdo);return $storage->consumeResource($probe,'metals',0.1);};
    $results=$race([$consume,$consume]);$consumed=array_sum(array_map(static fn(array $result):float=>(float)($result['result']??0),$results));
    $assert($results[0]['ok']&&$results[1]['ok']&&abs($consumed-0.1)<0.00001,'two consumers debit one insufficient stock exactly once: '.json_encode($results));
    $db=$connect();$remaining=(float)$db->query("SELECT COALESCE(SUM(amount),0) FROM storage_container_resources WHERE container_id=".$coreId." AND resource_type='metals'")->fetchColumn();
    $assert(abs($remaining)<0.00001,'concurrent consumption leaves no negative or duplicated stock');$db=null;
    $operations=[];
    foreach([$probe,$secondProbe] as $visitor){$operations[]=static function(PDO $pdo)use($services,$visitor,$nextDepot,$now):bool{
        [,$construction]=$services($pdo);$construction->inspect($visitor,$nextDepot['public_id'],$now);return true;
    };}
    $results=$race($operations);$assert($results[0]['ok']&&$results[1]['ok'],'two concurrent inspections both complete');
    $db=$connect();
    $assert((int)$db->query('SELECT COUNT(*) FROM anomaly_broadcasts WHERE depot_id='.(int)$nextDepot['id'])->fetchColumn()===1,'concurrent opening creates exactly one durable broadcast');
    $effectObject=\VonNeumannGame\Sector\DormantConstruct::fromOthersAuxiliary('effect-race-actor');
    $db->beginTransaction();$effectService=new SectorEffectService(new \VonNeumannGame\Repository\Storage\SectorEffectRepository($db),new ScheduledEventRepository($db),new SectorService(new SectorFileRepository($directory),new SectorContentGenerator(),'concurrency-fixture',pdo:$db));
    $effectService->enqueue('effect-race',new SectorCoordinates(3,4,5),'add_object',$effectObject->getId(),$effectObject->toArray(),$now);$db->commit();
    $effectId=(int)$db->query("SELECT id FROM sector_effects WHERE operation_id='effect-race'")->fetchColumn();$db=null;
    $applyEffect=static function(PDO $pdo)use($directory,$effectId):bool{$service=new SectorEffectService(new \VonNeumannGame\Repository\Storage\SectorEffectRepository($pdo),new ScheduledEventRepository($pdo),new SectorService(new SectorFileRepository($directory),new SectorContentGenerator(),'concurrency-fixture',pdo:$pdo));$service->apply($effectId);return true;};
    $results=$race([$applyEffect,$applyEffect]);$assert($results[0]['ok']&&$results[1]['ok'],'two workers can replay one committed sector effect');
    $db=$connect();$sector=(new SectorFileRepository($directory))->load(new SectorCoordinates(3,4,5));
    $effectCopies=count(array_filter($sector->getObjects(),static fn($object):bool=>$object->getId()===$effectObject->getId()));
    $assert($effectCopies===1,'concurrent sector-effect replay publishes one object consequence');
    $explain=$db->query(($config->driver==='mysql'?'EXPLAIN ':'EXPLAIN QUERY PLAN ')."SELECT id FROM germination_depots WHERE sector_x=3 AND sector_y=4 AND sector_z=5 ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
    $assert(str_contains(json_encode($explain,JSON_THROW_ON_ERROR),'idx_germination_depots_sector'),'sector projection uses its index');
    $engineVersion=$config->driver==='mysql'?$db->query('SELECT VERSION()')->fetchColumn():$db->query('SELECT sqlite_version()')->fetchColumn();
    $isolation=$config->driver==='mysql'?$db->query('SELECT @@tx_isolation')->fetchColumn():'SERIALIZABLE write transactions';
    echo 'ENGINE '.$config->driver.' '.$engineVersion.' ISOLATION '.$isolation.PHP_EOL;
    $db=null;
    require __DIR__ . '/Support/OthersConcurrencyTests.php';
    $db=$connect();
    if ($config->driver === 'mysql') {
        $db->exec('DELETE FROM sector_effects');
        $db->exec('ALTER TABLE sector_effects MODIFY COLUMN effect_type VARCHAR(255) NOT NULL');
        $checks=$db->query("SELECT CONSTRAINT_NAME,CHECK_CLAUSE FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='sector_effects'")->fetchAll(PDO::FETCH_ASSOC);
        foreach($checks as $check){if(str_contains($check['CHECK_CLAUSE'],'effect_type')){$db->exec('ALTER TABLE sector_effects DROP CONSTRAINT `'.$check['CONSTRAINT_NAME'].'`');}}
        $db->exec("ALTER TABLE sector_effects ADD CONSTRAINT old_sector_effect_type CHECK(effect_type IN ('add_object','consume_object'))");
        $upgrade=new \VonNeumannGame\Database\Migration\OthersPersistenceMigration($db,new SectorService(new SectorFileRepository($directory),new SectorContentGenerator(),'migration',pdo:$db));
        $assert($upgrade->run(true)['migratedOperations']===0,'Others migration upgrades the real MariaDB CHECK constraint');
        $db->beginTransaction();
        $newEffects=new \VonNeumannGame\Repository\Storage\SectorEffectRepository($db);
        $newEffects->create('mariadb-migration-proof',new SectorCoordinates(3,4,5),'patch_objects','',['changes'=>[]],gmdate('c'));
        $db->rollBack();
        $assert($upgrade->run(true)['migratedOperations']===0,'Others migration replay preserves the MariaDB canonical schema');
    }
    // Rehearse the explicit upgrade on this isolated inventory snapshot, then replay it.
    $initializer=new SchemaInitializer($config->driver);
    $columnSnapshot=static function(PDO $pdo,string $table)use($config):array{
        $rows=$pdo->query($config->driver==='mysql'?'SHOW COLUMNS FROM '.$table:'PRAGMA table_info('.$table.')')->fetchAll(PDO::FETCH_ASSOC);
        $result=[];
        foreach($rows as $row){if(isset($row['cid'])){unset($row['cid']);}$result[$row['Field']??$row['name']]=$row;}
        ksort($result);return $result;
    };
    $expected=[];
    foreach($initializer->sectorStorageColumnDefinitions() as $table=>$columns){
        $expected[$table]=$columnSnapshot($db,$table);
        foreach($columns as $column=>$definition){$db->exec('ALTER TABLE '.$table.' DROP COLUMN '.$column);}
    }
    $migration=new \VonNeumannGame\Service\SectorStorageMigration($db);
    $dry=$migration->run(false);
    $assert(count($dry['alterations'])===10,'migration dry run identifies all ten canonical column upgrades');
    $first=$migration->run(true);
    $second=$migration->run(true);
    $assert($first['before']===$first['after'],'migration preserves every item count and resource quantity');
    $assert($second['alterations']===[]&&$second['itemsUpdated']===0,'replayed migration makes no additional changes');
    foreach($expected as $table=>$columns){$assert($columnSnapshot($db,$table)===$columns,'migrated columns equal fresh installation: '.$table);}
    $assert((int)$db->query("SELECT COUNT(*) FROM others_inventory_items WHERE public_id='race-last-item'")->fetchColumn()===1,'migration preserves referenced item identities');
    $db=null;
    require __DIR__ . '/Support/DetachedContainerMannyConcurrencyTests.php';
    require __DIR__ . '/Support/MineableObjectStockConcurrencyTests.php';
    require __DIR__ . '/Support/MineableLifecycleConcurrencyTests.php';
    require __DIR__ . '/Support/MiningAtomicConcurrencyTests.php';
    require __DIR__ . '/Support/MiningCapacityConcurrencyTests.php';
    require __DIR__ . '/Support/ProbeLossConcurrencyTests.php';
    require __DIR__ . '/Support/ForgottenMannyConcurrencyTests.php';
    require __DIR__ . '/Support/MiningRetryConcurrencyTests.php';
    require __DIR__ . '/Support/CraftingRetryConcurrencyTests.php';
    require __DIR__ . '/Support/CraftingBatchConcurrencyTests.php';
    require __DIR__ . '/Support/FailedMannyRecallConcurrencyTests.php';
    require __DIR__ . '/Support/ProbeInspectionConcurrencyTests.php';
    require __DIR__ . '/Support/ProbeLootingTransferConcurrencyTests.php';
    require __DIR__ . '/Support/StorageRetryConcurrencyTests.php';
    require __DIR__ . '/Support/OracleArchiveConcurrencyTests.php';
    require __DIR__ . '/Support/ReliquaryConcurrencyTests.php';
}finally{
    // Remove only tables bearing this run's unpredictable prefix.
    if($tables!==[]){
        $cleanup=$factory->create();$cleanup->exec('SET FOREIGN_KEY_CHECKS=0');
        try{foreach(array_reverse($tables) as $table){$cleanup->exec('DROP TABLE IF EXISTS `'.$table.'`');}}
        finally{$cleanup->exec('SET FOREIGN_KEY_CHECKS=1');}
    }
    $iterator=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach($iterator as $entry){if($entry->isDir()){rmdir($entry->getPathname());}else{unlink($entry->getPathname());}}rmdir($directory);
}
