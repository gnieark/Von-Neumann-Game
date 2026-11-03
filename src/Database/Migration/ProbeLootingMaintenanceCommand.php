<?php

declare(strict_types=1);

namespace VonNeumannGame\Database\Migration;

use VonNeumannGame\AppFactory;
use VonNeumannGame\Repository\ProbeLootingActivityInitializationRepository;

final class ProbeLootingMaintenanceCommand
{
    public static function run(array $arguments, string $root, bool $initializeActivity): int
    {
        $options = ['database-config' => null, 'backup-dir' => null, 'universe-path' => null];
        $apply = false;
        $maintenance = false;
        foreach ($arguments as $argument) {
            if ($argument === '--apply') { $apply = true; }
            elseif ($argument === '--dry-run') { $apply = false; }
            elseif ($argument === '--maintenance') { $maintenance = true; }
            elseif ($argument === '--help') {
                echo "Usage: --database-config=PATH [--dry-run | --apply --maintenance --backup-dir=NEW_DIRECTORY --universe-path=PATH]\nSimulation by default. Stop API, workers and other writers before applying. Activity initialization is a separate, one-time launch operation.\n";
                return 0;
            } elseif (preg_match('/^--(database-config|backup-dir|universe-path)=(.+)$/D', $argument, $match)) { $options[$match[1]] = $match[2]; }
            else { throw new \InvalidArgumentException('Unknown or empty option: ' . $argument); }
        }
        $factory = new AppFactory($root);
        $pdo = $factory->pdo($options['database-config'], initializeSchema: false);
        $migration = new ProbeLootingSchemaMigration($pdo);
        $plan = $migration->run(false); // Validate without creating schema or resetting activity.
        $initialization = new ProbeLootingActivityInitializationRepository($pdo);
        if ($initializeActivity) {
            if ($plan['changeRequired']) { throw new \RuntimeException('Apply the complete V1 structure migration first.'); }
            // All V1 objects must already exist; never migrate implicitly here.
            $schema = new \VonNeumannGame\Database\SchemaInitializer($pdo->getAttribute(\PDO::ATTR_DRIVER_NAME));
            $pdo->query('SELECT ' . implode(',', array_keys($schema->probeLootingTransferColumns())) . ' FROM sector_storage_transfers LIMIT 0');
            $pdo->query('SELECT * FROM player_probe_inspections LIMIT 0');
            $pdo->query('SELECT * FROM probe_looting_alert_deliveries LIMIT 0');
            if ($initialization->status() !== null) { throw new \RuntimeException('Activity was already initialized; refusing a second reset.'); }
        }
        if ($apply) {
            if (!$maintenance || $options['backup-dir'] === null || $options['universe-path'] === null) {
                throw new \RuntimeException('Apply requires --maintenance, --backup-dir and --universe-path.');
            }
            if (!is_dir($options['universe-path'])) { throw new \RuntimeException('Universe directory does not exist.'); }
            if (file_exists($options['backup-dir'])) { throw new \RuntimeException('Use a new backup directory for every attempt, including a partial migration resume.'); }
            (new WorldMaintenanceBackup($pdo, $options['universe-path']))->create($options['backup-dir']);
        }
        $result = $initializeActivity
            ? ($apply ? $initialization->initialize(gmdate('c')) : ['apply' => false, 'operation' => 'initialize all player activity once'])
            : $migration->run($apply);
        echo json_encode($result, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), "\n";
        return 0;
    }
}
