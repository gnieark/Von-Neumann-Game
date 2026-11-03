<?php

declare(strict_types=1);

use VonNeumannGame\Database\SchemaInitializer;
use VonNeumannGame\Database\Migration\ProbeLootingSchemaMigration;
use VonNeumannGame\Repository\PlayerProbeInspectionRepository;
use VonNeumannGame\Repository\ProbeLootingActivityInitializationRepository;
use VonNeumannGame\Repository\ProbeLootingAlertDeliveryRepository;
use VonNeumannGame\Repository\Storage\SectorStorageTransferRepository;

$runProbeLootingPersistenceTests = static function (PDO $db, callable $assert): void {
    $mysql = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    $schema = new SchemaInitializer($mysql ? 'mysql' : 'sqlite');
    $statements = (new ReflectionMethod(SchemaInitializer::class, 'statements'))->invoke($schema);
    // Recreate the actual pre-V1 structure, with active reservations.
    foreach ($statements as $sql) {
        if (str_contains($sql, 'player_probe_inspections') || str_contains($sql, 'probe_looting_alert_deliveries')
            || str_contains($sql, 'probe_looting_activity_initialization') || str_contains($sql, 'idx_sector_transfers_source_')) { continue; }
        $sql = str_replace("('depot','detached','container')", "('depot','detached')", $sql);
        foreach ($schema->probeLootingTransferColumns() as $name => $definition) { $sql = str_replace("$name $definition,", '', $sql); }
        $db->exec($sql);
    }
    $db->exec("INSERT INTO players(id,username,created_at,updated_at,last_game_action_at) VALUES(1,'old-player','old','old',NULL),(2,'active-player','old','old','2026-10-01T00:00:00+00:00')");
    $db->exec("INSERT INTO sector_storage_transfers(id,public_id,player_id,actor_kind,actor_public_id,external_storage_kind,external_storage_id,direction,status,manifest_json,resources_json,items_json,started_at,ends_at,updated_at) VALUES(7,'v1-transfer',1,'manny','worker','depot','1','from_storage','queued','{}','{}','[]','start','end','start')");
    $db->exec("INSERT INTO sector_storage_resource_reservations VALUES(7,'depot','1','metals',2)");
    $db->exec("INSERT INTO sector_storage_capacity_reservations VALUES(7,'container','2',2)");
    $db->exec("INSERT INTO sector_storage_item_claims VALUES('depot','1','item',7)");
    $before = $db->query('SELECT * FROM sector_storage_transfers')->fetch(PDO::FETCH_ASSOC);
    $migration = new ProbeLootingSchemaMigration($db);
    $assert(count($migration->run(false)['missingColumns']) === 6, 'V1 dry run detects all missing columns');
    $assert($before === $db->query('SELECT * FROM sector_storage_transfers')->fetch(PDO::FETCH_ASSOC), 'dry run preserves rows');
    // Simulate an interrupted additive DDL step, then explicitly resume.
    $db->exec('ALTER TABLE sector_storage_transfers ADD COLUMN source_probe_id INTEGER NULL');
    $assert(count($migration->run(false)['missingColumns']) === 5, 'partial migration is detected');
    $migration->run(true);
    $after = $db->query('SELECT * FROM sector_storage_transfers')->fetch(PDO::FETCH_ASSOC);
    foreach ($before as $key => $value) { $assert($after[$key] === $value, 'migration preserves transfer ' . $key); }
    foreach ($schema->probeLootingTransferColumns() as $name => $_) { $assert($after[$name] === null, 'historical source field stays NULL: ' . $name); }
    foreach (['resource_reservations','capacity_reservations','item_claims'] as $suffix) {
        $assert((int) $db->query('SELECT COUNT(*) FROM sector_storage_' . $suffix)->fetchColumn() === 1, 'preserves ' . $suffix);
    }
    $assert($db->query('SELECT last_game_action_at FROM players WHERE id=1')->fetchColumn() === null, 'structure migration never resets activity');
    $assert($db->query('SELECT last_game_action_at FROM players WHERE id=2')->fetchColumn() === '2026-10-01T00:00:00+00:00', 'structure preserves existing date');
    $migration->run(true);
    $assert(!$migration->run(false)['changeRequired'], 'structure replay converges');
    $schema->initialize($db);
    $assert(!$migration->run(false)['changeRequired'], 'fresh schema and migrated schema agree');
    $db->exec("UPDATE sector_storage_transfers SET external_storage_kind='container' WHERE id=7");
    $assert($db->query('SELECT external_storage_kind FROM sector_storage_transfers WHERE id=7')->fetchColumn() === 'container', 'new constraint accepts container');
    $transfers = new SectorStorageTransferRepository($db);
    $db->beginTransaction();
    $transfers->recordProbeSource(7, 99, 2, '2026-10-01T00:00:00+00:00');
    $db->commit();
    $assert(count($transfers->pendingForSourcePlayer(2)) === 1, 'source cleanup finds pending transfer');
    $db->beginTransaction();
    $assert($transfers->invalidateQueued(7, 'target_reactivated', 'now'), 'queued transfer invalidates once');
    $assert(!$transfers->invalidateQueued(7, 'other', 'later'), 'invalidation reason cannot be replaced');
    $released = 0;
    $assert($transfers->releaseInvalidatedOnce(7, 'now', static function () use (&$released): void { $released++; }), 'claims release marker');
    $db->rollBack();
    $assert($transfers->findByPublicId('v1-transfer')['invalidated_at'] === null, 'rollback restores invalidation and release marker');
    $db->beginTransaction();
    $transfers->invalidateQueued(7, 'target_reactivated', 'now');
    $transfers->releaseInvalidatedOnce(7, 'now', static function () use (&$released): void { $released++; });
    $assert(!$transfers->releaseInvalidatedOnce(7, 'now', static function (): void { throw new RuntimeException('double release'); }), 'release callback runs only once');
    $db->commit();
    $assert($transfers->pendingForSourcePlayer(2) === [], 'released queued transfer leaves cleanup candidates');
    $db->exec("DELETE FROM players WHERE id=2");
    $assert($transfers->findByPublicId('v1-transfer')['source_player_id'] == 2, 'source deletion preserves transfer history');
    // Use a real probe for inspection foreign keys.
    $probe = (new \VonNeumannGame\Repository\NeumannProbeRepository($db))->createForPlayer(1, 'V1 probe', new \VonNeumannGame\Sector\SectorCoordinates(0,0,0));
    $rights = new PlayerProbeInspectionRepository($db);
    $rights->replace(1, $probe->id, 'inspection', 'old-activity');
    $rights->replace(1, $probe->id, 'new-inspection', 'new-activity');
    $assert(!$rights->deleteIfActivityMatches(1, $probe->id, 'old-activity'), 'stale cleanup cannot remove new inspection');
    $assert($rights->findForPlayer(1, [$probe->id])[$probe->id]['observed_activity_at'] === 'new-activity', 'batch reads latest shared knowledge');
    $assert($rights->findForPlayer(1, []) === [], 'empty rights list is empty');
    $assert($rights->deleteIfActivityMatches(1, $probe->id, 'new-activity'), 'matching cleanup deletes inspection');
    $proofs = new ProbeLootingAlertDeliveryRepository($db);
    $db->beginTransaction();
    $proofs->deliverOnce('inspection:1', $probe->id, 'now', static function (): void {});
    $db->rollBack();
    $db->beginTransaction();
    $assert($proofs->deliverOnce('inspection:1', $probe->id, 'now', static function (): void {}), 'rolled back proof can be delivered');
    $assert(!$proofs->deliverOnce('inspection:1', $probe->id, 'now', static function (): void { throw new RuntimeException('duplicate'); }), 'proof prevents second delivery');
    $db->commit();
    $db->exec("INSERT INTO players(id,username,created_at,updated_at,last_game_action_at) VALUES(3,'another-old-player','old','old','2026-01-01T00:00:00+00:00')");
    $init = new ProbeLootingActivityInitializationRepository($db);
    $assert($init->status() === null, 'no automatic launch initialization');
    $now = '2026-11-03T12:00:00+00:00';
    $result = $init->initialize($now);
    $assert($result['initialized_at'] === $now, 'launch timestamp is durable');
    $assert((int) $result['player_count'] === 2, 'launch records the number of existing players');
    $assert($db->query('SELECT last_game_action_at FROM players WHERE id=3')->fetchColumn() === $now, 'launch uses the same UTC timestamp for previously active players');
    $assert($db->query('SELECT last_game_action_at FROM players WHERE id=1')->fetchColumn() === $now, 'launch initializes previously NULL player');
    $db->exec("UPDATE players SET last_game_action_at='2026-11-04T00:00:00+00:00' WHERE id=1");
    try { $init->initialize($now); $assert(false, 'second reset must refuse'); }
    catch (RuntimeException) { $assert(true, 'second reset refuses'); }
    $assert($db->query('SELECT last_game_action_at FROM players WHERE id=1')->fetchColumn() === '2026-11-04T00:00:00+00:00', 'replay preserves subsequent activity');
    $new = (new \VonNeumannGame\Repository\PlayerRepository($db))->createPlayer('new-v1', null);
    $assert($new->lastGameActionAt === $new->createdAt, 'new account starts protected');
    if (!$mysql) { $assert($db->query('PRAGMA foreign_key_check')->fetch() === false, 'SQLite references remain valid'); }
};
