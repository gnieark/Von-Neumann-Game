<?php

declare(strict_types=1);

use VonNeumannGame\Database\DatabaseConfig;
use VonNeumannGame\Database\DatabaseConnectionFactory;
use VonNeumannGame\Database\Migration\LogbookSharingMigration;

$root = dirname(__DIR__, 2);
require_once $root . '/vendor/autoload.php';

$path = $root . '/config/database.json';
$mode = null;
foreach (array_slice($argv, 1) as $argument) {
    if (str_starts_with($argument, '--database-config=')) {
        $path = substr($argument, strlen('--database-config='));
    } elseif (in_array($argument, ['--apply', '--dry-run'], true) && $mode === null) {
        $mode = $argument;
    } elseif ($argument === '--help' || $argument === '-h') {
        echo "Usage: php scripts/one-shot-scripts/migrate-logbook-sharing.php [--database-config=PATH] [--dry-run|--apply]\n";
        echo "Dry run by default. Existing pages stay private and suspension on contact loss starts enabled.\n";
        exit(0);
    } else {
        fwrite(STDERR, "Invalid or conflicting argument: $argument\n");
        exit(2);
    }
}

try {
    $config = DatabaseConfig::fromFile($path);
    if ($config->driver === 'sqlite') {
        $file = $config->path ?? '';
        if (!is_file(str_starts_with($file, '/') ? $file : "$root/$file")) {
            throw new RuntimeException('An existing SQLite database is required.');
        }
    }
    $pdo = (new DatabaseConnectionFactory($config, $root))->create();
    $apply = $mode === '--apply';
    $statements = (new LogbookSharingMigration($pdo))->run($apply);
    echo $apply ? "Applied" : "Dry run";
    echo $statements ? ":\n" . implode("\n", $statements) . "\n" : ": schema already up to date.\n";
} catch (Throwable $error) {
    fwrite(STDERR, 'Logbook sharing migration failed: ' . $error->getMessage() . "\n");
    exit(1);
}
