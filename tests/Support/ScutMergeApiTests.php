<?php

declare(strict_types=1);

use VonNeumannGame\AppFactory;
use VonNeumannGame\Domain\ProbeItem;
use VonNeumannGame\Repository\{MannyRepository, NeumannProbeRepository, PlayerRepository, ProbeDamageWarningRepository, ProbeItemRepository, ScheduledEventRepository, ScutNetworkRepository, ScutRelayRepository, StorageContainerRepository};
use VonNeumannGame\Sector\{SectorContent, SectorCoordinates, SectorFileRepository, Star};
use VonNeumannGame\Service\{MannyActionException, ProbeStorageService, ScutNetworkService};

(static function () use ($test, $tmp): void {
    $root = $tmp . '/scut-merge';
    mkdir($root . '/config', 0700, true);
    foreach (['app' => ['universePath' => 'universe'], 'redis' => ['rateLimit' => ['enabled' => false]],
        'gameplay' => [], 'universe' => [], 'database' => ['driver' => 'sqlite', 'path' => 'game.sqlite']] as $file => $config) {
        file_put_contents("$root/config/$file.json", json_encode($config, JSON_THROW_ON_ERROR));
    }
    $factory = new AppFactory($root);
    $pdo = $factory->pdo(initializeSchema: true);
    $probes = new NeumannProbeRepository($pdo);
    $players = new PlayerRepository($pdo);
    $warnings = new ProbeDamageWarningRepository($pdo);
    $scut = new ScutNetworkService(new ScutRelayRepository($pdo), new ScutNetworkRepository($pdo), $probes, $warnings);
    $mannies = new MannyRepository($pdo, scheduledEvents: new ScheduledEventRepository($pdo));
    $storage = new ProbeStorageService(new StorageContainerRepository($pdo), new ProbeItemRepository($pdo), $mannies, $probes);
    $api = $factory->apiKernel($pdo);
    $fr = $factory->apiKernel($pdo, 'fr');
    $auth = $factory->authService($pdo);
    $center = new SectorCoordinates(12004, 4006, 12);
    $at = static fn(int $x, int $y): SectorCoordinates => $center->add($x, $y, 0);
    $activate = static fn(int $x, int $y, string $name) => $scut->turnOnRelay($scut->createOffRelay($at($x, $y))->id, $name);
    $headers = $ships = [];
    foreach ([
        'private-login' => ['Alice', -8, 12], 'Bob' => [null, 8, 12], 'Claire' => [' ', 8, -8],
        'Dana' => [null, 8, 8], 'Overlap' => [null, 0, 0], 'NewCoverage' => [null, -8, -8],
        'Outside' => [null, 50, 0], 'System' => [null, 8, 8], 'Solo' => [null, 92, 0],
        'Jules' => [null, 208, 0], 'Marc' => [null, 192, 0], 'Lina' => [null, 192, 0],
    ] as $login => [$display, $x, $y]) {
        $player = $players->createPlayer($login, $display, homeSector: $at($x, $y));
        $ship = $probes->createForPlayer($player->id, 'Private probe ' . $login, $at($x, $y));
        $storage->initializeProbeStorage($ship);
        $ships[$login] = $ship;
        $headers[$login] = ['Authorization' => 'Bearer ' . $auth->createSessionForPlayer($player)['token']];
    }
    $pdo->prepare("INSERT INTO system_accounts (role_name, player_id) VALUES ('others_missions', ?)")->execute([$ships['System']->playerId]);
    $secondary = $probes->createForPlayer($ships['Outside']->playerId, 'Secondary', $at(8, 8));
    $secondAlice = $probes->createForPlayer($ships['private-login']->playerId, 'Secondary Alice', $at(8, -8));
    $unread = static fn(string $name) => $api->handle('GET', '/api/probe/alerts?status=unread', $headers[$name])->body['alerts'];
    $activate(-8, 8, 'Alpha');
    $beta = $activate(8, 8, 'Beta');
    $activate(8, -8, 'Gamma');
    $activate(14, 8, 'Extension');
    // Alice and Bob already communicate through a fourth network outside the merger.
    $external = $activate(0, 20, 'External');
    $test->assertEquals([], $unread('Dana'), 'SCUT creation and extension do not send alerts');

    $owner = $ships['Overlap'];
    (new SectorFileRepository($root . '/universe'))->save(new SectorContent($center, [
        new Star('merge-star', null, 'G', 1.0, 5778, 1.0, 1.0),
    ]));
    $mannies->ensureDefaultsForProbe($owner);
    $actor = $mannies->findByProbeId($owner->id)[0];
    $storage->addItem($owner, ProbeItem::TYPE_INTEGRATED_CIRCUIT, ProbeItem::INTEGRATED_CIRCUIT_NAME, 0.001);
    $bridge = $scut->createOffRelay($center, $owner->id);
    $order = $api->handle('POST', "/api/probe/mannies/{$actor->uid}/turn-on-relay", $headers['Overlap'], json_encode(['relayId' => $bridge->id]));
    $test->assertEquals(202, $order->status, 'Manny accepts the bridge activation');
    $test->assertEquals([], $unread('Overlap'), 'No merge notification before completion');
    $actor = $mannies->findById($actor->id);
    $actor->taskEndsAt = gmdate('c', time() - 5);
    $mannies->save($actor);
    $pdo->prepare('UPDATE scheduled_events SET run_at=? WHERE id=?')->execute([$actor->taskEndsAt, $actor->taskScheduledEventId]);
    $scheduler = $factory->schedulerService($pdo);
    $test->assertEquals(1, $scheduler->processDueEvents()['processed'], 'Scheduler completes bridge activation');
    $scheduler->processDueEvents();
    $test->assertEquals($beta->networkId, $scut->relayById($bridge->id)->networkId, 'Largest SCUT network survives');
    $test->assertEquals(5, count($scut->relaySummariesForNetwork($beta->networkId)), 'Merged SCUT network includes all participating relays');
    $test->assertEquals('External', $scut->networkSummaryById($external->networkId)->name, 'External network remains independent');
    $pdo->exec("UPDATE players SET display_name = 'Later name' WHERE username = 'private-login'");
    $intro = 'SCUT networks Alpha, Gamma have been merged into Beta.';
    foreach ([
        'private-login' => ['Claire', 'Dana'], 'Bob' => ['Claire'], 'Claire' => ['Alice', 'Bob', 'Dana'],
        'Dana' => ['Alice', 'Claire'], 'Overlap' => [],
    ] as $login => $names) {
        $alerts = $unread($login);
        $test->assertEquals(1, count($alerts), "One SCUT merge alert for $login");
        $alert = $alerts[0];
        $test->assertEquals('scut_network_merged', $alert['type'], 'SCUT merger alert type');
        $test->assertEquals('scut_merge', $alert['phase'], 'SCUT merger alert phase');
        $suffix = count($names) === 1 ? 'New SCUT contact' : 'New SCUT contacts (' . count($names) . ')';
        $expected = $intro . ($names ? "\n\n" . $suffix . "\n" . implode(', ', $names) : '');
        $test->assertEquals($expected, $alert['message'], "Only new public names at activation for $login");
        $test->assertEquals(['relative' => ['x' => 0, 'y' => 0, 'z' => 0]], $alert['sector'], 'Only the recipient sector is reported');
        $test->assertEquals(['id', 'type', 'status', 'message', 'illustrationImageUrl', 'phase', 'scheduledAt', 'sector', 'createdAt', 'updatedAt', 'readAt', 'resolvedAt'],
            array_keys($alert), 'No contact metadata on SCUT alerts');
    }
    foreach ([$ships['NewCoverage'], $ships['Outside'], $secondary, $secondAlice, $ships['System']] as $excluded) {
        $test->assertEquals([], $warnings->findByProbeId($excluded->id), 'No SCUT alert for ' . $excluded->name);
    }
    $id = $unread('Dana')[0]['id'];
    $read = $fr->handle('PATCH', "/api/probe/{$ships['Dana']->id}/alerts/$id", $headers['Dana']);
    $test->assertEquals("Les réseaux SCUT Alpha, Gamma ont été intégrés au réseau Beta.\n\nNouveaux contacts SCUT (2)\nAlice, Claire",
        $read->body['alert']['message'], 'SCUT merge alert localized on acknowledgement');
    $test->assertEquals([], $unread('Dana'), 'SCUT merge read status persists');

    $first = $activate(92, 0, 'Twin');
    $second = $activate(108, 0, 'Twin');
    $relay = $scut->createOffRelay($at(100, 0));
    $pdo->exec("CREATE TRIGGER reject_merge BEFORE INSERT ON probe_damage_warnings
        WHEN NEW.type = 'scut_network_merged' BEGIN SELECT RAISE(ABORT, 'alert rejected'); END");
    $test->assertThrows(fn() => $scut->turnOnRelay($relay->id), 'Alert write failure aborts activation');
    $test->assert(!$scut->relayById($relay->id)->isOn() && $scut->networkSummaryById($second->networkId) !== null,
        'Failed merge keeps both networks and inactive bridge');
    $pdo->exec('DROP TRIGGER reject_merge');
    $scut->turnOnRelay($relay->id);
    try {
        $scut->turnOnRelay($relay->id);
        $test->assert(false, 'Repeated bridge activation must fail');
    } catch (MannyActionException $error) {
        $test->assertEquals('scut_relay_already_on', $error->errorCode, 'Repeated activation refused');
    }
    $test->assertEquals(["SCUT network Twin #{$second->networkId} has been merged into Twin #{$first->networkId}."],
        array_column($unread('Solo'), 'message'), 'Identical network names are distinct and empty networks add no contacts');

    $activate(192, 0, 'North');
    $activate(208, 0, 'South');
    $activate(200, 0, 'Bridge');
    $intro = 'SCUT network South has been merged into North.';
    $test->assertEquals([$intro . "\n\nNew SCUT contacts (2)\nLina, Marc"], array_column($unread('Jules'), 'message'),
        'The absorbed network receives the dominant network players in alphabetical order');
    foreach (['Lina', 'Marc'] as $login) {
        $test->assertEquals([$intro . "\n\nNew SCUT contact\nJules"], array_column($unread($login), 'message'),
            'The dominant network receives only the absorbed network players');
    }
})();
