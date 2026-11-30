<?php
declare(strict_types=1);

use VonNeumannGame\AppFactory;
use VonNeumannGame\Database\Migration\ArchiveProvenanceMigration;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$options = ['database-config' => 'config/database.json', 'universe-path' => 'data/universe'];
$apply = $maintenance = $assignNearest = false;
foreach (array_slice($argv, 1) as $argument) {
    if ($argument === '--apply') { $apply = true; }
    elseif ($argument === '--dry-run') { $apply = false; }
    elseif ($argument === '--maintenance-confirmed') { $maintenance = true; }
    elseif ($argument === '--assign-nearest') { $assignNearest = true; }
    elseif ($argument === '--help') {
        echo "Usage: php scripts/one-shot-scripts/migrate-archive-provenance.php [--database-config=PATH] [--universe-path=PATH] [--assignments=JSON] [--assign-nearest] [--restore=BACKUP_JSON] [--report=NEW_JSON] [--dry-run | --apply --maintenance-confirmed --backup=NEW_JSON]\n";
        exit(0);
    } elseif (preg_match('/^--(database-config|universe-path|assignments|report|backup|restore)=(.+)$/', $argument, $match)) { $options[$match[1]] = $match[2]; }
    else { fwrite(STDERR, "Unknown option: $argument\n"); exit(2); }
}

try {
    if (isset($options['restore']) && ($assignNearest || isset($options['assignments']))) { throw new RuntimeException('Restoration cannot be combined with origin assignments.'); }
    if ($apply && (!$maintenance || !isset($options['backup']))) { throw new RuntimeException('Application requires stopped API/workers, --maintenance-confirmed and --backup=NEW_JSON.'); }
    $root = dirname(__DIR__, 2);
    $factory = new AppFactory($root);
    $pdo = $factory->pdo($options['database-config'], initializeSchema: false);
    $universe = str_starts_with($options['universe-path'], '/') ? $options['universe-path'] : $root . '/' . $options['universe-path'];
    $assignments = isset($options['assignments']) ? json_decode(file_get_contents($options['assignments']), true, 512, JSON_THROW_ON_ERROR) : [];
    $threshold = \VonNeumannGame\Config\Config::float($factory->gameplayConfig(), 'intelligentLife.scenarios.oracle.minimumDestinationHabitabilityScore', 0.5);
    $migration = new ArchiveProvenanceMigration($pdo, $universe, $assignments, $threshold, $assignNearest);
    $restoring = isset($options['restore']);
    $plan = $restoring
        ? $migration->rollbackPlan(json_decode(file_get_contents($options['restore']), true, 512, JSON_THROW_ON_ERROR))
        : $migration->plan();
    $save = static function (string $path, array $data): void {
        $mask = umask(0077);
        try { $handle = fopen($path, 'x'); } finally { umask($mask); }
        if ($handle === false) { throw new RuntimeException('Cannot create exclusive report/backup.'); }
        try {
            $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
            if (fwrite($handle, $json) !== strlen($json) || !fflush($handle) || !fsync($handle)) { throw new RuntimeException('Incomplete report/backup.'); }
        } finally { fclose($handle); }
    };
    if (isset($options['report'])) { $save($options['report'], $plan); }
    printf("Archives: %d; historical inferences: %d; approximate assignments: %d; SQL changes: %d; sector files: %d; unresolved: %d\n", count($plan['assignments'] ?? []), count($plan['inferences'] ?? []), count($plan['approximations'] ?? []), count($plan['sql']), count($plan['files']), count($plan['issues']));
    if ($plan['issues'] !== []) {
        echo json_encode($plan['issues'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), "\n";
        exit(1);
    }
    if (!$apply) { echo "Dry run; no changes. Review the report and inferred origins before applying.\n"; exit(0); }
    $save($options['backup'], $plan);
    $migration->apply($plan);
    echo $restoring ? "Archive migration backup restored.\n" : "Archive provenance and active Oracle progress migrated. Previously acquired Oracles preserved.\n";
} catch (Throwable $error) {
    fwrite(STDERR, 'Archive migration failed: ' . $error->getMessage() . "\n");
    exit(1);
}
