<?php
declare(strict_types=1);

use VonNeumannGame\Domain\Mission;
use VonNeumannGame\Domain\ProbeItem;
use VonNeumannGame\Repository\MissionRepository;
use VonNeumannGame\Repository\PlayerRepository;
use VonNeumannGame\Repository\NeumannProbeRepository;
use VonNeumannGame\Repository\ProbeMessageRepository;
use VonNeumannGame\Sector\Planet;
use VonNeumannGame\Sector\SectorContent;
use VonNeumannGame\Sector\SectorCoordinates;
use VonNeumannGame\Service\MissionService;

// Uses the suite's independent connections/barrier, including MariaDB when selected.
$db = $connect();
$oraclePlayer = (new PlayerRepository($db))->createPlayer('oracle-race-' . bin2hex(random_bytes(4)), null);
$oracleSector = new SectorCoordinates(10, 10, 0);
$dropSector = new SectorCoordinates(12, 12, 0);
$oracleProbes = new NeumannProbeRepository($db);
$probeA = $oracleProbes->createForPlayer($oraclePlayer->id, 'Archive A', $dropSector);
$probeB = $oracleProbes->createForPlayer($oraclePlayer->id, 'Archive B', $dropSector);
$oracleMissions = new MissionRepository($db);
$oracleMission = $oracleMissions->create($oraclePlayer->id, MissionService::ORACLE_MISSION_TYPE, 'Oracle', metadata: [
    'scenario' => 'oracle', 'planetId' => 'race-oracle-world', 'sector' => $oracleSector->toArray(),
    'deliveredBiologicalArchives' => 0, 'deliveredArchiveUids' => [],
]);
$missionUid = $oracleMission->uid;
$db = null;
$operations = [];
foreach ([$probeA, $probeB] as $index => $probe) {
    $operations[] = static function (PDO $db) use ($probe, $dropSector, $index): array {
        $service = new MissionService(new MissionRepository($db));
        $destination = new Planet('race-destination', 'Destination', 'terrestrial', 1, 1, true, 0.8, []);
        return $service->handleOracleBiologicalArchiveDrop($probe, new SectorContent($dropSector, [$destination]), $destination, $probe->playerId,
            'drop-' . $index, [['uid' => 'race-archive-' . $index, 'type' => ProbeItem::TYPE_BIOLOGICAL_ARCHIVE, 'metadata' => ['originPlanetId' => 'race-oracle-world']]]);
    };
}
$results = $race($operations);
$assert(count(array_filter($results, fn(array $r): bool => $r['ok'])) === 2, 'concurrent archive deliveries from two probes both succeed');
$db = $connect();
$mission = (new MissionRepository($db))->findByUidForPlayer($oraclePlayer->id, $missionUid);
$assert($mission->metadata['deliveredBiologicalArchives'] === 2 && count($mission->metadata['deliveredArchiveUids']) === 2, 'concurrent deliveries do not lose an archive credit');
$db = null;
$race($operations);
$db = $connect();
$mission = (new MissionRepository($db))->findByUidForPlayer($oraclePlayer->id, $missionUid);
$assert($mission->metadata['deliveredBiologicalArchives'] === 2, 'concurrent retries cannot duplicate archive credit');
$db = null;
$operations = [];
foreach ([$probeA, $probeB] as $probe) {
    $probe->currentSector = $oracleSector;
    $operations[] = static function (PDO $db) use ($probe): bool {
        return (new MissionService(new MissionRepository($db), new ProbeMessageRepository($db)))->completeReadyOracleMissions($probe);
    };
}
$results = $race($operations);
$assert(count(array_filter($results, fn(array $r): bool => $r['ok'])) === 2, 'simultaneous returns complete without errors');
$db = $connect();
$mission = (new MissionRepository($db))->findByUidForPlayer($oraclePlayer->id, $missionUid);
$assert($mission->status === Mission::STATUS_COMPLETED, 'simultaneous returns activate the Oracle');
$assert((int) $db->query("SELECT COUNT(*) FROM probe_messages WHERE sender_id='race-oracle-world'")->fetchColumn() === 1, 'simultaneous returns send exactly one Oracle activation message');
$db = null;
