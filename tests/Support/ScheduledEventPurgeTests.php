<?php

declare(strict_types=1);

use VonNeumannGame\Database\DatabaseConfig;
use VonNeumannGame\Database\DatabaseConnectionFactory;
use VonNeumannGame\Repository\ScheduledEventRepository;

(static function () use ($root, $tmp, $test): void {
    $path = $tmp . '/purge.sqlite';
    $factory = new DatabaseConnectionFactory(new DatabaseConfig('sqlite', $path), $root);
    $db = $factory->create();
    $factory->initializeSchema($db);
    $config = $tmp . '/purge-database.json';
    file_put_contents($config, json_encode(['driver' => 'sqlite', 'path' => $path], JSON_THROW_ON_ERROR));
    $run = static function (string $options, int $expected = 0) use ($test, $root, $config): string {
        $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/scripts/purge-scheduled-events.php')
            . ' --database-config=' . escapeshellarg($config) . ' --batch-size=2 ' . $options;
        exec($command . ' 2>&1', $lines, $code);
        $test->assertEquals($expected, $code, 'purge exit status for ' . $options . ' ' . implode(' ', $lines));
        return implode("\n", $lines);
    };

    $ago = static fn(int $days): string => gmdate('c', time() - 86400 * $days);
    $events = new ScheduledEventRepository($db);
    $event = static function (string $status, int $days, ?int $effect = null) use ($events, $db, $ago): int {
        $id = $effect === null
            ? $events->schedule('test.purge', 'test', 1, $ago(90))->id
            : $events->schedule('sector.effect', 'sector_effect', $effect, $ago(90))->id;
        $db->prepare('UPDATE scheduled_events SET status=?, processed_at=?, updated_at=? WHERE id=?')
            ->execute([$status, in_array($status, ['done', 'failed'], true) ? $ago($days) : null, $ago($days), $id]);
        return $id;
    };
    $effect = static function (string $name, string $type, int $days, string $status = 'applied') use ($db, $ago): int {
        $db->prepare('INSERT INTO sector_effects(operation_id, sector_x, sector_y, sector_z, effect_type, object_id,
                payload_json, status, created_at, updated_at) VALUES (?,0,0,0,?,?,?,?,?,?)')
            ->execute([$name, $type, $name, '{"test":true}', $status, $ago(90), $ago($days)]);
        return (int) $db->lastInsertId();
    };
    $payload = static function (int $id) use ($db): string|false {
        return $db->query("SELECT payload_json FROM sector_effects WHERE id=$id")->fetchColumn();
    };

    $done = $event('done', 6);
    $cancelled = $event('cancelled', 6);
    $failed = $event('failed', 31);
    $recent = $event('done', 4);
    $diagnostic = $event('failed', 29);
    $pending = $event('pending', 90);
    $running = $event('running', 90);
    $linked = $event('failed', 90);
    $db->prepare("INSERT INTO mannies(uid, name, location_type, task_scheduled_event_id, created_at, updated_at)
        VALUES ('test-purge', 'Test', 'sector', ?, ?, ?)")->execute([$linked, $ago(90), $ago(90)]);

    $patch = $effect('patch', 'patch_objects', 31);
    $consumed = $effect('consumed', 'consume_object', 31);
    $added = $effect('added', 'add_object', 31);
    $creation = $effect('creation', 'create_sector', 31);
    $mineable = $effect('rock', 'add_object', 31);
    $db->exec("INSERT INTO mineable_object_identities(object_id) VALUES ('rock')");
    $newPatch = $effect('new-patch', 'patch_objects', 29);
    $newCreation = $effect('new-creation', 'create_sector', 29);
    $unpublished = $effect('unpublished', 'patch_objects', 90, 'pending');
    $unresolved = $event('failed', 90, $unpublished);
    $publishing = $effect('publishing', 'patch_objects', 90);
    $event('running', 90, $publishing);

    foreach (['--retention-days=0', '--failed-retention-days=-1', '--sector-effects-retention-days=2x', '--batch-size=10001'] as $invalid) {
        $run($invalid, 2);
    }
    $preview = $run('--dry-run');
    $test->assert(str_contains($preview, 'done=1, failed=1, cancelled=1'), 'purge preview counts each eligible status');
    $test->assert(str_contains($preview, 'delete=3 compact_create_sector=1'), 'purge preview distinguishes sector deletions and compactions');
    $test->assertEquals(10, (int) $db->query('SELECT COUNT(*) FROM scheduled_events')->fetchColumn(), 'preview keeps all scheduler rows');
    $test->assertEquals(9, (int) $db->query('SELECT COUNT(*) FROM sector_effects')->fetchColumn(), 'preview keeps all sector effects');
    $test->assertEquals('{"test":true}', $payload($creation), 'preview keeps sector snapshots');

    $output = $run('');
    $test->assert(str_contains($output, 'Purged scheduled events: 3'), 'scheduler purge spans batches');
    $test->assert(str_contains($output, 'Purged sector effects: 3'), 'sector purge spans batches');
    foreach ([$done, $cancelled, $failed] as $id) {
        $test->assertEquals(null, $events->findById($id), "expired terminal event $id removed");
    }
    foreach ([$recent, $diagnostic, $pending, $running, $linked, $unresolved] as $id) {
        $test->assert($events->findById($id) !== null, "recent, active or referenced event $id retained");
    }
    foreach ([$patch, $consumed, $added] as $id) {
        $test->assertEquals(false, $payload($id), "expired applied effect $id removed");
    }
    $test->assertEquals('{}', $payload($creation), 'creation receipt survives without its snapshot');
    foreach ([$newPatch, $newCreation, $mineable, $unpublished, $publishing] as $id) {
        $test->assertEquals('{"test":true}', $payload($id), "recent, active or replayable effect $id preserved");
    }
    $test->assert(str_contains($run(''), 'delete=0 compact_create_sector=0'), 'repeat purge skips compacted receipts');
    $run('--retention-days=3 --failed-retention-days=28 --sector-effects-retention-days=40');
    $test->assertEquals(null, $events->findById($recent), 'custom terminal retention');
    $test->assertEquals(null, $events->findById($diagnostic), 'custom failed retention');
    $test->assertEquals('{"test":true}', $payload($newPatch), 'sector retention independent of scheduler');
    $run('--sector-effects-retention-days=28');
    $test->assertEquals(false, $payload($newPatch), 'sector purge runs without eligible events');
    $test->assertEquals('{}', $payload($newCreation), 'custom creation snapshot retention');
})();
