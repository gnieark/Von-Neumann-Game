<?php

declare(strict_types=1);

use VonNeumannGame\AppFactory;
use VonNeumannGame\Database\SchemaInitializer;
use VonNeumannGame\Domain\{ProbeItem, ProbeStatus};
use VonNeumannGame\Repository\{MannyRepository, NeumannProbeRepository, PlayerRepository, ProbeDamageWarningRepository, ProbeItemRepository, ProbeMessageRepository, ProbeReinstantiationRepository, ReliquaryRepository, ScheduledEventRepository, StorageContainerRepository, VisitedSectorRepository};
use VonNeumannGame\Sector\{SectorContent, SectorContentGenerator, SectorCoordinates, SectorDriftingItem, SectorFileRepository, SectorGrid, SectorService};
use VonNeumannGame\Service\{ProbeReinstantiationService, ProbeStorageService, ReliquaryService};

require_once __DIR__ . '/ProbeLootingTransferFixture.php';

(function () use ($test, $tmp): void {
    $root = $tmp . '/reliquary';
    mkdir($root . '/config', 0700, true);
    foreach (['app' => ['worldSeed' => 'reliquary', 'universePath' => 'universe'],
        'redis' => ['rateLimit' => ['enabled' => false]], 'gameplay' => ['manny' => ['cargoCapacity' => 0.05]],
        'universe' => [], 'database' => ['driver' => 'sqlite', 'path' => 'game.sqlite']] as $file => $config) {
        file_put_contents("$root/config/$file.json", json_encode($config, JSON_THROW_ON_ERROR));
    }
    $factory = new AppFactory($root);
    $pdo = $factory->pdo(initializeSchema: true);
    foreach ((new SchemaInitializer('sqlite'))->reliquaryStatements() as $sql) { $pdo->exec($sql); }
    $files = new SectorFileRepository($root . '/universe');
    $sectors = new SectorService($files, new SectorContentGenerator(), 'reliquary', $pdo);
    $source = new SectorCoordinates(12004, 4006, 12);
    $files->save(new SectorContent($source));
    $placement = $factory->reliquaryPlacement($pdo, $sectors, $files);
    $target = $placement->place($source);
    $test->assertEquals(25, (new SectorGrid())->getDistance($source, $target), 'Reliquary starts searching at radius 25');
    $test->assert(!$files->exists($target), 'preview does not generate sectors');
    $files->save(new SectorContent($target, [SectorDriftingItem::reliquary('itm_' . bin2hex(random_bytes(12)), 0.05)]));
    $candidate = $placement->place($source);
    $files->save(new SectorContent($candidate));
    $rock = $sectors->createMineable($candidate, 'replace-rock', new \VonNeumannGame\Sector\Asteroid(
        'relic-rock', null, 'metals', ['metals'], 'small', 0.000001, 0.001));
    $original = file_get_contents($files->getPath($candidate));
    $destination = $placement->place($source, "$root/backup.json");
    $test->assert($destination->equals($candidate), 'natural sector can be replaced');
    $backup = json_decode(file_get_contents("$root/backup.json"), true, flags: JSON_THROW_ON_ERROR);
    $test->assertEquals($original, $backup['sectors'][$candidate->toKey()], 'backup keeps previous file');
    $test->assert(isset($backup['mineableStocks'][$rock->getId()]), 'backup includes removed stock');
    $test->assertEquals(null, $sectors->mineableStocks()->find($rock->getId())['version'], 'obsolete stock removed');
    $test->assert(!$destination->equals($target) && count($files->load($target)->getObjects()) === 1, 'placement preserves occupied destinations');
    $test->assertEquals(2, count($files->load($destination)->getObjects()), 'sister world has exactly a star and one planet');
    $test->assert($placement->place($source, "$root/backup.json")->equals($destination), 'repeated placement reuses the same pair');
    $planet = $files->load($source)->getObjects()[0];
    $probes = new NeumannProbeRepository($pdo);
    $players = new PlayerRepository($pdo);
    $messages = new ProbeMessageRepository($pdo);
    $alerts = new ProbeDamageWarningRepository($pdo);
    $items = new ProbeItemRepository($pdo);
    $mannies = new MannyRepository($pdo, scheduledEvents: new ScheduledEventRepository($pdo));
    $storage = new ProbeStorageService(new StorageContainerRepository($pdo), $items, $mannies, $probes);
    $loss = new ProbeReinstantiationService(new ProbeReinstantiationRepository($pdo), $players, $probes, $mannies,
        new VisitedSectorRepository($pdo), $storage, $sectors, $alerts);
    $delivery = new ReliquaryService(new ReliquaryRepository($pdo), $messages, $players, $alerts, $sectors, []);
    $auth = $factory->authService($pdo);
    $api = $factory->apiKernel($pdo, 'fr');
    $headers = $ships = $users = [];
    foreach (['Alice', 'Bob', 'Chloe', 'Dan'] as $i => $name) {
        $users[$i] = $players->createPlayer($name, null, homeSector: $source->add(4 + 2 * $i, 0, 0));
        $ships[$i] = $probes->createForPlayer($users[$i]->id, $name, $source);
        $mannies->ensureDefaultsForProbe($ships[$i]);
        $storage->initializeProbeStorage($ships[$i]);
        $headers[$i] = ['Authorization' => 'Bearer ' . $auth->createSessionForPlayer($users[$i])['token']];
    }
    // A fully visited inner shell excludes every candidate at 25, but allows candidates at 26.
    $otherSource = $source->add(200, 0, 0);
    $files->save(new SectorContent($otherSource));
    $pdo->beginTransaction();
    $visit = $pdo->prepare("INSERT INTO visited_sectors(player_id,probe_id,sector_x,sector_y,sector_z,first_visited_at,last_visited_at,visit_count)
        VALUES(?,?,?,?,?,?,?,1)");
    foreach (\VonNeumannGame\Service\ReliquaryPlacement::shell($otherSource, 23) as $cell) {
        $visit->execute([$users[1]->id, $ships[1]->id, ...array_values($cell->toArray()), gmdate('c'), gmdate('c')]);
    }
    $test->assertEquals(26, (new SectorGrid())->getDistance($otherSource, $placement->place($otherSource)), 'two sectors from a visit is forbidden, three is allowed');
    $pdo->rollBack();
    $reply = fn(int $i, int $id, string $answer) => $api->handle('POST', "/api/probe/{$ships[$i]->id}/messages/$id/reply-to-expected-answers",
        $headers[$i], json_encode(compact('answer')))->status;
    $missions = fn(int $i) => $api->handle('GET', '/api/probe/missions', $headers[$i])->body['missions'];
    $incoming = fn(int $i) => $messages->receivedByProbe($ships[$i]->id);
    $sector = fn(int $i) => $api->handle('GET', '/api/probe/sector', $headers[$i]);
    foreach ([0, 1, 2] as $i) {
        $test->assertEquals(200, $sector($i)->status, 'Reliquary source can be observed');
        $sector($i);
        $test->assertEquals(1, count($incoming($i)), 'one offer per player on repeated reads');
    }
    $offer = $api->handle('GET', '/api/probe/messages', $headers[0])->body['messages'][0];
    $test->assertEquals(['Oui', 'Non', 'Plus tard'], array_column($offer['expectedAnswers'], 'label'), 'localized choices');
    $test->assertEquals(201, $reply(0, $offer['id'], 'later'), 'report decision');
    $sector(0);
    $test->assertEquals(1, count($incoming(0)), 'refresh never reopens a deferred offer');
    (new VisitedSectorRepository($pdo))->markVisited($users[0], $ships[0], $source);
    $timeline = array_fill_keys(['startedAt','preparationEndsAt','accelerationEndsAt','cruiseEndsAt','decelerationEndsAt','arrivalAt'],
        new DateTimeImmutable('-10 seconds'));
    $movement = (new \VonNeumannGame\Repository\ProbeMovementRepository($pdo))->create(
        $ships[0]->id, $source->add(1, 1, 0), $source, 1, $timeline, 0);
    (new ScheduledEventRepository($pdo))->schedule(\VonNeumannGame\Service\SchedulerService::PROBE_MOVEMENT_PHASE,
        'probe_movement', $movement->id, $movement->arrivalAt, ['probeId' => $ships[0]->id, 'phase' => 'arrived']);
    $factory->schedulerService($pdo)->processDueEvents();
    $test->assertEquals(2, count($incoming(0)), 'real return reopens offer');
    $test->assertEquals(201, $reply(1, $incoming(1)[0]->id, 'decline'), 'decline delivery');
    $delivery->contact($ships[1], $planet, 44);
    $test->assertEquals(1, count($incoming(1)), 'refusal is permanent');
    $winner = $incoming(0)[0]->id;
    $pdo->exec("CREATE TRIGGER reject_alert BEFORE INSERT ON probe_damage_warnings BEGIN SELECT RAISE(ABORT, 'reject alert'); END");
    try {
        $status = $reply(0, $winner, 'accept');
        $test->assert($status >= 500, 'failed alert aborts acceptance');
    } catch (PDOException $error) {
        $test->assert(str_contains($error->getMessage(), 'reject alert'), 'failure reached alert creation');
    }
    $pdo->exec('DROP TRIGGER reject_alert');
    $test->assertEquals([], $missions(0), 'failed acceptance leaves no mission');
    $test->assertEquals(3, count($messages->findById($winner)->expectedAnswers), 'failed acceptance keeps the original form open');
    $test->assertEquals(1, count($files->load($source)->getObjects()), 'no launch before commit');
    $pdo->exec("CREATE TRIGGER interrupt_publication BEFORE UPDATE OF status ON sector_effects WHEN NEW.status='applied'
        BEGIN SELECT RAISE(ABORT, 'publication interrupted'); END");
    $test->assertEquals(201, $reply(0, $winner, 'accept'), 'accept delivery');
    $pdo->exec('DROP TRIGGER interrupt_publication');
    $pending = fn() => (int) $pdo->query("SELECT COUNT(*) FROM sector_effects WHERE status <> 'applied'")->fetchColumn();
    $test->assertEquals(1, $pending(), 'interrupted launch can be retried');
    $factory->schedulerService($pdo)->processDueEvents();
    $test->assertEquals(0, $pending(), 'worker finishes publication after restart');
    $test->assertEquals(409, $reply(0, $winner, 'accept'), 'cannot launch twice');
    $other = $incoming(2);
    $test->assert(str_contains($other[0]->body, 'Alice') && $other[1]->expectedAnswers === [], 'concurrent offer closed and volunteer announced');
    $test->assertEquals(409, $reply(2, $other[1]->id, 'accept'), 'other volunteer cannot claim a closed delivery');
    $sector(3);
    $test->assert(str_contains($incoming(3)[0]->body, 'Alice') && $incoming(3)[0]->expectedAnswers === [], 'late visitor receives context');
    $test->assertEquals(1, count(array_filter($alerts->findByProbeId($ships[0]->id), fn($a) => $a->type === 'sector_object_detected')), 'one launch alert');
    $test->assertEquals($destination->subtract($users[0]->homeSector), $missions(0)[0]['metadata']['destinationSector']['relative'], 'destination relative to volunteer');
    $test->assert(!str_contains(json_encode($missions(0)), '12004'), 'no absolute coordinates in mission');

    $drifting = fn() => array_values(array_filter($files->load($source)->getObjects(), fn($o) => $o instanceof SectorDriftingItem));
    $test->assertEquals(1, count($drifting()), 'one Reliquary in orbit');
    $object = $drifting()[0];
    $test->assertEquals(0.05, $object->getContainerSpace(), 'exactly one Manny load');
    $uid = SectorDriftingItem::reliquaryUid($object->getId());
    $start = function (int $i) use ($api, $mannies, $ships, $headers, $object) {
        $manny = $mannies->findByProbeId($ships[$i]->id)[0];
        return $api->handle('POST', "/api/probe/mannies/{$manny->uid}/salvage", $headers[$i], json_encode(['objectId' => $object->getId()]))->status;
    };
    $finish = function (int $i) use ($factory, $pdo, $ships, $mannies): void {
        $manny = array_values(array_filter($mannies->findByProbeId($ships[$i]->id), fn($m) => $m->currentTask !== null))[0];
        $manny->taskEndsAt = gmdate('c', time() - 3);
        $mannies->save($manny);
        $pdo->exec("UPDATE scheduled_events SET run_at='2001-01-01' WHERE type='manny.task' AND status='pending'");
        $factory->schedulerService($pdo)->processDueEvents();
    };
    $test->assertEquals(202, $start(2), 'a visitor can reserve the Reliquary');
    $manny = $mannies->findByProbeId($ships[2]->id)[0];
    $test->assertEquals(202, $api->handle('POST', "/api/probe/mannies/{$manny->uid}/recall", $headers[2], '{}')->status, 'recall during retrieval');
    $finish(2);
    $test->assert($missions(2) === [] && count($drifting()) === 1, 'recall restores the object without participation');
    $test->assertEquals(202, $start(1), 'declining player can retrieve');
    $test->assertEquals(422, $start(2), 'second recovery cannot reserve the same object');
    $test->assertEquals([], $missions(1), 'no participation until docking');
    $finish(1);
    $test->assertEquals(ProbeItem::TYPE_RELIQUARY, $items->findByUidForProbe($ships[1]->id, $uid)?->type, 'scheduler preserves identity');
    $playerMission = $missions(1)[0];
    $test->assertEquals($destination->subtract($users[1]->homeSector), $playerMission['metadata']['destinationSector']['relative'], 'carrier has own relative coordinates');
    $api->handle('POST', "/api/probe/missions/{$playerMission['id']}/abandon", $headers[1]);
    $test->assert($missions(1) === [] && count($missions(0)) === 1, 'abandonment affects only this player');
    $test->assertEquals(200, $api->handle('POST', "/api/probe/inventory/$uid/jettison", $headers[1], '{}')->status, 'voluntary jettison');
    $test->assertEquals($object->getId(), $drifting()[0]->getId(), 'jettison preserves identity');
    $start(1);
    $finish(1);
    $test->assertEquals($playerMission['id'], $missions(1)[0]['id'], 'reacquisition reactivates the original mission');
    $ships[1]->status = ProbeStatus::Dead;
    $probes->save($ships[1]);
    $loss->handleTerminalProbeLoss($ships[1], ProbeReinstantiationService::TERMINAL_REASON_MISSILE);
    $loss->resumeLoss($ships[1]->id);
    $test->assertEquals(1, count($drifting()), 'last probe destruction releases exactly one copy despite replay');
    $start(2);
    $finish(2);
    // Loot via the normal storage transfer and scheduler. Reservations must not confer participation.
    $f = probeLootingTransferFixture($pdo, $root . '/universe');
    $old = gmdate('c', time() - 61 * 86400);
    $pdo->prepare('UPDATE players SET last_game_action_at=? WHERE id=?')->execute([$old, $users[2]->id]);
    $f['access']->completeInspection($ships[3], $ships[2]->id);
    $payload = ['objectId' => 'probe-' . $ships[2]->id . '-container-probe-core', 'containerId' => 'probe-core',
        'direction' => 'from_storage', 'kind' => 'items', 'itemIds' => [$uid]];
    $transfer = $f['transfers']->start($ships[3], $mannies->findByProbeId($ships[3]->id)[0]->uid, $payload)['transfer'];
    $test->assertEquals([], $missions(3), 'looting reservation confers no mission');
    $pdo->beginTransaction();
    $f['transfers']->complete($transfer['id'], gmdate('c', strtotime($transfer['endsAt']) - 1), 'manny_destroyed');
    $result = $f['transfers']->get($ships[3], $transfer['id'])['result'];
    $test->assertEquals([$uid], $result['released']['itemIds'], 'an interrupted transfer releases the Reliquary at source');
    $test->assertEquals($uid, $items->findByUidForProbe($ships[2]->id, $uid)?->uid, 'interrupted looting keeps the original object');
    $test->assertEquals([], $missions(3), 'interrupted looting confers no mission');
    $pdo->rollBack();
    probeLootingTransferExecute($f, probeLootingTransferDue($f, $pdo, $transfer['id']));
    $test->assertEquals(1, count($missions(3)), 'looting follows the physical credit');
    $test->assertEquals($uid, $items->findByUidForProbe($ships[3]->id, $uid)?->uid, 'looting keeps the UID');
    $test->assertEquals(null, $items->findByUidForProbe($ships[2]->id, $uid), 'looting leaves no copy');
    $ships[3]->status = ProbeStatus::TrappedByBlackHole;
    $probes->save($ships[3]);
    $loss->handleTerminalProbeLoss($ships[3], ProbeReinstantiationService::TERMINAL_REASON_BLACK_HOLE);
    $test->assertEquals([], $drifting(), 'black hole consumes the object');
    $test->assertEquals(null, $items->findByUidForProbe($ships[3]->id, $uid), 'no copy in final terminal probe');
    $test->assertEquals(4, (int) $pdo->query("SELECT COUNT(*) FROM probe_missions WHERE status='failed'")->fetchColumn(), 'black hole fails shared delivery');
})();
