<?php

declare(strict_types=1);
require_once __DIR__ . '/ProbeLootingTransferFixture.php';

/** A real SQL boundary signal, with no alteration of locks or production services. */
final class ProbeLootingBoundaryStatement extends PDOStatement
{
    protected function __construct(private object $hook) {}
    public function execute(?array $params = null): bool
    {
        $matches = $this->hook->phase === 'after'
            ? str_contains($this->queryString, 'SET amount=ROUND(amount-CAST') && ($params[2] ?? null) === $this->hook->source
            : str_contains($this->queryString, 'FOR UPDATE') && $params === [$this->hook->source];
        if (!$this->hook->fired && $matches) {
            $this->hook->fired = true;
            file_put_contents($this->hook->ready, 'ready');
            ($this->hook->wait)($this->hook->woke);
        }
        return parent::execute($params);
    }
}

(static function () use ($connect, $race, $assert, $directory, $mysqlConfig): void {
    $db=$connect();$f=probeLootingTransferFixture($db,$directory);
    $a=probeLootingTransferActors($f,$db,'race-one');
    [$second,$secondManny]=miningAtomicActor($f,'V5 second pillard',$a['probe']->currentSector);
    $f['access']->completeInspection($second,$a['target']->id);
    $f['containers']->setResourceAmount($a['core']->id,'metals',0.05);
    $operations=[];
    foreach ([[$a['probe'],$a['manny']],[$second,$secondManny]] as [$probe,$manny]) {
        $operations[]=static function(PDO $db) use($directory,$probe,$manny,$a):array {
            $f=probeLootingTransferFixture($db,$directory);
            return $f['transfers']->start($probe,$manny->uid,$a['payload'])['transfer'];
        };
    }
    $f=$db=null;
    $results=$race($operations);
    $wins=array_values(array_filter($results,static fn(array $r):bool=>$r['ok']));
    $assert(count($wins)===1,'V5 competing pillagers reserve the last cargo once: '.json_encode($results));
    $id=$wins[0]['result']['id'];
    $db=$connect();$f=probeLootingTransferFixture($db,$directory);$eventId=probeLootingTransferDue($f,$db,$id);$f=$db=null;
    $execute=static function(PDO $db)use($directory,$eventId):bool {probeLootingTransferExecute(probeLootingTransferFixture($db,$directory),$eventId);return true;};
    $results=$race([$execute,$execute]);
    $assert($results[0]['ok']&&$results[1]['ok'],'V5 concurrent workers settle one task: '.json_encode($results));
    $db=$connect();$f=probeLootingTransferFixture($db,$directory);
    $q=$db->prepare('SELECT COUNT(*) FROM probe_looting_alert_deliveries WHERE event_key=?');$q->execute(['transfer:'.$id.':succeeded']);
    $assert((int)$q->fetchColumn()===1 && $f['containers']->resourceAmounts($a['core']->id)['metals']===0.0,'V5 concurrent settlement commits one debit and one alert');
    $q=null;

    $a=probeLootingTransferActors($f,$db,'race-cleanup');
    $t=$f['transfers']->start($a['probe'],$a['manny']->uid,$a['payload'])['transfer'];$id=$t['id'];
    $eventId=probeLootingTransferDue($f,$db,$id);
    $db->prepare('UPDATE players SET last_game_action_at=? WHERE id=?')->execute([gmdate('c'),$a['target']->playerId]);
    $f=$db=null;
    $results=$race([
        static function(PDO $db)use($directory,$a):bool {probeLootingTransferFixture($db,$directory)['external']->transfers->cleanPlayer($a['target']->playerId);return true;},
        static function(PDO $db)use($directory,$eventId):bool {probeLootingTransferExecute(probeLootingTransferFixture($db,$directory),$eventId);return true;},
    ]);
    $assert($results[0]['ok']&&$results[1]['ok'],'V5 cleanup and worker serialize without double release: '.json_encode($results));
    $db=$connect();$f=probeLootingTransferFixture($db,$directory);
    $assert($f['transfers']->get($a['probe'],$id)['error']['code']==='target_reactivated' && $f['containers']->resourceAmounts($a['core']->id,true)['metals']===0.2,'V5 cleanup race preserves cargo and terminal failure');

    // Reciprocal requests share two containers, acquired in the same physical order.
    $a=probeLootingTransferActors($f,$db,'reciprocal');
    $db->prepare('UPDATE players SET last_game_action_at=? WHERE id=?')->execute([$a['old'],$a['probe']->playerId]);
    $f['access']->completeInspection($a['target'],$a['probe']->id);
    $core=$f['containers']->findByUidForProbe($a['probe']->id,'probe-core');$f['containers']->setResourceAmount($core->id,'metals',0.2);
    $op=static function(PDO $db)use($directory,$a):array {return probeLootingTransferFixture($db,$directory)['transfers']->start($a['probe'],$a['manny']->uid,$a['payload'])['transfer'];};
    $reverse=static function(PDO $db)use($directory,$a):array {
        return probeLootingTransferFixture($db,$directory)['transfers']->start($a['target'],$a['victimManny']->uid,
            array_replace($a['payload'],['objectId'=>'probe-'.$a['probe']->id.'-container-probe-core']))['transfer'];
    };
    $f=$db=null;
    $results=$race([$op,$reverse]);
    $assert($results[0]['ok']&&$results[1]['ok'],'V5 reciprocal transfers lock containers in a stable order: '.json_encode($results));

    if ($mysqlConfig===null) {return;}
    $wait=static function(string $path):void {
        $deadline=microtime(true)+10;
        while (!is_file($path)) {if(microtime(true)>$deadline){throw new RuntimeException('V5 SQL boundary timeout');}usleep(10000);clearstatcache(true,$path);}
    };
    foreach (['before','after'] as $phase) {
        $db=$connect();$f=probeLootingTransferFixture($db,$directory);$a=probeLootingTransferActors($f,$db,'boundary-'.$phase);
        $t=$f['transfers']->start($a['probe'],$a['manny']->uid,$a['payload'])['transfer'];$id=$t['id'];
        $eventId=probeLootingTransferDue($f,$db,$id);
        $ready=$directory.'/v5-'.$phase.'-ready';$woke=$directory.'/v5-'.$phase.'-woke';
        $f=$db=null;
        $results=$race([
            static function(PDO $db)use($directory,$a,$eventId,$phase,$ready,$woke,$wait):bool {
                $hook=(object)['phase'=>$phase,'source'=>$a['core']->id,'ready'=>$ready,'woke'=>$woke,'wait'=>$wait,'fired'=>false];
                $db->setAttribute(PDO::ATTR_STATEMENT_CLASS,[ProbeLootingBoundaryStatement::class,[$hook]]);
                probeLootingTransferExecute(probeLootingTransferFixture($db,$directory),$eventId);
                if (!$hook->fired) {throw new RuntimeException('SQL boundary was not reached');}
                return true;
            },
            static function(PDO $db)use($a,$ready,$woke,$wait):bool {
                $wait($ready);
                $db->prepare('UPDATE players SET last_game_action_at=? WHERE id=?')->execute([gmdate('c'),$a['target']->playerId]);
                file_put_contents($woke,'committed');return true;
            },
        ]);
        $assert($results[0]['ok']&&$results[1]['ok'],'V5 owner activity commits without an eligibility lock '.$phase.' final check: '.json_encode($results));
        $db=$connect();$f=probeLootingTransferFixture($db,$directory);$r=$f['transfers']->get($a['probe'],$id);
        $assert($r['status']===($phase==='before'?'failed':'succeeded'),'V5 wake '.$phase.' final check has the specified outcome');
        $assert($f['containers']->resourceAmounts($a['core']->id,true)['metals']===($phase==='before'?0.2:0.15),'V5 accepted race preserves exactly the settled cargo');
        $f=$db=null;
    }
})();
