<?php

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

try {
    exit(\VonNeumannGame\Database\Migration\ProbeLootingMaintenanceCommand::run(
        array_slice($argv, 1), dirname(__DIR__, 2), false,
    ));
} catch (Throwable $error) {
    fwrite(STDERR, $error instanceof PDOException ? "SQL maintenance failed; inspect prerequisites and resume explicitly.\n" : $error->getMessage() . "\n");
    exit(1);
}
