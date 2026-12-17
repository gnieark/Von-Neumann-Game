<?php

declare(strict_types=1);

use VonNeumannGame\AppFactory;
use VonNeumannGame\Sector\{SectorContentGenerator, SectorCoordinates, SectorFileRepository, SectorService};

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$usage = "Usage: php scripts/one-shot-scripts/create-reliquary-mission.php --source=X:Y:Z [--database-config=PATH --universe=PATH] [--dry-run | --apply --backup=NEW_FILE]\n";
$args = [];
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--help') { echo $usage; exit; }
    if (!preg_match('/^--(?:(apply|dry-run)|(source|database-config|universe|backup)=(.+))$/D', $arg, $match)) {
        fwrite(STDERR, $usage); exit(2);
    }
    $key = $match[1] ?: $match[2];
    if (isset($args[$key])) { fwrite(STDERR, $usage); exit(2); }
    $args[$key] = $match[3] ?? true;
}
if (!preg_match('/^-?\d+:-?\d+:-?\d+$/D', $args['source'] ?? '')
    || isset($args['apply'], $args['dry-run']) || isset($args['apply']) !== isset($args['backup'])
    || isset($args['database-config']) !== isset($args['universe'])) {
    fwrite(STDERR, $usage); exit(2);
}
try {
    $root = dirname(__DIR__, 2);
    $factory = new AppFactory($root);
    $config = $factory->appConfig();
    $source = SectorCoordinates::fromKey($args['source']);
    $pdo = $factory->pdo($args['database-config'] ?? null);
    $path = $args['universe'] ?? $config['universePath'];
    $files = new SectorFileRepository(str_starts_with($path, '/') ? $path : $root . '/' . $path);
    $sectors = new SectorService($files, new SectorContentGenerator($factory->universeConfig()), $config['worldSeed'], $pdo);
    $placement = $factory->reliquaryPlacement($pdo, $sectors, $files);
    $destination = $placement->place($source, $args['backup'] ?? null);
    echo (isset($args['apply']) ? 'Placed' : 'Preview'), ' ', $source->toKey(), ' -> ', $destination->toKey(), "\n";
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
