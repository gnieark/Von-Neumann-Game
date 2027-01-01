<?php

declare(strict_types=1);

use VonNeumannGame\Database\DatabaseConfig;
use VonNeumannGame\Database\DatabaseConnectionFactory;
use VonNeumannGame\Database\Migration\LogbookSharingMigration;
use VonNeumannGame\Database\SchemaInitializer;
use VonNeumannGame\Repository\NeumannProbeRepository;
use VonNeumannGame\Repository\ProbeLogbookRepository;

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/Support/StorageTestPdo.php';
require __DIR__ . '/Support/LogbookSharingFixture.php';

if ($argc === 1) {
    $connection = new PDO('sqlite::memory:', options: [PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $connection->exec('PRAGMA foreign_keys=ON');
} elseif ($argc === 2 && str_starts_with($argv[1], '--mysql-config=')) {
    $config = DatabaseConfig::fromFile(substr($argv[1], 15));
    if ($config->driver !== 'mysql') {
        throw new InvalidArgumentException('Expected a MariaDB configuration.');
    }
    $connection = (new DatabaseConnectionFactory($config, dirname(__DIR__)))->create();
} else {
    throw new InvalidArgumentException('Usage: php tests/LogbookSharingStorageTests.php [--mysql-config=PATH]');
}

$count = 0;
$assert = static function (bool $ok, string $message) use (&$count): void {
    if (!$ok) {
        throw new RuntimeException($message);
    }
    ++$count;
    echo "PASS $message\n";
};

foreach ([false, true] as $legacy) {
    LogbookSharingFixture::withSchema($connection, $legacy, static function (StorageTestPdo $db) use ($legacy, $assert): void {
        echo $legacy ? "Populated pre-migration schema\n" : "Fresh schema\n";
        LogbookSharingFixture::seed($db);
        $migration = new LogbookSharingMigration($db);
        $before = LogbookSharingFixture::snapshot($db);
        $plan = $migration->run(false);
        $assert(count($plan) === ($legacy ? 3 : 0), 'simulation identifies exactly the missing columns and index');
        $assert(LogbookSharingFixture::snapshot($db) === $before && $migration->run(false) === $plan, 'simulation changes neither schema nor data');
        $assert($migration->run(true) === $plan && $migration->run(false) === [], 'application completes the canonical schema');
        if ($legacy) {
            foreach ($before[0] as &$probe) {
                $probe['suspend_logbook_sharing_on_contact_loss'] = 1;
            }
            unset($probe);
            foreach ($before[1] as &$page) {
                $page['public'] = 0;
            }
            unset($page);
        }
        $assert(LogbookSharingFixture::snapshot($db) === $before, 'IDs, order, dates, text and probe data are preserved');
        $mysql = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $indexes = $db->query($mysql ? 'SHOW INDEX FROM probe_logbook_pages' : 'PRAGMA index_list(probe_logbook_pages)')->fetchAll();
        $assert(in_array('idx_probe_logbook_pages_probe_order', array_column($indexes, $mysql ? 'Key_name' : 'name'), true), 'owner index remains available');

        $probes = new NeumannProbeRepository($db);
        $pages = new ProbeLogbookRepository($db);
        $drone = $probes->findById(20);
        $assert($drone->suspendLogbookSharingOnContactLoss && $probes->findByPlayerId(1)->suspendLogbookSharingOnContactLoss, 'both probes start with suspension enabled');
        $assert($probes->createForPlayer(1, 'Fresh')->suspendLogbookSharingOnContactLoss, 'new probe starts with suspension enabled');
        $assert($pages->countByProbe(20, true) === 0 && $pages->countByProbe(10, true) === 0, 'all old pages are private');
        $assert(!$pages->create(10, 'Private', 'Hidden')->public, 'new page defaults to private');
        $assert($pages->create(10, 'Public', 'Other journal', true)->public, 'repository supports explicit publication on creation');
        $stale = $pages->findByIdForProbe(31, 20);
        $pages->update($stale, public: true);
        $pages->update($pages->findByIdForProbe(12, 20), public: true);
        $probes->setSuspendLogbookSharingOnContactLoss(20, false);
        $chosen = LogbookSharingFixture::snapshot($db);
        $assert($migration->run(true) === [] && LogbookSharingFixture::snapshot($db) === $chosen, 'second application preserves publication and disabled suspension');
        $db->exec($mysql
            ? 'DROP INDEX ' . SchemaInitializer::LOGBOOK_PUBLIC_INDEX . ' ON probe_logbook_pages'
            : 'DROP INDEX ' . SchemaInitializer::LOGBOOK_PUBLIC_INDEX);
        $assert(count($migration->run(true)) === 1 && $migration->run(false) === [] && LogbookSharingFixture::snapshot($db) === $chosen, 'resuming with just the index missing preserves choices');

        $owner = $pages->listByProbe(20);
        $assert(array_column($owner, 'id') === [45, 31, 39, 12] && $pages->countByProbe(20) === 4, 'owner order and count include all pages');
        $assert(!property_exists($owner[0], 'content') && array_column($owner, 'public') === [false, true, false, true], 'summaries contain visibility and no body');
        $db->metrics->reset();
        $public = $pages->listByProbe(20, 1, 1, true);
        $assert(array_column($public, 'id') === [12] && $pages->countByProbe(20, true) === 2 && $db->metrics->queries === 2, 'filter precedes pagination and one matching count');
        $assert($public[0]->sortOrder === 2 && $pages->findByIdForProbe(12, 20, true)->sortOrder === 2
            && $pages->findByIdForProbe(12, 20)->sortOrder === 5, 'public ranks ignore private gaps without changing owner order');
        $pages->update($pages->findByIdForProbe(39, 20), public: true);
        $assert(array_column($pages->listByProbe(20, publicOnly: true), 'sortOrder', 'id') === [31 => 1, 39 => 2, 12 => 3]
            && $pages->findByIdForProbe(39, 20, true)->sortOrder === 2 && $pages->findByIdForProbe(12, 20, true)->sortOrder === 3,
            'detail ranks break ties by creation date then page ID');
        $pages->update($pages->findByIdForProbe(39, 20), public: false);
        $assert($pages->findByIdForProbe(31, 20, true)?->content === '<b>Étoile</b>', 'detail retains literal HTML');
        $assert($pages->findByIdForProbe(39, 20, true) === null && $pages->findByIdForProbe(31, 10, true) === null, 'filtered detail excludes private pages and other probes');

        $pages->update($stale, content: 'New text');
        $edited = $pages->update($stale, title: 'New title');
        $assert($edited->public && $edited->content === 'New text', 'stale title and content edits leave omitted fields intact');
        $hidden = $pages->update($stale, public: false);
        $assert(!$hidden->public && $hidden->content === 'New text' && $hidden->title === 'New title', 'explicit withdrawal preserves current text');
        $drone->velocityC = 0.1;
        $probes->save($drone);
        $probes->rename(20, 'Renamed');
        $saved = $probes->findById(20);
        $assert(!$saved->suspendLogbookSharingOnContactLoss && $saved->name === 'Renamed' && $saved->velocityC === 0.1, 'stale movement and rename preserve disabled suspension');
    });
}
echo $connection->getAttribute(PDO::ATTR_SERVER_VERSION) . " — $count assertions passed\n";
