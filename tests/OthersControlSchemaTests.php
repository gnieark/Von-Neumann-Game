<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/Database/SchemaInitializer.php';

use VonNeumannGame\Database\SchemaInitializer;

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
foreach ((new SchemaInitializer('sqlite'))->othersControlStatements() as $statement) {
    $pdo->exec($statement);
}
$tables = $pdo->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN);
foreach (['metadata', 'secrets', 'directives', 'fleet_state', 'commands', 'rate_budgets', 'rate_waiters'] as $name) {
    if (!in_array($name, $tables, true)) {
        throw new RuntimeException('Missing Others control table: ' . $name);
    }
}
if ((int) $pdo->query('PRAGMA user_version')->fetchColumn() !== 1 || in_array('players', $tables, true)) {
    throw new RuntimeException('Invalid or mixed game/manager schema.');
}
try {
    (new SchemaInitializer('mysql'))->othersControlStatements();
    throw new RuntimeException('MySQL registry must be rejected.');
} catch (LogicException) {
}
echo "Others control schema: OK\n";
