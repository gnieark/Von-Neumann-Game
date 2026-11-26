<?php

declare(strict_types=1);

use VonNeumannGame\AppFactory;

require_once __DIR__ . '/../../vendor/autoload.php';

$databaseConfig = null;
$apply = false;
foreach (array_slice($argv, 1) as $argument) {
    if (str_starts_with($argument, '--database-config=')) {
        $databaseConfig = substr($argument, strlen('--database-config='));
    } elseif ($argument === '--apply') {
        $apply = true;
    } elseif ($argument === '--dry-run') {
        $apply = false;
    } elseif ($argument === '--help' || $argument === '-h') {
        echo "Usage: php scripts/one-shot-scripts/migrate-message-expected-answers.php [--database-config=PATH] [--apply|--dry-run]\n";
        echo "Dry run by default. Existing messages receive an empty list of choices.\n";
        exit(0);
    } else {
        fwrite(STDERR, "Unknown argument: {$argument}\n");
        exit(2);
    }
}

try {
    $pdo = (new AppFactory(dirname(__DIR__, 2)))->pdo($databaseConfig, initializeSchema: false);
    $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    if (!in_array($driver, ['sqlite', 'mysql'], true)) {
        throw new RuntimeException("Unsupported database driver: {$driver}");
    }
    $columns = $driver === 'sqlite'
        ? array_column($pdo->query('PRAGMA table_info(probe_messages)')->fetchAll(PDO::FETCH_ASSOC), 'name')
        : array_column($pdo->query('SHOW COLUMNS FROM probe_messages')->fetchAll(PDO::FETCH_ASSOC), 'Field');
    if ($columns === []) {
        throw new RuntimeException('The probe_messages table must exist before this migration.');
    }
    if (in_array('expected_answers', $columns, true)) {
        echo "probe_messages.expected_answers already exists; existing choices are unchanged.\n";
        exit(0);
    }
    if (!$apply) {
        echo "Dry run: add probe_messages.expected_answers; existing messages will have [].\n";
        exit(0);
    }

    $column = (new \VonNeumannGame\Database\SchemaInitializer($driver))->messageExpectedAnswersColumn();
    $pdo->exec("ALTER TABLE probe_messages ADD COLUMN expected_answers {$column}");
    echo "Added probe_messages.expected_answers; existing messages have an empty list of choices.\n";
} catch (Throwable $error) {
    fwrite(STDERR, 'Message form migration failed: ' . $error->getMessage() . "\n");
    exit(1);
}
