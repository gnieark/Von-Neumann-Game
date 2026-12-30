<?php

declare(strict_types=1);

use VonNeumannGame\AppFactory;

require_once __DIR__ . '/../vendor/autoload.php';

$options = [
    'retention-days' => 5,
    'failed-retention-days' => 30,
    'sector-effects-retention-days' => 30,
    'batch-size' => 1000,
];
$databaseConfig = null;
$dryRun = false;

foreach (array_slice($argv, 1) as $argument) {
    if (str_starts_with($argument, '--database-config=')) {
        $databaseConfig = substr($argument, strlen('--database-config='));
    } elseif ($argument === '--dry-run') {
        $dryRun = true;
    } elseif ($argument === '--help' || $argument === '-h') {
        echo "Usage: php scripts/purge-scheduled-events.php [--dry-run] [--database-config=PATH]\n";
        foreach ($options as $name => $default) {
            echo "    [--$name=$default]\n";
        }
        echo "Retention applies to done/cancelled events, failed events and applied sector effects respectively.\n"
            . "Keep unpublished work, sector creation receipts and mineable creation descriptors.\n";
        exit(0);
    } elseif (preg_match('/^--([a-z-]+)=(.*)$/D', $argument, $parts) && isset($options[$parts[1]])) {
        $name = $parts[1];
        $value = filter_var($parts[2], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($value === false || ($name === 'batch-size' && $value > 10000)) {
            fwrite(STDERR, "Invalid --$name. Use positive integers and a batch size of at most 10000.\n");
            exit(2);
        }
        $options[$name] = $value;
    } else {
        fwrite(STDERR, "Unknown argument: {$argument}\n");
        exit(2);
    }
}

$now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
$cutoff = static function (int $days) use ($now): string {
    if ($days > $now->diff(new DateTimeImmutable('0001-01-01 UTC'))->days) {
        fwrite(STDERR, "Retention exceeds the supported date range.\n");
        exit(2);
    }
    return $now->modify("-$days days")->format('c');
};
$terminalBefore = $cutoff($options['retention-days']);
$failedBefore = $cutoff($options['failed-retention-days']);
$effectsBefore = $cutoff($options['sector-effects-retention-days']);
$batchSize = $options['batch-size'];
$pdo = (new AppFactory(dirname(__DIR__)))->pdo($databaseConfig, initializeSchema: false);

// Walk each table in primary key order. Recheck the entire predicate at write time
// so a concurrent retry or a new task reference can protect a selected row.
$purge = static function (string $table, string $where, array $params, string $action) use ($pdo, $batchSize): int {
    $select = $pdo->prepare("SELECT id FROM $table WHERE id > ? AND ($where) ORDER BY id LIMIT $batchSize");
    $cursor = 0;
    $affected = 0;
    do {
        $select->execute([$cursor, ...$params]);
        $ids = $select->fetchAll(PDO::FETCH_COLUMN);
        if (!$ids) { break; }
        $cursor = (int) end($ids);
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $write = $pdo->prepare("$action WHERE id IN ($placeholders) AND ($where)");
        $write->execute([...$ids, ...$params]);
        $affected += $write->rowCount();
    } while (count($ids) === $batchSize);
    return $affected;
};

$eventsWhere = "((status IN ('done', 'cancelled') AND COALESCE(processed_at, updated_at) < ?)
        OR (status = 'failed' AND COALESCE(processed_at, updated_at) < ?))
    AND NOT EXISTS (SELECT 1 FROM mannies WHERE task_scheduled_event_id = scheduled_events.id)
    AND (entity_type <> 'sector_effect' OR NOT EXISTS (
        SELECT 1 FROM sector_effects WHERE id = scheduled_events.entity_id AND status <> 'applied'
    ))";
$eventParams = [$terminalBefore, $failedBefore];

// An applied creation still prevents regeneration if a published file disappears.
// createMineable() also needs the original add_object descriptor on replay.
$objectId = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
    ? 'CONVERT(sector_effects.object_id USING ascii) COLLATE ascii_bin'
    : 'sector_effects.object_id';
$effectsWhere = "status = 'applied' AND updated_at < ?
    AND NOT EXISTS (
        SELECT 1 FROM scheduled_events e
        WHERE e.entity_type = 'sector_effect' AND e.entity_id = sector_effects.id
          AND (e.status IN ('pending', 'running')
               OR (e.status = 'failed' AND COALESCE(e.processed_at, e.updated_at) >= ?))
    )";
$effectParams = [$effectsBefore, $failedBefore];
$deleteWhere = "$effectsWhere AND (effect_type IN ('patch_objects', 'consume_object')
    OR (effect_type = 'add_object' AND NOT EXISTS (
        SELECT 1 FROM mineable_object_identities m WHERE m.object_id = $objectId
    )))";
$compactWhere = "$effectsWhere AND effect_type = 'create_sector' AND payload_json <> '{}'";

$countEvents = $pdo->prepare("SELECT status, COUNT(*) FROM scheduled_events WHERE $eventsWhere GROUP BY status");
$countEvents->execute($eventParams);
$counts = $countEvents->fetchAll(PDO::FETCH_KEY_PAIR) + ['done' => 0, 'cancelled' => 0, 'failed' => 0];
$countEffects = static function (string $where) use ($pdo, $effectParams): int {
    $query = $pdo->prepare("SELECT COUNT(*) FROM sector_effects WHERE $where");
    $query->execute($effectParams);
    return (int) $query->fetchColumn();
};
$deletions = $countEffects($deleteWhere);
$compactions = $countEffects($compactWhere);
$mode = $dryRun ? ' (dry run)' : '';
printf("Scheduled events eligible before %s (failed before %s): %d (done=%d, failed=%d, cancelled=%d)%s\n",
    $terminalBefore, $failedBefore, array_sum($counts), $counts['done'], $counts['failed'], $counts['cancelled'], $mode);
printf("Sector effects eligible before %s: delete=%d compact_create_sector=%d%s\n",
    $effectsBefore, $deletions, $compactions, $mode);
if ($dryRun) { exit(0); }

printf("Purged scheduled events: %d\n", array_sum($counts)
    ? $purge('scheduled_events', $eventsWhere, $eventParams, 'DELETE FROM scheduled_events') : 0);
printf("Purged sector effects: %d\n", $deletions
    ? $purge('sector_effects', $deleteWhere, $effectParams, 'DELETE FROM sector_effects') : 0);
printf("Compacted sector creations: %d\n", $compactions
    ? $purge('sector_effects', $compactWhere, $effectParams, "UPDATE sector_effects SET payload_json = '{}'") : 0);
