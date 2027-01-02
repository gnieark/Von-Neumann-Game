<?php

declare(strict_types=1);

use VonNeumannGame\Domain\ProbeStatus;
use VonNeumannGame\Repository\NeumannProbeRepository;
use VonNeumannGame\Repository\PlayerRepository;
use VonNeumannGame\Repository\ProbeLogbookRepository;
use VonNeumannGame\Repository\ProbeMovementRepository;
use VonNeumannGame\Sector\SectorContent;
use VonNeumannGame\Sector\SectorFileRepository;

require_once __DIR__ . '/LogbookSharingFixture.php';

(static function () use ($test, $openApiDocument): void {
    $schemas = $openApiDocument['components']['schemas'];
    foreach ([$schemas['ScutNetwork']['properties']['probes']['items'], $schemas['SectorProbePresence']] as $schema) {
        $test->assert(in_array('hasPublicLogbook', $schema['required'], true), 'the logbook indicator is required on every presence');
        $test->assertEquals('boolean', $schema['properties']['hasPublicLogbook']['type'], 'the logbook indicator is boolean');
    }
})();

(static function () use ($test, $tmp): void {
    [$api, $db, $ships, $headers, $scut] = LogbookSharingFixture::api("$tmp/logbook-visibility");
    $pages = new ProbeLogbookRepository($db);
    $players = new PlayerRepository($db);
    $probes = new NeumannProbeRepository($db);
    $alice = $ships['Alice'];
    $bob = $ships['Bob'];
    $drone = $ships['drone'];
    $center = $drone->currentSector;
    (new SectorFileRepository("$tmp/logbook-visibility/universe"))->save(new SectorContent($bob->currentSector));
    $networkA = $scut->networksCoveringSector($alice->currentSector)[0]->id;
    $networkB = $scut->networksCoveringSector($bob->currentSector)[0]->id;
    $pages->create($alice->id, 'Main', 'On A', true);
    $pages->create($bob->id, 'Bob', 'On B', true);
    $pages->create($drone->id, 'Draft', 'Never advertised');

    $check = static function (bool $expected, string $case) use ($test, $api, $headers, $scut, $probes, $bob, $drone): void {
        $network = $scut->networksCoveringSector($bob->currentSector)[0]->id;
        $rows = iterator_to_array($probes->coveredWithLogbookVisibility($network, $bob->playerId));
        $test->assertEquals(array_column($probes->findCoveredByScutNetworkId($network), 'id'), array_column($rows, 'id'), "$case preserves SCUT membership and order");
        $flags = array_column($rows, 'hasPublicLogbook', 'id');
        $test->assertEquals(count($rows), count($flags), "$case has no duplicate probes");
        $read = $api->handle('GET', "/api/probe/$drone->id/logbook-pages?limit=1", $headers['Bob']);
        $test->assertEquals($expected, $read->status === 200 && $read->body['pages'] !== [], "$case third-party GET");
        $test->assertEquals($expected, $flags[$drone->id], "$case SCUT visibility");
        foreach (['/api/probe', "/api/probe/$bob->id"] as $path) {
            $response = $api->handle('GET', "$path/scut-network/$network", $headers['Bob']);
            $test->assertEquals(200, $response->status, "$case $path SCUT");
            $listed = $response->body['network']['probes'];
            $test->assertEquals(array_column($rows, 'id'), array_column($listed, 'id'), "$case $path SCUT membership");
            $test->assertEquals($flags, array_column($listed, 'hasPublicLogbook', 'id'), "$case $path SCUT flags");
            if ($drone->currentSector->equals($bob->currentSector)) {
                $scan = $api->handle('GET', "$path/sector", $headers['Bob']);
                $test->assertEquals(200, $scan->status, "$case $path sector");
                $test->assertEquals([$drone->id => $expected], array_column($scan->body['sector']['probes'], 'hasPublicLogbook', 'id'), "$case $path local flags");
            }
        }
        if ($drone->currentSector->equals($bob->currentSector)) {
            $test->assertEquals($expected, $probes->localLogbookVisibility($bob->currentSector, $bob->playerId)[$drone->id], "$case local visibility");
        }
    };
    $check(false, 'private only');
    $first = $pages->create($drone->id, 'First', 'Hello', true);
    $check(true, 'control via A, reading via B');
    $test->assertEquals([$bob->id, $drone->id], array_column(iterator_to_array($probes->coveredWithLogbookVisibility($networkB, $bob->playerId)), 'id'), 'default probe outside B stays off the list');
    $read = $api->handle('GET', "/api/probe/$bob->id/logbook-pages?readerProbeId=$drone->id", $headers['Alice']);
    $test->assertEquals([200, true], [$read->status, $read->body['pages'] !== []], 'drone reading in the reverse direction');
    $test->assertEquals(true, iterator_to_array($probes->coveredWithLogbookVisibility($networkB, $bob->playerId))[0]['hasPublicLogbook'], 'public default probe on B');
    $test->assertEquals(403, $api->handle('GET', "/api/probe/scut-network/$networkB", $headers['Alice'])->status, 'default reader cannot borrow B from its drone');
    $view = $api->handle('GET', "/api/probe/$drone->id/scut-network/$networkB", $headers['Alice']);
    $test->assertEquals([
        'id' => $bob->id, 'name' => $bob->name, 'sector' => ['relative' => ['x' => 32, 'y' => 0, 'z' => 0]],
        'hasPublicLogbook' => true,
    ], $view->body['network']['probes'][0], 'controlled reader drone sees Bob with relative coordinates and no journal metadata');
    $scut->turnOnRelay($scut->createOffRelay($center->add(10, 0, 0))->id);
    $check(true, 'overlapping relays on B');
    $db->prepare("UPDATE scut_relays SET status = 'off' WHERE network_id = ?")->execute([$networkA]);
    $check(false, 'inactive control relay despite residual coverage');
    $test->assertEquals([], iterator_to_array($probes->coveredWithLogbookVisibility($networkA, $bob->playerId)), 'an inactive relay cannot advertise its old coverage');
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
    $test->assertEquals([], iterator_to_array($probes->coveredWithLogbookVisibility($merged === $networkA ? $networkB : $networkA, $bob->playerId)), 'absorbed network is empty');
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
    (new SectorFileRepository("$tmp/logbook-incoming-visibility/universe"))->save(new SectorContent($target));
    $now = new DateTimeImmutable();
    (new ProbeMovementRepository($db))->create($drone->id, $drone->currentSector, $target, 16, [
        'startedAt' => $now->modify('-4 minutes'), 'preparationEndsAt' => $now->modify('-3 minutes'),
        'accelerationEndsAt' => $now->modify('-2 minutes'), 'cruiseEndsAt' => $now->modify('-1 minute'),
        'decelerationEndsAt' => $now->modify('+1 minute'), 'arrivalAt' => $now->modify('+1 minute'),
    ], 0);
    (new ProbeLogbookRepository($db))->create($drone->id, 'Incoming', 'Hello', true);
    $read = $api->handle('GET', "/api/probe/$drone->id/logbook-pages", $headers['Bob']);
    $test->assertEquals([200, true], [$read->status, $read->body['pages'] !== []], 'incoming author can still communicate via B');
    $test->assertEquals(true, $probes->localLogbookVisibility($target, $ships['Bob']->playerId)[$drone->id], 'incoming local candidate uses B for reading and A for control');
    $scan = $api->handle('GET', '/api/probe/sector', $headers['Bob']);
    $test->assertEquals(true, $scan->body['sector']['probes'][0]['hasPublicLogbook'], 'incoming author is readable via its actual network');
})();

(static function () use ($test, $tmp): void {
    [$api, $db, $ships, $headers] = LogbookSharingFixture::api("$tmp/logbook-local-visibility");
    $probes = new NeumannProbeRepository($db);
    $sector = $ships['David']->currentSector;
    (new SectorFileRepository("$tmp/logbook-local-visibility/universe"))->save(new SectorContent($sector));
    $author = $probes->createForPlayer($ships['Chloe']->playerId, 'Local drone', $sector);
    (new ProbeLogbookRepository($db))->create($author->id, 'Local', 'Hello', true);
    $local = $probes->localLogbookVisibility($sector, $ships['David']->playerId);
    $test->assertEquals([$ships['Chloe']->id => false, $ships['David']->id => false, $author->id => true], $local, 'local control and reading without any relay');
    $read = $api->handle('GET', "/api/probe/$author->id/logbook-pages", $headers['David']);
    $test->assertEquals($local[$author->id], $read->status === 200 && $read->body['pages'] !== [], 'local visibility matches third-party GET');
    foreach (['/api/probe/sector', "/api/probe/{$ships['David']->id}/sector"] as $path) {
        $scan = $api->handle('GET', $path, $headers['David']);
        $test->assertEquals(200, $scan->status, "$path no relay required");
        $test->assertEquals([$ships['Chloe']->id => false, $author->id => true],
            array_column($scan->body['sector']['probes'], 'hasPublicLogbook', 'id'), "$path includes both presences without self");
        $test->assertEquals(['id' => $author->id, 'name' => $author->name, 'status' => 'idle', 'moving' => false,
            'owned' => false, 'hasPublicLogbook' => true], $scan->body['sector']['probes'][1], "$path exposes only presence data");
    }
})();

(static function () use ($test, $tmp): void {
    [$api, $db, $ships, $headers, $scut] = LogbookSharingFixture::api("$tmp/logbook-reader-control");
    $probes = new NeumannProbeRepository($db);
    $pages = new ProbeLogbookRepository($db);
    $reader = $ships['drone'];
    $home = $ships['Alice'];
    $bob = $ships['Bob'];
    $network = $scut->networksCoveringSector($bob->currentSector)[0]->id;
    $remote = $probes->createForPlayer($home->playerId, 'Remote', $bob->currentSector);
    $probes->setSuspendLogbookSharingOnContactLoss($remote->id, false);
    $pages->create($remote->id, 'Remote', 'Hello', true);
    $path = "/api/probe/$reader->id";
    $view = $api->handle('GET', "$path/scut-network/$network", $headers['Alice']);
    $test->assertEquals(false, array_column($view->body['network']['probes'], 'hasPublicLogbook', 'id')[$remote->id],
        'a second reader drone cannot give its owner access to an uncontrolled drone');
    $view = $api->handle('GET', "/api/probe/scut-network/$network", $headers['Bob']);
    $test->assertEquals(true, array_column($view->body['network']['probes'], 'hasPublicLogbook', 'id')[$remote->id],
        'an independent third party can read when suspension is disabled');

    $bob->currentSector = $reader->currentSector;
    $probes->save($bob);
    (new SectorFileRepository("$tmp/logbook-reader-control/universe"))->save(new SectorContent($reader->currentSector));
    $pages->create($bob->id, 'Public', 'Hello', true);
    foreach ([ProbeStatus::Idle, ProbeStatus::TrappedByBlackHole] as $status) {
        $home->status = $status;
        $probes->save($home);
        $expected = $status === ProbeStatus::Idle;
        $read = $api->handle('GET', "/api/probe/$bob->id/logbook-pages?readerProbeId=$reader->id", $headers['Alice']);
        $test->assertEquals($expected, $read->status === 200 && $read->body['pages'] !== [], 'selected reader requires an operational default');
        foreach (['sector' => 'sector', 'network' => "scut-network/$network"] as $key => $endpoint) {
            $view = $api->handle('GET', "$path/$endpoint", $headers['Alice']);
            $test->assertEquals(200, $view->status, "$endpoint retains the existing observable list");
            $test->assertEquals($expected, array_column($view->body[$key]['probes'], 'hasPublicLogbook', 'id')[$bob->id],
                "$endpoint matches access from the selected reader");
        }
    }
})();
