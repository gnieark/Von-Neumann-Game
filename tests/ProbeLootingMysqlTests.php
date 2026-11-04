<?php

declare(strict_types=1);
require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/Support/StorageTestPdo.php';
require __DIR__ . '/Support/ProbeLootingPersistenceTests.php';
require __DIR__ . '/Support/ProbeLootingAccessTests.php';
require __DIR__ . '/Support/ProbeLootingStorageTests.php';
require __DIR__ . '/Support/ProbeLootingTransferTests.php';
require __DIR__ . '/Support/StorageRetryTests.php';
$configPath = null;
foreach (array_slice($argv, 1) as $argument) {
    if (str_starts_with($argument, '--mysql-config=')) { $configPath = substr($argument, 15); }
    else { throw new InvalidArgumentException('Usage: --mysql-config=PATH'); }
}
$config = \VonNeumannGame\Database\DatabaseConfig::fromFile($configPath ?? __DIR__ . '/../config/database.json');
if ($config->driver !== 'mysql') { throw new RuntimeException('MariaDB configuration required.'); }
$connection = (new \VonNeumannGame\Database\DatabaseConnectionFactory($config, dirname(__DIR__)))->create();
$schema = new \VonNeumannGame\Database\SchemaInitializer('mysql');
$prefix = 'looting_test_' . bin2hex(random_bytes(5)) . '_';
$tables = [];
foreach ((new ReflectionMethod($schema, 'statements'))->invoke($schema) as $sql) {
    if (preg_match('/CREATE TABLE IF NOT EXISTS (\w+)/', $sql, $match)) { $tables[$match[1]] = $prefix . count($tables); }
}
$db = new StorageTestPdo($connection, $tables);
$count = 0;
try {
    $runProbeLootingPersistenceTests($db, static function (bool $ok, string $message) use (&$count): void {
        if (!$ok) { throw new RuntimeException($message); }
        $count++; echo 'PASS ' . $message . "\n";
    });
    $runProbeLootingAccessTests($db, static function (bool $ok, string $message) use (&$count): void {
        if (!$ok) { throw new RuntimeException($message); }
        $count++; echo 'PASS ' . $message . "\n";
    });
    $runProbeLootingStorageTests($db, static function (bool $ok, string $message) use (&$count): void {
        if (!$ok) { throw new RuntimeException($message); }
        $count++; echo 'PASS ' . $message . "\n";
    });
    $runProbeLootingTransferTests($db, static function (bool $ok, string $message) use (&$count): void {
        if (!$ok) { throw new RuntimeException($message); }
        $count++; echo 'PASS ' . $message . "\n";
    });
    $runStorageRetryTests($db, static function (bool $ok, string $message) use (&$count): void {
        if (!$ok) { throw new RuntimeException($message); }
        $count++; echo 'PASS ' . $message . "\n";
    }, $tables);
    echo "MariaDB: $count assertions passed\n";
} finally {
    $connection->exec('SET FOREIGN_KEY_CHECKS=0');
    foreach (array_reverse($tables) as $table) { $connection->exec('DROP TABLE IF EXISTS `' . $table . '`'); }
    $connection->exec('SET FOREIGN_KEY_CHECKS=1');
}
