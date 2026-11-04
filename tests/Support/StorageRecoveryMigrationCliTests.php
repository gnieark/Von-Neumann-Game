<?php

declare(strict_types=1);

(static function () use ($test, $tmp, $root): void {
    $base = $tmp.'/storage-recovery-migration'; mkdir($base,0700,true);
    $path = $base.'/test.sqlite';
    $db = new PDO('sqlite:'.$path, options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    (new \VonNeumannGame\Database\SchemaInitializer('sqlite'))->initialize($db);
    $db->exec('DROP TABLE manny_task_recoveries');
    file_put_contents($base.'/database.json',json_encode(['driver'=>'sqlite','path'=>$path],JSON_THROW_ON_ERROR));
    $run = static function (string $mode = '') use ($base,$root): array {
        $lines=[]; $status=0;
        exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg($root.'/scripts/one-shot-scripts/migrate-scheduler-storage-recovery.php')
            .' --database-config='.escapeshellarg($base.'/database.json').' '.$mode.' 2>&1',$lines,$status);
        return [$status,implode("\n",$lines)];
    };
    [$status,$text]=$run();
    $test->assertEquals(0,$status,'V6 recovery migration simulates by default');
    $test->assert(str_contains($text,'CREATE TABLE IF NOT EXISTS manny_task_recoveries'),'V6 simulation prints canonical DDL');
    $test->assertEquals(0,(int)$db->query("SELECT COUNT(*) FROM sqlite_master WHERE name='manny_task_recoveries'")->fetchColumn(),'V6 simulation never creates recovery table');
    foreach ([1,2] as $attempt) {
        [$status]=$run('--apply');
        $test->assertEquals(0,$status,'V6 explicit recovery migration is replayable '.$attempt);
    }
    $test->assertEquals(1,(int)$db->query("SELECT COUNT(*) FROM sqlite_master WHERE name='manny_task_recoveries'")->fetchColumn(),'V6 apply creates recovery table');
})();
