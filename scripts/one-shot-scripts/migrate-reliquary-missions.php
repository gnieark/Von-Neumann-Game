<?php

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use VonNeumannGame\Database\{DatabaseConfig, DatabaseConnectionFactory, SchemaInitializer};

$usage = "Usage: php scripts/one-shot-scripts/migrate-reliquary-missions.php --database-config=PATH [--dry-run|--apply]\nCreates the five tables before deploying the game and its workers. Dry run opens no connection.\n";
$path = null;
$apply = null;
foreach (array_slice($argv, 1) as $argument) {
    if (str_starts_with($argument, '--database-config=') && $path === null) { $path = substr($argument, 18); }
    elseif ($argument === '--apply' && $apply === null) { $apply = true; }
    elseif ($argument === '--dry-run' && $apply === null) { $apply = false; }
    elseif ($argument === '--help') { echo $usage; exit(0); }
    else { fwrite(STDERR, $usage); exit(2); }
}
if ($path === null || $path === '') { fwrite(STDERR, $usage); exit(2); }
try {
    $config = DatabaseConfig::fromFile($path);
    $statements = (new SchemaInitializer($config->driver))->reliquaryStatements();
    if (!$apply) {
        echo "Dry run; no connection opened. Only the five Reliquary tables are added.\n";
        foreach ($statements as $sql) { echo $sql . ";\n"; }
        exit(0);
    }
    $pdo = (new DatabaseConnectionFactory($config, dirname(__DIR__, 2)))->create();
    foreach ($statements as $sql) { $pdo->exec($sql); }
    echo "Reliquary tables initialized. No sectors modified.\n";
} catch (Throwable $error) {
    fwrite(STDERR, $error instanceof PDOException ? "Reliquary migration failed.\n" : $error->getMessage() . "\n");
    exit(1);
}
