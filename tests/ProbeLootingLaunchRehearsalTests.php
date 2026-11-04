<?php

declare(strict_types=1);

// Standalone rehearsal: creates its database, or requires an explicitly supplied EMPTY database.
require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/Support/ProbeLootingTransferFixture.php';

use VonNeumannGame\Database\{DatabaseConfig, DatabaseConnectionFactory, SchemaInitializer};
use VonNeumannGame\Database\Migration\WorldMaintenanceBackup;
use VonNeumannGame\Repository\{GerminationDepotRepository, ProbeLootingActivityInitializationRepository};
use VonNeumannGame\Service\ProbeLootingAccessService;

$root = dirname(__DIR__);
$configFile = null;
$emptyDatabase = false;
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--mysql-config=')) { $configFile = substr($arg, 15); }
    elseif ($arg === '--empty-database') { $emptyDatabase = true; }
    else { throw new InvalidArgumentException('Usage: [--mysql-config=PATH [--empty-database]]'); }
}
$base = sys_get_temp_dir() . '/vng-v8-rehearsal-' . bin2hex(random_bytes(6));
mkdir($base, 0700);
$admin = null;
$database = 'vng_v8_test_' . bin2hex(random_bytes(6));
$config = ['driver' => 'sqlite', 'path' => $base . '/test.sqlite'];
if ($configFile !== null) {
    $config = json_decode(file_get_contents($configFile), true, 512, JSON_THROW_ON_ERROR);
    if ($config['driver'] !== 'mysql') { throw new RuntimeException('MariaDB required'); }
    $admin = (new DatabaseConnectionFactory(DatabaseConfig::fromFile($configFile), $root))->create();
    if ($emptyDatabase) {
        if ($admin->query('SHOW TABLES')->fetch() !== false) { throw new RuntimeException('--empty-database requires a completely empty database'); }
    } else {
        $admin->exec('CREATE DATABASE `' . $database . '` CHARACTER SET utf8mb4');
        $config['database'] = $database;
    }
}
$count = 0;
$assert = static function (bool $ok, string $message) use (&$count): void {
    if (!$ok) { throw new RuntimeException($message); }
    $count++; echo "PASS $message\n";
};
try {
    file_put_contents($base . '/database.json', json_encode($config, JSON_THROW_ON_ERROR));
    chmod($base . '/database.json', 0600);
    $db = (new DatabaseConnectionFactory(DatabaseConfig::fromFile($base . '/database.json'), $root))->create();
    $schema = new SchemaInitializer($config['driver']);
    $run = static function (string $script, array $options = [], int $expected = 0) use ($root, $base, $assert): void {
        $args = array_merge([PHP_BINARY, $root . '/scripts/one-shot-scripts/' . $script . '.php', '--database-config=' . $base . '/database.json'], $options);
        exec(implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1', $lines, $status);
        $assert($status === $expected, "$script exit $expected: " . implode(' ', $lines));
    };
    foreach (['existing', 'fresh'] as $case) {
        $universe = $base . '/' . $case . '/universe';
        mkdir($universe . '/sectors', 0700, true);
        file_put_contents($universe . '/sectors/rehearsal.json', '{"fixture":"V8"}');
        $schema->initialize($db);
        if ($case === 'existing') {
            $f = probeLootingTransferFixture($db, $universe);
            [$probe, $manny] = miningAtomicActor($f, 'V8 operator', new \VonNeumannGame\Sector\SectorCoordinates(630, 640, 0));
            [$target] = miningAtomicActor($f, 'V8 target', $probe->currentSector);
            $depots = new GerminationDepotRepository($db);
            $depot = $depots->create(960001, $probe->currentSector, gmdate('c'));
            $db->prepare("INSERT INTO germination_depot_resources(depot_id,resource_type,amount,reserved_amount) VALUES(?,'metals',0.2,0)")->execute([$depot['id']]);
            $db->prepare("UPDATE germination_depots SET state='open' WHERE id=?")->execute([$depot['id']]);
            $depots->recordInspection((int)$depot['id'], $probe->id, gmdate('c'), gmdate('c'));
            $f['transfers']->start($probe, $manny->uid, ['objectId'=>$depot['public_id'], 'containerId'=>'probe-core', 'direction'=>'from_storage', 'kind'=>'resources', 'resources'=>['metals'=>0.05]]);
            $db->exec("UPDATE scheduled_events SET run_at='2099-01-01T00:00:00+00:00'");
            $db->exec("UPDATE mannies SET task_ends_at='2099-01-01T00:00:00+00:00' WHERE current_task IS NOT NULL");
            $db->exec("UPDATE sector_storage_transfers SET ends_at='2099-01-01T00:00:00+00:00'");
            $db->exec('UPDATE players SET last_game_action_at=NULL');
            foreach (['probe','player'] as $suffix) {
                $db->exec('DROP INDEX idx_sector_transfers_source_' . $suffix . ($admin ? ' ON sector_storage_transfers' : ''));
            }
            foreach ($schema->probeLootingTransferColumns() as $name => $_) { $db->exec('ALTER TABLE sector_storage_transfers DROP COLUMN ' . $name); }
            foreach (['player_probe_inspections','probe_looting_alert_deliveries','probe_looting_activity_initialization','manny_task_recoveries'] as $table) { $db->exec('DROP TABLE ' . $table); }
        }
        if ($admin === null) {
            $db->exec('CREATE TEMP TABLE IF NOT EXISTS rehearsal_connection_local(id INTEGER)');
        }
        $backup = new WorldMaintenanceBackup($db, $universe);
        $snapshot = $backup->create($base . '/' . $case . '/original/backup');
        // Restore the snapshot first: the migrations operate on a restored copy of existing data.
        $backup->restore($base . '/' . $case . '/original/backup');
        $compare = static function (bool $afterLaunch = false) use ($db, $snapshot, $base, $case, $assert): void {
            foreach ($snapshot['tables'] as $name => $table) {
                if ($afterLaunch && $name === 'probe_looting_activity_initialization') { continue; }
                if ($afterLaunch && $name === 'players') {
                    $table['columns'] = array_values(array_diff($table['columns'], ['last_game_action_at']));
                }
                $rows = $db->query('SELECT `' . implode('`,`', $table['columns']) . '` FROM `' . $name . '`')->fetchAll(PDO::FETCH_NUM);
                $saved = array_map(static fn($line) => unserialize(base64_decode($line), ['allowed_classes'=>false]), file($base . '/' . $case . '/original/backup/' . $table['name'], FILE_IGNORE_NEW_LINES));
                if ($afterLaunch && $name === 'players') {
                    $activityIndex = array_search('last_game_action_at', $snapshot['tables']['players']['columns'], true);
                    $saved = array_map(static function ($row) use ($activityIndex) { unset($row[$activityIndex]); return array_values($row); }, $saved);
                }
                sort($rows); sort($saved);
                $assert($rows === $saved, "$case preserves all columns of $name");
            }
        };
        foreach ([1,2] as $attempt) {
            $run('migrate-probe-looting');
            $run('migrate-probe-looting', ['--apply','--maintenance','--universe-path='.$universe,'--backup-dir='.$base.'/'.$case.'/structure-'.$attempt]);
            $run('migrate-scheduler-storage-recovery', ['--dry-run']);
            $run('migrate-scheduler-storage-recovery', ['--apply']);
            $compare();
        }
        $assert((int)$db->query('SELECT COUNT(*) FROM probe_looting_activity_initialization')->fetchColumn() === 0, "$case migrations do not initialize activity");
        $run('initialize-probe-looting-activity', ['--apply','--maintenance','--universe-path='.$universe,'--backup-dir='.$base.'/'.$case.'/launch']);
        $init = (new ProbeLootingActivityInitializationRepository($db))->status();
        $assert((int)$init['player_count'] === (int)$db->query('SELECT COUNT(*) FROM players')->fetchColumn(), "$case launch covers every account");
        $q = $db->prepare('SELECT COUNT(*) FROM players WHERE last_game_action_at IS NULL OR last_game_action_at<>?');
        $q->execute([$init['initialized_at']]);
        $assert((int)$q->fetchColumn() === 0, "$case launch uses one timestamp including NULL accounts");
        $q->closeCursor();
        $compare(true);
        if ($case === 'existing') {
            foreach ([60*86400 => 'active', 60*86400+1 => 'inactive'] as $offset => $expected) {
                $clock = new DateTimeImmutable($init['initialized_at']);
                $access = new ProbeLootingAccessService($f['probes'], $f['players'], $f['knowledge'], $f['containers'], static fn() => $clock->modify('+'.$offset.' seconds'));
                $assert($access->completeInspection($probe, $target->id) === $expected, 'launch protects exactly 60 days: '.$expected);
            }
        }
        $run('initialize-probe-looting-activity', [], 1);
        $run('initialize-probe-looting-activity', ['--apply','--maintenance','--universe-path='.$universe,'--backup-dir='.$base.'/'.$case.'/forbidden-second-launch'], 1);
        $assert(!is_dir($base.'/'.$case.'/forbidden-second-launch'), 'second reset rejected before backup');
        file_put_contents($universe . '/sectors/rehearsal.json', '{}');
        $run('migrate-mineable-object-stocks', ['--restore', '--maintenance-confirmed', '--universe-path='.$universe, '--manifest-dir='.$base.'/'.$case.'/original']);
        $compare();
        $assert(file_get_contents($universe . '/sectors/rehearsal.json') === '{"fixture":"V8"}', 'rollback restores sector bytes');
        $tables = $db->query($admin ? "SHOW FULL TABLES WHERE Table_type='BASE TABLE'" : "SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'")->fetchAll(PDO::FETCH_COLUMN);
        $db->exec($admin ? 'SET FOREIGN_KEY_CHECKS=0' : 'PRAGMA foreign_keys=OFF');
        foreach ($tables as $table) { $db->exec('DROP TABLE `' . $table . '`'); }
        $db->exec($admin ? 'SET FOREIGN_KEY_CHECKS=1' : 'PRAGMA foreign_keys=ON');
    }
    echo "V8 {$config['driver']}: $count assertions passed; artifacts $base\n";
} finally {
    if ($admin !== null && !$emptyDatabase) { $admin->exec('DROP DATABASE `' . $database . '`'); }
    if (is_file($base . '/database.json')) { unlink($base . '/database.json'); }
}
