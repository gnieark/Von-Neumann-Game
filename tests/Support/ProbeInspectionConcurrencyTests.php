<?php

declare(strict_types=1);
require_once __DIR__ . '/ProbeInspectionFixture.php';

(static function () use ($connect, $race, $assert, $directory): void {
    $db = $connect(); $f = probeInspectionFixture($db, $directory);
    $sector = new \VonNeumannGame\Sector\SectorCoordinates(906,906,0);
    [$observer, $manny] = miningAtomicActor($f, 'inspection-race-observer', $sector);
    [$victim] = miningAtomicActor($f, 'inspection-race-victim', $sector);
    $db->prepare('UPDATE players SET last_game_action_at=? WHERE id=?')->execute([gmdate('c',time()-61*86400),$victim->playerId]);
    $manny = $f['mining']->startInspectSectorObject($observer,$manny->uid,'probe-'.$victim->id);
    $eventId = probeInspectionDue($f,$manny);
    $observerId = $observer->id; $victimId = $victim->id; $mannyId = $manny->id;
    $f = $db = null;
    $execute = static function (PDO $db) use ($directory,$eventId): bool {
        probeInspectionExecute(probeInspectionFixture($db,$directory),$eventId);
        return true;
    };
    $results = $race([$execute,$execute]);
    $assert($results[0]['ok'] && $results[1]['ok'], 'two concurrent workers complete one probe inspection: '.json_encode($results));
    $db = $connect(); $f = probeInspectionFixture($db,$directory);
    $query = $db->prepare('SELECT COUNT(*) FROM probe_damage_warnings WHERE probe_id IN (?,?) AND container_id=\'probe\''); $query->execute([$observerId,$victimId]);
    $assert((int)$query->fetchColumn()===2,'concurrent inspection delivers one victim alert and one report');
    $query = $db->prepare('SELECT COUNT(*) FROM probe_looting_alert_deliveries WHERE event_key=?'); $query->execute(['inspection:'.$eventId]);
    $assert((int)$query->fetchColumn()===2,'inspection retains one proof per recipient');
    $assert($f['events']->findById($eventId)->status==='done' && $f['mannies']->findById($mannyId)->isOnProbe(),'concurrent completion acknowledges event and returns Manny once');
    $f['alerts']->deleteAllForProbe($victimId);
    probeInspectionExecute($f,$eventId);
    $query = $db->prepare('SELECT COUNT(*) FROM probe_damage_warnings WHERE probe_id=?'); $query->execute([$victimId]);
    $assert((int)$query->fetchColumn()===0,'event replay after alert deletion preserves delivery proof');
    // Exercise the proof insertion itself on independent connections, without
    // relying on the event fence to serialize the two calls.
    $proofKey = 'inspection:proof-race-'.$eventId;
    $query=$f=$db=null;
    $deliver = static function (PDO $db) use ($proofKey,$victimId,$sector): bool {
        return (new \VonNeumannGame\Database\StorageTransaction($db))->run(static function () use ($db,$proofKey,$victimId,$sector): bool {
            return (new \VonNeumannGame\Repository\ProbeLootingAlertDeliveryRepository($db))->deliverOnce($proofKey,$victimId,gmdate('c'),static function () use ($db,$victimId,$sector): void {
                (new \VonNeumannGame\Repository\ProbeDamageWarningRepository($db))->createProbeInspectionAlert($victimId,$sector,'probe-1','Origin','Concurrent delivery',gmdate('c'));
            });
        });
    };
    $results=$race([$deliver,$deliver]);
    $assert($results[0]['ok'] && $results[1]['ok'] && count(array_filter(array_column($results,'result')))===1,'unique inspection proof admits exactly one concurrent alert writer');
})();
