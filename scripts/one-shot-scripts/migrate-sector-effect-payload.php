<?php

declare(strict_types=1);

use VonNeumannGame\AppFactory;
use VonNeumannGame\Database\SchemaInitializer;

require_once __DIR__ . '/../../vendor/autoload.php';

$usage = "Usage: php scripts/one-shot-scripts/migrate-sector-effect-payload.php [--database-config=PATH] [--dry-run|--apply] [--requeue-events=ID,ID,...]\n"
    . "Widen sector_effects.payload_json on MySQL/MariaDB. The ALTER may block writers.\n"
    . "Optional replay only resets explicitly listed failed asteroid crossings, after the schema change.\n";
$path = 'config/database.json';
$apply = false;
$ids = [];
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--help') { echo $usage; exit(0); }
    if ($arg === '--apply') { $apply = true; }
    elseif ($arg === '--dry-run') { $apply = false; }
    elseif (str_starts_with($arg, '--database-config=')) { $path = substr($arg, 18); }
    elseif (preg_match('/^--requeue-events=([1-9]\d*(?:,[1-9]\d*)*)$/D', $arg, $match)) {
        $ids = explode(',', $match[1]);
    } else { fwrite(STDERR, $usage); exit(2); }
}

$pdo = (new AppFactory(dirname(__DIR__, 2)))->pdo($path);
if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
    if ($ids !== []) { throw new RuntimeException('MySQL overflow recovery requires MySQL.'); }
    echo "SQLite TEXT already supports large payloads.\n";
    exit(0);
}

$column = $pdo->query("SELECT DATA_TYPE FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='sector_effects' AND COLUMN_NAME='payload_json'")->fetchColumn();
if (!in_array($column, ['text', 'longtext'], true)) {
    throw new RuntimeException('Missing or unexpected sector_effects.payload_json definition.');
}
printf("%s sector_effects.payload_json %s -> longtext\n", $apply ? 'Apply' : 'Dry run', $column);
if ($apply && $column === 'text') {
    $definition = (new SchemaInitializer('mysql'))->sectorEffectPayloadColumn();
    $pdo->exec('SET SESSION lock_wait_timeout = 30');
    $pdo->exec("ALTER TABLE sector_effects MODIFY COLUMN payload_json $definition");
}

if ($ids === []) { exit(0); }

// DDL commits implicitly. Validate and requeue the entire requested batch in its own transaction.
$placeholders = implode(',', array_fill(0, count($ids), '?'));
$select = $pdo->prepare("SELECT e.id, e.entity_id, e.payload_json, t.sectors_crossed
    FROM scheduled_events e JOIN asteroid_trajectories t ON t.id=e.entity_id
    JOIN mineable_object_stocks m ON m.object_id=CONVERT(t.asteroid_id USING ascii) COLLATE ascii_bin
    LEFT JOIN scheduled_events active ON active.entity_type=e.entity_type AND active.entity_id=e.entity_id
        AND active.status IN ('pending','running')
    WHERE e.id IN ($placeholders) AND e.type='asteroid.trajectory.phase'
      AND e.entity_type='asteroid_trajectory' AND e.status='failed'
      AND e.last_error=? AND e.run_at=t.next_transition_at
      AND t.mode='sector_transfer' AND t.status='crossing_sector'
      AND active.id IS NULL
    ORDER BY e.id" . ($apply ? ' FOR UPDATE' : ''));
$pdo->beginTransaction();
try {
    $select->execute([...$ids, "SQLSTATE[22001]: String data, right truncated: 1406 Data too long for column 'payload_json' at row 1"]);
    $events = $select->fetchAll();
    if (count($events) !== count($ids) || count(array_unique(array_column($events, 'entity_id'))) !== count($ids)) {
        throw new RuntimeException('Missing, duplicate, active or ineligible crossing. No events requeued.');
    }
    foreach ($events as $event) {
        $payload = json_decode($event['payload_json'], true, 512, JSON_THROW_ON_ERROR);
        if (($payload['trajectoryId'] ?? null) !== (int) $event['entity_id']
            || ($payload['expectedStatus'] ?? null) !== 'crossing_sector'
            || ($payload['expectedSectorsCrossed'] ?? null) !== (int) $event['sectors_crossed']) {
            throw new RuntimeException("Stale crossing event {$event['id']}.");
        }
    }
    if ($apply) {
        $update = $pdo->prepare("UPDATE scheduled_events SET status='pending', attempts=0,
            locked_at=NULL, locked_by=NULL, processed_at=NULL, last_error=NULL,
            conflict_count=0, conflict_started_at=NULL, conflict_alerted_at=NULL, updated_at=?
            WHERE id IN ($placeholders) AND status='failed'");
        $update->execute([gmdate('c'), ...$ids]);
        if ($update->rowCount() !== count($ids)) { throw new RuntimeException('Concurrent event change.'); }
    }
    $pdo->commit();
    printf("%d asteroid crossings %s.\n", count($events), $apply ? 'requeued' : 'eligible');
} catch (Throwable $error) {
    if ($pdo->inTransaction()) { $pdo->rollBack(); }
    throw $error;
}
