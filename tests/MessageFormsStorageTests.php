<?php

declare(strict_types=1);

use VonNeumannGame\Database\DatabaseConfig;
use VonNeumannGame\Database\DatabaseConnectionFactory;
use VonNeumannGame\Database\SchemaInitializer;
use VonNeumannGame\Repository\ProbeMessageRepository;
use VonNeumannGame\Sector\SectorCoordinates;

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/Support/StorageTestPdo.php';

$directory = sys_get_temp_dir() . '/vng-message-forms-' . bin2hex(random_bytes(6));
mkdir($directory, 0700);
$config = new DatabaseConfig('sqlite', path: $directory . '/messages.sqlite');
foreach (array_slice($argv, 1) as $arg) {
    if (!str_starts_with($arg, '--mysql-config=')) { throw new InvalidArgumentException('Expected --mysql-config=PATH'); }
    $config = DatabaseConfig::fromFile(substr($arg, 15));
}
$prefix = 'message_test_' . bin2hex(random_bytes(5)) . '_';
$tables = ['probe_messages' => $prefix . 'messages', 'neumann_probes' => $prefix . 'probes'];
$factory = new DatabaseConnectionFactory($config, dirname(__DIR__));
$connect = static function () use ($factory, $tables): PDO {
    $pdo = $factory->create();
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') { $pdo->exec('PRAGMA busy_timeout=5000'); }
    return new StorageTestPdo($pdo, $tables);
};
$assert = static function (bool $condition, string $message): void {
    if (!$condition) { throw new RuntimeException($message); }
    echo "PASS {$message}\n";
};
$db = $connect();
try {
    $db->exec('CREATE TABLE neumann_probes (id INTEGER PRIMARY KEY)');
    $db->exec('INSERT INTO neumann_probes (id) VALUES (1), (2)');
    $statements = (new ReflectionMethod(SchemaInitializer::class, 'statements'))->invoke(new SchemaInitializer($config->driver));
    foreach ($statements as $sql) {
        if (str_contains($sql, 'CREATE TABLE IF NOT EXISTS probe_messages (')) {
            // Rehearse the additive migration on a table containing an old message.
            $oldSql = preg_replace('/^.*expected_answers.*\n/m', '', $sql);
            $db->exec($oldSql);
            break;
        }
    }
    $db->exec("INSERT INTO probe_messages (sender_type,sender_id,sender_probe_id,recipient_type,recipient_id,recipient_probe_id,sector_x,sector_y,sector_z,body,status,created_at,updated_at)
        VALUES ('probe','1',1,'probe','2',2,0,0,0,'Old message','unread','2026-01-01','2026-01-01')");
    $column = (new SchemaInitializer($config->driver))->messageExpectedAnswersColumn();
    $db->exec('ALTER TABLE probe_messages ADD COLUMN expected_answers ' . $column);
    $assert($db->query('SELECT expected_answers FROM probe_messages')->fetchColumn() === '[]', 'migration initializes old messages to []');
    $repo = new ProbeMessageRepository($db);
    $source = $repo->createForEndpoints('probe', '1', null, 1, 'probe', '2', null, 2, new SectorCoordinates(0, 0, 0), 'Question', [['value' => 'yes', 'label' => 'Oui']]);
    $id = $source->id;
    // Both processes read the same open form before either claims it.
    unset($repo, $db);
    $children = [];
    for ($i = 0; $i < 2; $i++) {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        $pid = pcntl_fork();
        if ($pid === -1) { throw new RuntimeException('Fork failed'); }
        if ($pid === 0) {
            fclose($pair[0]);
            try {
                $childDb = $connect();
                $childRepo = new ProbeMessageRepository($childDb);
                $staleSource = $childRepo->findById($id);
                fwrite($pair[1], "ready\n");
                fgets($pair[1]);
                $result = $childRepo->replyToExpectedAnswers($staleSource, function () use ($childRepo, $id) {
                    usleep(100000);
                    return $childRepo->create(2, 1, new SectorCoordinates(0, 0, 0), "inreplyTomessageId {$id}:\nOui");
                });
                fwrite($pair[1], $result === null ? "conflict\n" : "created\n");
                exit(0);
            } catch (Throwable $error) {
                fwrite($pair[1], 'ERROR ' . $error->getMessage() . "\n");
                exit(1);
            }
        }
        fclose($pair[1]);
        stream_set_timeout($pair[0], 20);
        $children[] = [$pid, $pair[0]];
    }
    foreach ($children as [$pid, $pipe]) { $assert(trim((string) fgets($pipe)) === 'ready', 'worker read open form'); }
    foreach ($children as [$pid, $pipe]) { fwrite($pipe, "go\n"); }
    $outcomes = [];
    foreach ($children as [$pid, $pipe]) {
        $outcomes[] = trim((string) fgets($pipe));
        fclose($pipe);
        pcntl_waitpid($pid, $status);
        $assert(pcntl_wexitstatus($status) === 0, 'worker completed');
    }
    sort($outcomes);
    $assert($outcomes === ['conflict', 'created'], 'concurrent replies have exactly one winner');
    $db = $connect();
    $repo = new ProbeMessageRepository($db);
    $assert($repo->findById($id)->expectedAnswers === [], 'winner closes form');
    $assert((int) $db->query('SELECT COUNT(*) FROM probe_messages WHERE sender_probe_id=2')->fetchColumn() === 1, 'exactly one response persisted');
} finally {
    $db = $connect();
    $db->exec('DROP TABLE IF EXISTS probe_messages');
    $db->exec('DROP TABLE IF EXISTS neumann_probes');
    unset($db);
    foreach (glob($directory . '/*') as $file) { unlink($file); }
    rmdir($directory);
}
