<?php

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use VonNeumannGame\Database\{DatabaseConfig, DatabaseConnectionFactory, SchemaInitializer};

$usage = "Usage: php scripts/one-shot-scripts/migrate-scheduler-storage-recovery.php --database-config=PATH [--dry-run|--apply]\nStop API writers and workers and back up the database before applying. Dry run opens no connection.\n";
$path = null;
$apply = false;
foreach (array_slice($argv, 1) as $argument) {
    if (str_starts_with($argument, '--database-config=') && $path === null) { $path = substr($argument, 18); }
    elseif ($argument === '--apply') { $apply = true; }
    elseif ($argument === '--dry-run') { $apply = false; }
    elseif ($argument === '--help') { echo $usage; exit(0); }
    else { fwrite(STDERR, $usage); exit(2); }
}
if ($path === null || $path === '') { fwrite(STDERR, $usage); exit(2); }
try {
    $config = DatabaseConfig::fromFile($path);
    $statements = (new SchemaInitializer($config->driver))->schedulerStorageRecoveryStatements();
    if (!$apply) {
        echo "Dry run; no connection opened. Only the recovery table is added; existing tasks and reservations are preserved.\n";
        foreach ($statements as $sql) { echo $sql . ";\n"; }
        exit(0);
    }
    $pdo = (new DatabaseConnectionFactory($config, dirname(__DIR__, 2)))->create();
    foreach ($statements as $sql) { $pdo->exec($sql); }
    echo "Storage recovery table initialized. No tasks requeued, no activity, stocks or sectors modified.\n";
} catch (Throwable $error) {
    fwrite(STDERR, $error instanceof PDOException ? "Storage recovery migration failed.\n" : $error->getMessage() . "\n");
    exit(1);
}
