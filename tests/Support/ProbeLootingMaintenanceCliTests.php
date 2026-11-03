<?php

declare(strict_types=1);

(static function () use ($test, $tmp, $root): void {
    $base = $tmp . '/looting-maintenance';
    mkdir($base . '/universe/sectors', 0700, true);
    $path = $base . '/test.sqlite';
    $db = new PDO('sqlite:' . $path, options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    (new \VonNeumannGame\Database\SchemaInitializer('sqlite'))->initialize($db);
    $db->exec("INSERT INTO players(id,username,created_at,updated_at) VALUES(1,'cli-v1','old','old')");
    file_put_contents($base . '/database.json', json_encode(['driver' => 'sqlite', 'path' => $path], JSON_THROW_ON_ERROR));
    $run = static function (string $script, string $options = '') use ($base, $root): array {
        $lines = []; $status = 0;
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/scripts/one-shot-scripts/' . $script . '.php')
            . ' --database-config=' . escapeshellarg($base . '/database.json') . ' ' . $options . ' 2>&1', $lines, $status);
        return [$status, implode("\n", $lines)];
    };
    [$status] = $run('initialize-probe-looting-activity');
    $test->assertEquals(0, $status, 'launch CLI simulates by default');
    $test->assertEquals(null, $db->query('SELECT last_game_action_at FROM players WHERE id=1')->fetchColumn(), 'launch simulation preserves NULL activity');
    $test->assertEquals(0, (int) $db->query('SELECT COUNT(*) FROM probe_looting_activity_initialization')->fetchColumn(), 'simulation writes no launch marker');
    [$status] = $run('initialize-probe-looting-activity', '--apply');
    $test->assertEquals(1, $status, 'launch application requires maintenance and backup');
    $options = '--apply --maintenance --universe-path=' . escapeshellarg($base . '/universe') . ' --backup-dir=' . escapeshellarg($base . '/backup-structure');
    [$status] = $run('migrate-probe-looting', $options);
    $test->assertEquals(0, $status, 'structure CLI applies with backup');
    $test->assert(is_file($base . '/backup-structure/backup.json'), 'structure backup is durable');
    $test->assertEquals(null, $db->query('SELECT last_game_action_at FROM players WHERE id=1')->fetchColumn(), 'structure CLI never initializes activity');
    [$status] = $run('initialize-probe-looting-activity', str_replace('backup-structure', 'backup-launch', $options));
    $test->assertEquals(0, $status, 'launch CLI applies with separate backup');
    $backup = json_decode(file_get_contents($base . '/backup-launch/backup.json'), true, 512, JSON_THROW_ON_ERROR);
    $players = $backup['tables']['players'];
    $rows = file($base . '/backup-launch/' . $players['name'], FILE_IGNORE_NEW_LINES);
    $saved = unserialize(base64_decode($rows[0]), ['allowed_classes' => false]);
    $test->assertEquals(null, $saved[array_search('last_game_action_at', $players['columns'], true)], 'launch backup captures the pre-reset date');
    $date = $db->query('SELECT last_game_action_at FROM players WHERE id=1')->fetchColumn();
    $test->assert(is_string($date) && abs(time() - strtotime($date)) <= 5, 'launch CLI uses current UTC');
    [$status] = $run('initialize-probe-looting-activity', str_replace('backup-structure', 'backup-again', $options));
    $test->assertEquals(1, $status, 'launch CLI refuses a second reset');
    $test->assert(!is_dir($base . '/backup-again'), 'second reset is refused before backup and mutations');
    $test->assertEquals($date, $db->query('SELECT last_game_action_at FROM players WHERE id=1')->fetchColumn(), 'second launch leaves activity unchanged');
})();
