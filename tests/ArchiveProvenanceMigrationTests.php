<?php
declare(strict_types=1);

use VonNeumannGame\Database\Migration\ArchiveProvenanceMigration;
use VonNeumannGame\Database\SchemaInitializer;
use VonNeumannGame\Domain\Mission;
use VonNeumannGame\Domain\ProbeItem;
use VonNeumannGame\Repository\MissionRepository;
use VonNeumannGame\Repository\PlayerRepository;
use VonNeumannGame\Repository\NeumannProbeRepository;
use VonNeumannGame\Repository\ProbeItemRepository;
use VonNeumannGame\Sector\Planet;
use VonNeumannGame\Sector\SectorContent;
use VonNeumannGame\Sector\SectorCoordinates;
use VonNeumannGame\Sector\SectorDriftingItem;
use VonNeumannGame\Sector\SectorFileRepository;

require dirname(__DIR__) . '/vendor/autoload.php';
$assert = static function (bool $ok, string $message): void {
    if (!$ok) { throw new RuntimeException($message); }
    echo "OK $message\n";
};
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
(new SchemaInitializer('sqlite'))->initialize($pdo);
$universe = sys_get_temp_dir() . '/vng-archive-migration-' . bin2hex(random_bytes(5));
mkdir($universe, 0700);
$files = new SectorFileRepository($universe);
$originSector = new SectorCoordinates(2, 2, 0);
$destinationSector = new SectorCoordinates(4, 4, 0);
$origin = new Planet('archive-origin', 'Source', 'terrestrial', 1, 1, true, 0.7, [], intelligentLife: true);
$destination = new Planet('archive-destination', 'Destination', 'terrestrial', 1, 1, true, 0.8, []);
$destinationSystem = new \VonNeumannGame\Sector\SolarSystem('destination-system', 'System',
    new \VonNeumannGame\Sector\Star('destination-star', 'Star', 'G', 1, 5800, 1, 1), null,
    [new \VonNeumannGame\Sector\OrbitingBody($destination, new \VonNeumannGame\Sector\OrbitDescriptor(1, 0, 0))], 2, 1);
$files->save(new SectorContent($destinationSector, [$destinationSystem]));
$legacy = new SectorContent($originSector, [$origin, new SectorDriftingItem('drifting-item-biological_archive', 'Archives', ProbeItem::TYPE_BIOLOGICAL_ARCHIVE, 2, 0.05, originPlanetId: $origin->getId())]);
$files->save($legacy);
$legacyPath = $files->getPath($originSector);
$legacyData = json_decode(file_get_contents($legacyPath), true, 512, JSON_THROW_ON_ERROR);
unset($legacyData['objects'][1]['originPlanetId']);
file_put_contents($legacyPath, json_encode($legacyData, JSON_THROW_ON_ERROR));
$player = (new PlayerRepository($pdo))->createPlayer('archive-migration', null);
$probe = (new NeumannProbeRepository($pdo))->createForPlayer($player->id, 'Carrier', $originSector);
$missions = new MissionRepository($pdo);
$createMission = fn(string $planet, array $sector) => $missions->create($player->id, 'first_contact.oracle', 'Oracle', metadata: ['scenario' => 'oracle', 'planetId' => $planet, 'sector' => $sector]);
$actualMission = $createMission($origin->getId(), $originSector->toArray());
$wrongMission = $createMission('wrong-origin', (new SectorCoordinates(6, 6, 0))->toArray());
$wrongMission = $missions->updateMetadata($wrongMission, $wrongMission->metadata + ['deliveredBiologicalArchives' => 2, 'destinationPlanetId' => $destination->getId(), 'destinationSector' => $destinationSector->toArray()]);
$completed = $createMission('acquired-oracle', (new SectorCoordinates(8, 8, 0))->toArray());
$completed = $missions->updateMetadata($completed, $completed->metadata + ['deliveredBiologicalArchives' => 2]);
$completed = $missions->markCompleted($completed);
$container = 'legacy-drop';
$pdo->prepare("INSERT INTO detached_storage_containers(object_id,source_container_uid,sector_x,sector_y,sector_z,mode,owner_probe_id,owner_player_id,origin_probe_id,target_object_id,container_kind,container_label,container_sort_order,capacity,capacity_unit,created_at,updated_at) VALUES (?,?,?,?,?,'dropped_on_planet',?,?,?,?, 'additional','Drop',1,1,'earth_container_equivalent',?,?)")
    ->execute([$container, 'legacy-container', 4, 4, 0, $probe->id, $player->id, $probe->id, $destination->getId(), gmdate('c'), gmdate('c')]);
foreach (['legacy-a','legacy-b'] as $uid) {
    $pdo->prepare("INSERT INTO detached_storage_container_items(container_object_id,uid,type,name,container_space,audit_metadata_json) VALUES (?,?,'biological_archive','Archive',0.05,'{}')")->execute([$container, $uid]);
}
$warning = (new \VonNeumannGame\Repository\ProbeDamageWarningRepository($pdo))->createMannyReportAlert($probe->id, $destinationSector, $container, 'Oracle', 'Both biological archives have been delivered. Returning to the requesting planet in relative sector (6, 6, 0) would be advisable.', 'oracle_mission');
$pdo->prepare('UPDATE probe_missions SET updated_at=? WHERE id=?')->execute([$warning->createdAt, $wrongMission->id]);
$onboard = (new ProbeItemRepository($pdo))->create($probe->id, ProbeItem::TYPE_BIOLOGICAL_ARCHIVE, 'Archive', 0.05, ['originPlanetId' => $origin->getId()], uid: 'onboard');
$pdo->exec("UPDATE probe_items SET audit_metadata_json='{}' WHERE uid='onboard'");
$before = $pdo->query('SELECT metadata_json FROM probe_missions ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
$blocked = (new ArchiveProvenanceMigration($pdo, $universe))->plan();
$assert(count($blocked['issues']) >= 4, 'unresolved items and drifting pile prevent migration');
$assert($before === $pdo->query('SELECT metadata_json FROM probe_missions ORDER BY id')->fetchAll(PDO::FETCH_COLUMN), 'planning does not write SQL');
$blockedRefused = false;
try { (new ArchiveProvenanceMigration($pdo, $universe))->apply($blocked); } catch (RuntimeException) { $blockedRefused = true; }
$assert($blockedRefused, 'apply rejects an unresolved plan');
$key = substr($legacyPath, strlen($universe) + 1) . '#drifting-item-biological_archive';
$nearest = (new ArchiveProvenanceMigration($pdo, $universe, assignNearest: true))->plan();
$assert($nearest['issues'] === [] && count($nearest['approximations']) === 4, 'nearest attribution explicitly resolves inventories and drifting pile');
$assert($nearest['assignments']['onboard'] === $origin->getId() && $nearest['assignments']['legacy-a'] === $origin->getId(), 'nearest known Oracle origin is selected, with stable mission-ID tie breaking');
$assert(count($nearest['approximations'][1]['equallyNearOrigins']) === 2, 'equally near alternatives are recorded for review');
$assert($nearest['approximations'][3]['distance'] === 0 && $nearest['approximations'][3]['quantity'] === 2, 'pile report includes quantity and distance to its assigned origin');
$assert($pdo->query("SELECT audit_metadata_json FROM probe_items WHERE uid='onboard'")->fetchColumn() === '{}', 'approximation planning leaves source data untouched');
$explicit = (new ArchiveProvenanceMigration($pdo, $universe, ['items' => ['onboard' => 'explicit-world']], assignNearest: true))->plan();
$assert($explicit['assignments']['onboard'] === 'explicit-world', 'explicit assignments take precedence over nearest approximation');
$assignments = ['items' => ['legacy-a' => $origin->getId(), 'legacy-b' => $origin->getId(), 'onboard' => $origin->getId()], 'drifting' => [$key => $origin->getId()]];
$migration = new ArchiveProvenanceMigration($pdo, $universe, $assignments);
$plan = $migration->plan();
$assert($plan['issues'] === [], 'reviewed assignments resolve legacy inventories and sector pile');
$assert(count($plan['files']) === 1, 'migration plans sector JSON identity transformation');
$migration->apply($plan);
$assert($missions->findByUidForPlayer($player->id, $actualMission->uid)->metadata['deliveredBiologicalArchives'] === 2, 'historical deposits credit their own civilization');
$assert($missions->findByUidForPlayer($player->id, $wrongMission->uid)->metadata['deliveredBiologicalArchives'] === 0, 'incorrect active mission credit is removed');
$retained = $missions->findByUidForPlayer($player->id, $completed->uid);
$assert($retained->status === Mission::STATUS_COMPLETED && $retained->completedAt === $completed->completedAt && $retained->metadata['deliveredBiologicalArchives'] === 2, 'previously acquired Oracle and its completion timestamp are preserved');
$assert($files->load($originSector)->findObjectById(SectorDriftingItem::objectIdForItemType(ProbeItem::TYPE_BIOLOGICAL_ARCHIVE, $origin->getId()))?->getOriginPlanetId() === $origin->getId(), 'migrated sector is readable by canonical runtime');
$again = $migration->plan();
$assert($again['issues'] === [] && $again['sql'] === [] && $again['files'] === [], 'migration is idempotent');
$canonical = (new ArchiveProvenanceMigration($pdo, $universe, assignNearest: true))->plan();
$assert($canonical['sql'] === [] && $canonical['files'] === [] && $canonical['approximations'] === [], 'nearest option never reassigns canonical origins');

// A changed SQL row is detected and rolls back preceding updates.
$conflictPlan = $plan;
$conflictPlan['files'] = [];
$refused = false;
try { $migration->apply($conflictPlan); } catch (RuntimeException) { $refused = true; }
$assert($refused, 'stale plan cannot overwrite migrated state');

$rollback = $migration->rollbackPlan($plan);
$migration->apply($rollback);
$assert($pdo->query("SELECT audit_metadata_json FROM probe_items WHERE uid='onboard'")->fetchColumn() === '{}', 'explicit rollback restores original SQL metadata');
$assert(file_get_contents($legacyPath) === $plan['files'][0]['before'], 'explicit rollback restores original sector JSON');
$migration->apply($plan);
$assert($migration->plan()['sql'] === [], 'migration can be reapplied after an exact rollback');

// Historical reconstruction requires matching collector, visit interval and first contact.
$manny = (new \VonNeumannGame\Repository\MannyRepository($pdo))->createForProbe($probe->id, 'Collector');
$at = '2026-11-20T12:00:00+00:00';
$timeline = array_fill_keys(['startedAt','preparationEndsAt','accelerationEndsAt','cruiseEndsAt','decelerationEndsAt','arrivalAt'], new DateTimeImmutable('2026-11-20T11:00:00+00:00'));
$movement = (new \VonNeumannGame\Repository\ProbeMovementRepository($pdo))->create($probe->id, SectorCoordinates::origin(), $originSector, 2, $timeline, 0);
$pdo->prepare("UPDATE probe_movements SET status='arrived' WHERE id=?")->execute([$movement->id]);
$pdo->prepare("UPDATE probe_missions SET created_at='2026-11-20T11:01:00+00:00' WHERE id=?")->execute([$actualMission->id]);
$message = (new \VonNeumannGame\Repository\ProbeMessageRepository($pdo))->createForEndpoints('planet', $origin->getId(), null, null, 'probe', (string) $probe->id, null, $probe->id, $originSector, \VonNeumannGame\Service\MissionService::ORACLE_INITIAL_MESSAGE);
$pdo->prepare("UPDATE probe_messages SET created_at='2026-11-20T11:01:00+00:00' WHERE id=?")->execute([$message->id]);
$metadata = ['source' => 'salvaged_drifting_item', 'recoveredByMannyId' => $manny->uid, 'recoveredAt' => $at];
$pdo->prepare('UPDATE probe_items SET audit_metadata_json=? WHERE uid=?')->execute([json_encode($metadata), 'onboard']);
$inferred = (new ArchiveProvenanceMigration($pdo, $universe))->plan();
$assert($inferred['issues'] === [] && count($inferred['inferences']) === 1 && $inferred['assignments']['onboard'] === $origin->getId(), 'dated first contact and movement history reconstruct a unique origin');
$preferred = (new ArchiveProvenanceMigration($pdo, $universe, assignNearest: true))->plan();
$assert(count($preferred['inferences']) === 1 && $preferred['approximations'] === [], 'historical reconstruction takes precedence over approximation');
$otherProbe = (new NeumannProbeRepository($pdo))->createForPlayer($player->id, 'Transferred carrier', new SectorCoordinates(100, 100, 0));
$pdo->prepare('UPDATE probe_items SET probe_id=? WHERE uid=?')->execute([$otherProbe->id, 'onboard']);
$transferred = (new ArchiveProvenanceMigration($pdo, $universe, assignNearest: true))->plan();
$assert($transferred['issues'] === [] && $transferred['assignments']['onboard'] === $origin->getId()
    && $transferred['approximations'][0]['reference']['movementId'] === $movement->id, 'transferred archive uses collector history before current carrier location');
$pdo->prepare("UPDATE probe_missions SET created_at='2099-01-01T00:00:00+00:00' WHERE id=?")->execute([$actualMission->id]);
$future = (new ArchiveProvenanceMigration($pdo, $universe, assignNearest: true))->plan();
$assert(!isset($future['assignments']['onboard']) && $future['issues'] !== [], 'no plausible origin before recovery remains unresolved instead of inventing a future source');
$pdo->prepare("INSERT INTO scheduled_events(type,entity_type,entity_id,run_at,status,payload_json,created_at,updated_at) VALUES ('manny.task','manny',? ,?,'pending',?, ?,?)")->execute([$manny->id, $at, '{"reservedItem":{"type":"biological_archive"}}', $at, $at]);
$assert((new ArchiveProvenanceMigration($pdo, $universe))->plan()['issues'] !== [], 'unsettled archive cargo prevents migration');
echo "Archive provenance migration tests passed.\n";
