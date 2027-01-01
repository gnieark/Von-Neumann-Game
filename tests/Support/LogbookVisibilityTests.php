<?php

declare(strict_types=1);

use VonNeumannGame\Domain\ProbeStatus;
use VonNeumannGame\Repository\NeumannProbeRepository;
use VonNeumannGame\Repository\PlayerRepository;
use VonNeumannGame\Repository\ProbeLogbookRepository;
use VonNeumannGame\Repository\ProbeMovementRepository;

require_once __DIR__ . '/LogbookSharingFixture.php';

(static function () use ($test, $tmp): void {
    [$api, $db, $ships, $headers, $scut] = LogbookSharingFixture::api("$tmp/logbook-visibility");
    $pages = new ProbeLogbookRepository($db);
    $players = new PlayerRepository($db);
    $probes = new NeumannProbeRepository($db);
    $alice = $ships['Alice'];
    $bob = $ships['Bob'];
    $drone = $ships['drone'];
    $center = $drone->currentSector;
    $networkA = $scut->networksCoveringSector($alice->currentSector)[0]->id;
    $networkB = $scut->networksCoveringSector($bob->currentSector)[0]->id;
    $pages->create($alice->id, 'Main', 'On A', true);
    $pages->create($bob->id, 'Bob', 'On B', true);
    $pages->create($drone->id, 'Draft', 'Never advertised');

    $check = static function (bool $expected, string $case) use ($test, $api, $headers, $scut, $probes, $bob, $drone): void {
        $network = $scut->networksCoveringSector($bob->currentSector)[0]->id;
        $rows = $probes->findCoveredWithLogbookVisibility($network);
        $test->assertEquals(array_column($probes->findCoveredByScutNetworkId($network), 'id'), array_column($rows, 'id'), "$case preserves SCUT membership and order");
        $flags = array_column($rows, 'hasPublicLogbook', 'id');
        $test->assertEquals(count($rows), count($flags), "$case has no duplicate probes");
        $read = $api->handle('GET', "/api/probe/$drone->id/logbook-pages?limit=1", $headers['Bob']);
        $test->assertEquals($expected, $read->status === 200 && $read->body['pages'] !== [], "$case third-party GET");
        $test->assertEquals($expected, $flags[$drone->id], "$case SCUT visibility");
        if ($drone->currentSector->equals($bob->currentSector)) {
            $test->assertEquals($expected, $probes->localLogbookVisibility($bob->currentSector)[$drone->id], "$case local visibility");
        }
    };
    $check(false, 'private only');
    $first = $pages->create($drone->id, 'First', 'Hello', true);
    $check(true, 'control via A, reading via B');
    $test->assertEquals([$bob->id, $drone->id], array_column($probes->findCoveredWithLogbookVisibility($networkB), 'id'), 'default probe outside B stays off the list');
    $read = $api->handle('GET', "/api/probe/$bob->id/logbook-pages?readerProbeId=$drone->id", $headers['Alice']);
    $test->assertEquals([200, true], [$read->status, $read->body['pages'] !== []], 'drone reading in the reverse direction');
    $test->assertEquals(true, $probes->findCoveredWithLogbookVisibility($networkB)[0]['hasPublicLogbook'], 'public default probe on B');
    $scut->turnOnRelay($scut->createOffRelay($center->add(10, 0, 0))->id);
    $check(true, 'overlapping relays on B');
    $db->prepare("UPDATE scut_relays SET status = 'off' WHERE network_id = ?")->execute([$networkA]);
    $check(false, 'inactive control relay despite residual coverage');
    $test->assertEquals([], $probes->findCoveredWithLogbookVisibility($networkA), 'an inactive relay cannot advertise its old coverage');
    $db->prepare("UPDATE scut_relays SET status = 'on' WHERE network_id = ?")->execute([$networkA]);
    foreach ([$alice, $drone] as $ship) {
        foreach ([ProbeStatus::Dead, ProbeStatus::TrappedByBlackHole] as $status) {
            $ship->status = $status;
            $probes->save($ship);
            $check(false, "$ship->name " . $status->value);
        }
        $ship->status = ProbeStatus::Idle;
        $probes->save($ship);
    }
    $drone->currentSector = $bob->currentSector;
    $probes->save($drone);
    $check(false, 'lost control, local reader');
    $players->setDefaultProbe($alice->playerId, $drone->id);
    $check(true, 'drone promoted to default');
    $players->setDefaultProbe($alice->playerId, $bob->id);
    $check(false, 'invalid foreign default');
    $db->prepare('UPDATE players SET default_probe_id = NULL WHERE id = ?')->execute([$alice->playerId]);
    $check(false, 'missing default');
    $players->setDefaultProbe($alice->playerId, $alice->id);
    $probes->setSuspendLogbookSharingOnContactLoss($drone->id, false);
    $check(true, 'suspension disabled');
    $probes->setSuspendLogbookSharingOnContactLoss($drone->id, true);
    $check(false, 'suspension restored');
    $scut->turnOnRelay($scut->createOffRelay($center)->id);
    $check(true, 'merged network restores control');
    $merged = $scut->networksCoveringSector($bob->currentSector)[0]->id;
    $test->assertEquals([], $probes->findCoveredWithLogbookVisibility($merged === $networkA ? $networkB : $networkA), 'absorbed network is empty');
    $second = $pages->create($drone->id, 'Second', 'Hello', true);
    $pages->delete($first);
    $check(true, 'one public page remains');
    $pages->update($second, public: false);
    $check(false, 'last public page withdrawn');
})();

(static function () use ($test, $tmp): void {
    [$api, $db, $ships, $headers] = LogbookSharingFixture::api("$tmp/logbook-incoming-visibility");
    $probes = new NeumannProbeRepository($db);
    $drone = $ships['drone'];
    $target = $ships['Bob']->currentSector;
    $now = new DateTimeImmutable();
    (new ProbeMovementRepository($db))->create($drone->id, $drone->currentSector, $target, 16, [
        'startedAt' => $now->modify('-4 minutes'), 'preparationEndsAt' => $now->modify('-3 minutes'),
        'accelerationEndsAt' => $now->modify('-2 minutes'), 'cruiseEndsAt' => $now->modify('-1 minute'),
        'decelerationEndsAt' => $now->modify('+1 minute'), 'arrivalAt' => $now->modify('+1 minute'),
    ], 0);
    (new ProbeLogbookRepository($db))->create($drone->id, 'Incoming', 'Hello', true);
    $read = $api->handle('GET', "/api/probe/$drone->id/logbook-pages", $headers['Bob']);
    $test->assertEquals([200, true], [$read->status, $read->body['pages'] !== []], 'incoming author can still communicate via B');
    $test->assertEquals(true, $probes->localLogbookVisibility($target)[$drone->id], 'incoming local candidate uses B for reading and A for control');
})();

(static function () use ($test, $tmp): void {
    [$api, $db, $ships, $headers] = LogbookSharingFixture::api("$tmp/logbook-local-visibility");
    $probes = new NeumannProbeRepository($db);
    $sector = $ships['David']->currentSector;
    $author = $probes->createForPlayer($ships['Chloe']->playerId, 'Local drone', $sector);
    (new ProbeLogbookRepository($db))->create($author->id, 'Local', 'Hello', true);
    $local = $probes->localLogbookVisibility($sector);
    $test->assertEquals([$ships['Chloe']->id => false, $ships['David']->id => false, $author->id => true], $local, 'local control and reading without any relay');
    $read = $api->handle('GET', "/api/probe/$author->id/logbook-pages", $headers['David']);
    $test->assertEquals($local[$author->id], $read->status === 200 && $read->body['pages'] !== [], 'local visibility matches third-party GET');
})();
