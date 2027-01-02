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

(static function () use ($test, $tmp, $openApiDocument): void {
    $readerParam = $openApiDocument['components']['parameters']['ReaderProbeId'];
    $test->assertEquals(['readerProbeId', false, 1], [$readerParam['name'], $readerParam['required'], $readerParam['schema']['minimum']], 'reader ID is optional and positive');
    foreach (['logbook-pages', 'logbook-page/{logbookPageId}', 'logbook-pages/{logbookPageId}'] as $path) {
        $op = $openApiDocument['paths']['/api/probe/{probeId}/' . $path]['get'];
        $test->assert(in_array('#/components/parameters/ReaderProbeId', array_column($op['parameters'], '$ref'), true)
            && isset($op['responses'][200]['headers']['Cache-Control']), "$path documents the selected reader and cache policy");
    }

    [$api, $db, $ships, $headers] = LogbookSharingFixture::api($tmp . '/logbook-reads');
    $pages = new ProbeLogbookRepository($db);
    $players = new PlayerRepository($db);
    $probes = new NeumannProbeRepository($db);
    $drone = $ships['drone'];
    $main = $ships['Alice'];
    $bob = $ships['Bob'];
    $owner = $headers['Alice'];
    $reader = $headers['Bob'];
    $base = "/api/probe/$drone->id/logbook-page";
    $list = $base . 's';
    $private = $pages->create($drone->id, 'Draft', 'Secret');
    $first = $pages->create($drone->id, 'First', '<b>Étoile</b>', true);
    $pages->create($drone->id, 'Hidden', 'Classified');
    $second = $pages->create($drone->id, 'Second', 'After', true);
    $other = $pages->create($main->id, 'Main', 'Only on A', true);
    $detail = "$base/$first->id";
    $key = $api->handle('POST', '/api/me/api-key', $reader);
    $test->assertEquals(201, $key->status, 'Bob creates an API key');
    $keyHeaders = ['Authorization' => 'Bearer ' . $key->body['apiKey']['token']];
    foreach ([$list, $detail] as $path) {
        foreach ([[], ['Authorization' => 'Bearer invalid']] as $invalid) {
            $test->assertEquals(401, $api->handle('GET', $path, $invalid)->status, 'journal reads require a valid session or key');
        }
        foreach (['', '0', '-1', 'null', '1.2', '99999999999999999999999'] as $bad) {
            $test->assertEquals(400, $api->handle('GET', "$path?readerProbeId=$bad", $reader)->status, 'invalid reader cannot silently select the default');
        }
        $test->assertEquals(400, $api->handle('GET', "$path?readerProbeId[]=1", $reader)->status, 'reader array rejected');
        foreach ([$drone->id, 99999999] as $badId) {
            $test->assertEquals(404, $api->handle('GET', "$path?readerProbeId=$badId", $reader)->status, 'foreign or missing reader rejected');
        }
    }

    $owned = $api->handle('GET', $list, $owner);
    $test->assertEquals([1, 2, 3, 4], array_column($owned->body['pages'], 'sortOrder'), 'owner retains every original sort order');
    $test->assertEquals(4, $api->handle('GET', "$base/$second->id", $owner)->body['page']['sortOrder'], 'owner detail keeps original order');
    $test->assertEquals('private, no-store', $owned->headers['Cache-Control'], 'owner summaries cannot be cached');
    foreach ([$reader, $keyHeaders] as $credentials) {
        foreach ([$first, $second] as $offset => $page) {
            $result = $api->handle('GET', "$list?limit=1&offset=$offset", $credentials);
            $test->assertEquals(200, $result->status, 'reader on B can read drone controlled via A');
            $test->assertEquals(['limit' => 1, 'offset' => $offset, 'count' => 1, 'total' => 2, 'hasMore' => $offset === 0],
                $result->body['pagination'], 'pagination counts only public pages');
            $entry = $result->body['pages'][0];
            $test->assertEquals([$page->id, $offset + 1, true], [$entry['id'], $entry['sortOrder'], $entry['public']], 'continuous public ranks and original IDs');
            $test->assert(!isset($entry['content']) && !str_contains(json_encode($result->body), 'Draft'), 'no body or private title in summaries');
            foreach ([$base, $list] as $route) {
                $response = $api->handle('GET', "$route/$page->id?readerProbeId=$bob->id", $credentials);
                $test->assertEquals($entry + ['content' => $page->content], $response->body['page'], 'direct link returns the same public rank and literal text');
                $test->assertEquals('private, no-store', $response->headers['Cache-Control'], 'detail cannot be cached');
            }
        }
        foreach ([$base, $list] as $route) {
            foreach (['POST', 'PATCH', 'DELETE'] as $method) {
                $path = $method === 'POST' ? $route : "$route/$first->id";
                $test->assertEquals(404, $api->handle($method, "$path?readerProbeId=$bob->id", $credentials,
                    '{"title":"Spoof","content":"Spoof","public":true}')->status, 'reading a public page never grants write access');
            }
        }
    }
    $test->assertEquals(404, $api->handle('GET', "/api/probe/$drone->id/messages", $reader)->status, 'other probe endpoints stay closed');
    $missing = $api->handle('GET', "$base/99999999", $reader);
    $test->assertEquals(404, $missing->status, 'missing detail returns 404');
    foreach (["$base/$private->id", "$list/$other->id", "/api/probe/$main->id/logbook-pages", "/api/probe/$main->id/logbook-page/$other->id", '/api/probe/99999999/logbook-pages'] as $path) {
        $denied = $api->handle('GET', $path, $reader);
        $test->assertEquals([404, $missing->body, 'private, no-store'], [$denied->status, $denied->body, $denied->headers['Cache-Control']], 'private, mismatched and unavailable targets are indistinguishable');
    }
    $test->assertEquals(200, $api->handle('PATCH', $detail, $owner, '{"public":false}')->status, 'owner withdraws the first entry');
    $test->assertEquals(404, $api->handle('GET', $detail, $reader)->status, 'withdrawal revokes a direct link immediately');
    $remaining = $api->handle('GET', "$base/$second->id", $reader);
    $test->assertEquals(1, $remaining->body['page']['sortOrder'], 'remaining public entries are renumbered');
    $test->assertEquals(1, $api->handle('GET', $list, $reader)->body['pagination']['total'], 'withdrawal changes the visible count');

    $bobPage = $pages->create($bob->id, 'From B', 'Contact', true);
    foreach (["/api/probe/$bob->id/logbook-pages", "/api/probe/$bob->id/logbook-page/$bobPage->id"] as $path) {
        $test->assertEquals(404, $api->handle('GET', "$path?scutNetworkId=2", $owner)->status, 'no search through other drones or client-selected networks');
        $test->assertEquals(200, $api->handle('GET', "$path?readerProbeId=$drone->id", $owner)->status, 'explicit drone uses B while controlled via A');
        $players->setDefaultProbe($main->playerId, $drone->id);
        $test->assertEquals(404, $api->handle('GET', "$path?readerProbeId=$main->id", $owner)->status, 'explicit reader without B cannot borrow the default probe coverage');
        $players->setDefaultProbe($main->playerId, $main->id);
    }

    $main->status = ProbeStatus::Dead;
    $probes->save($main);
    $test->assertEquals(404, $api->handle('GET', "/api/probe/$bob->id/logbook-pages?readerProbeId=$drone->id", $owner)->status, 'terminal default cannot control a reader drone');
    $main->status = ProbeStatus::Idle;
    $probes->save($main);

    $drone->currentSector = $bob->currentSector;
    $probes->save($drone);
    $publicPath = "$list/$second->id";
    $empty = ['pages' => [], 'pagination' => ['limit' => 1, 'offset' => 0, 'count' => 0, 'total' => 0, 'hasMore' => false]];
    $test->assertEquals($empty, $api->handle('GET', "$list?limit=1", $reader)->body, 'suspension hides even a local journal');
    $drone->currentSector = $bob->currentSector->add(-4, 0, 0);
    $probes->save($drone);
    $suspended = $api->handle('GET', $publicPath, $reader);
    $test->assertEquals([404, $missing->body], [$suspended->status, $suspended->body], 'suspended page looks absent over B');
    $test->assertEquals($empty, $api->handle('GET', "$list?limit=1", $reader)->body, 'suspension also hides remote summaries over B');
    foreach ([$list, $publicPath] as $path) {
        $test->assertEquals(422, $api->handle('GET', $path, $owner)->status, 'owner cannot read an uncontrolled drone');
    }
    $test->assertEquals(404, $api->handle('GET', "/api/probe/$bob->id/logbook-pages?readerProbeId=$drone->id", $owner)->status, 'uncontrolled reader sharing B is denied');
    $players->setDefaultProbe($main->playerId, $drone->id);
    $test->assertEquals(200, $api->handle('GET', $publicPath, $reader)->status, 'suspension tracks the current default probe');
    $players->setDefaultProbe($main->playerId, $main->id);
    $probes->setSuspendLogbookSharingOnContactLoss($drone->id, false);
    $test->assertEquals(1, $api->handle('GET', $list, $reader)->body['pagination']['total'], 'disabled suspension leaves sharing active');
    $test->assertEquals(200, $api->handle('GET', $publicPath, $reader)->status, 'disabled suspension permits direct links');
    $drone->currentSector = $main->currentSector;
    $probes->save($drone);
    foreach ([$list, $publicPath] as $path) {
        $test->assertEquals(404, $api->handle('GET', $path, $reader)->status, 'reader losing all contact has no access even with suspension disabled');
    }
})();

(static function () use ($test, $tmp): void {
    [$api, $db, $ships, $headers, $scut] = LogbookSharingFixture::api($tmp . '/logbook-merge');
    $pages = new ProbeLogbookRepository($db);
    $main = $ships['Alice'];
    $pages->create($main->id, 'Draft', 'Never shared');
    $shared = $pages->create($main->id, 'Before merge', 'Hello', true);
    $list = "/api/probe/$main->id/logbook-pages";
    $test->assertEquals(404, $api->handle('GET', $list, $headers['Bob'])->status, 'A and B initially separate');
    $scut->turnOnRelay($scut->createOffRelay($ships['drone']->currentSector)->id);
    $test->assertEquals([$shared->id], array_column($api->handle('GET', $list, $headers['Bob'])->body['pages'], 'id'), 'fusion opens previously published pages without republishing');
    $test->assertEquals(200, $api->handle('GET', "$list/$shared->id", $headers['Bob'])->status, 'direct link works after fusion');
})();

(static function () use ($test, $tmp): void {
    [$api, $db, $ships, $headers] = LogbookSharingFixture::api($tmp . '/logbook-local');
    $probes = new NeumannProbeRepository($db);
    $pages = new ProbeLogbookRepository($db);
    foreach (['Chloe' => 'David', 'David' => 'Chloe'] as $name => $other) {
        $ship = $ships[$name];
        $list = "/api/probe/$ship->id/logbook-pages";
        $draft = $pages->create($ship->id, 'Draft', 'Hidden');
        $create = $api->handle('POST', $list, $headers[$name], '{"title":"Local","content":"Hello","public":true}');
        $id = $create->body['page']['id'];
        $test->assertEquals([$id], array_column($api->handle('GET', $list, $headers[$other])->body['pages'], 'id'), 'local sharing works in both directions without relays');
        $test->assertEquals(200, $api->handle('GET', "$list/$id", $headers[$other])->status, 'local public detail');
        $test->assertEquals(404, $api->handle('GET', "$list/$draft->id", $headers[$other])->status, 'local private detail denied');
    }
    $chloe = $ships['Chloe'];
    $david = $ships['David'];
    $remote = $david->currentSector->add(2, 0, 0);
    $chloe->currentSector = $remote;
    $probes->save($chloe);
    foreach ([$list, "$list/$id"] as $path) {
        $test->assertEquals(404, $api->handle('GET', $path, $headers['Chloe'])->status, 'leaving the local sector closes access');
    }
    $chloe->currentSector = $david->currentSector;
    $probes->save($chloe);
    foreach ([ProbeStatus::TrappedByBlackHole, ProbeStatus::Dead] as $status) {
        $david->status = $status;
        $probes->save($david);
        foreach ([$list, "$list/$id"] as $path) {
            $test->assertEquals(404, $api->handle('GET', $path, $headers['Chloe'])->status, 'terminal author is unavailable');
            $test->assertEquals(409, $api->handle('GET', $path, $headers['David'])->status, 'terminal owner keeps operational error');
        }
        $test->assertEquals(404, $api->handle('GET', "/api/probe/$chloe->id/logbook-pages", $headers['David'])->status, 'terminal reader is refused');
    }
    $result = $api->handle('POST', '/api/probe/mind-snapshot/reassign', $headers['David']);
    $test->assertEquals(200, $result->status, 'last probe is reinstantiated');
    $new = $probes->findByPlayerId($david->playerId);
    $test->assert($new->id !== $david->id && $pages->countByProbe($david->id) === 0, 'old journal removed on reinstantiation');
    $test->assertEquals(404, $api->handle('GET', "$list/$id", $headers['Chloe'])->status, 'old link cannot follow a replacement');
    $new->currentSector = $chloe->currentSector;
    $probes->save($new);
    $test->assertEquals([], $api->handle('GET', "/api/probe/$new->id/logbook-pages", $headers['Chloe'])->body['pages'], 'replacement starts with an empty public journal');
})();

(static function () use ($test, $tmp): void {
    foreach (['author', 'reader', 'authorDefault'] as $moving) {
        $root = "$tmp/logbook-arrival-$moving";
        [$api, $db, $ships, $headers] = LogbookSharingFixture::api($root);
        $probes = new NeumannProbeRepository($db);
        $movements = new ProbeMovementRepository($db);
        $author = $ships['Chloe'];
        $reader = $ships['David'];
        $target = $reader->currentSector;
        $traveler = $moving === 'reader' ? $reader : $author;
        if ($moving === 'authorDefault') {
            $author = $probes->createForPlayer($traveler->playerId, 'Local drone', $target);
        }
        $traveler->currentSector = $target->add(2, 0, 0);
        $probes->save($traveler);
        (new SectorFileRepository("$root/universe"))->save(new SectorContent($target));
        $now = new DateTimeImmutable();
        $movement = $movements->create($traveler->id, $traveler->currentSector, $target, 2, [
            'startedAt' => $now->modify('-4 minutes'), 'preparationEndsAt' => $now->modify('-3 minutes'),
            'accelerationEndsAt' => $now->modify('-2 minutes'), 'cruiseEndsAt' => $now->modify('-1 minute'),
            'decelerationEndsAt' => $now->modify('+1 minute'), 'arrivalAt' => $now->modify('+1 minute'),
        ], 0);
        $entry = (new ProbeLogbookRepository($db))->create($author->id, 'Arrival', 'Hello', true);
        $list = "/api/probe/$author->id/logbook-pages";
        $detail = "$list/$entry->id";
        $before = $api->handle('GET', $list, $headers['David']);
        $scan = $api->handle('GET', "/api/probe/$reader->id/sector", $headers['David']);
        $test->assertEquals(200, $scan->status, "$moving degraded or stationary scan available");
        if ($moving !== 'reader') {
            $test->assertEquals(false, $probes->localLogbookVisibility($target, $reader->playerId)[$author->id], "$moving destination cannot enable local discovery early");
            $test->assertEquals(false, array_column($scan->body['sector']['probes'], 'hasPublicLogbook', 'id')[$author->id], "$moving observable presence grants no early access");
        } else {
            $test->assert(!isset($scan->body['sector']['probes']), 'decelerating reader cannot discover destination presences');
        }
        if ($moving === 'authorDefault') {
            $test->assertEquals([], $before->body['pages'], 'a drone is suspended while its default probe is still away');
        } else {
            $test->assertEquals(404, $before->status, "$moving destination grants no early access");
        }
        $test->assertEquals(404, $api->handle('GET', $detail, $headers['David'])->status, "$moving has not arrived for direct access");
        $db->prepare('UPDATE probe_movements SET deceleration_ends_at=?, arrival_at=? WHERE id=?')
            ->execute([gmdate('c', time() - 3), gmdate('c', time() - 3), $movement->id]);
        $paths = $moving === 'author' ? [$list, $detail] : [$detail, $list];
        foreach ($paths as $path) {
            $test->assertEquals(200, $api->handle('GET', $path, $headers['David'])->status, "$moving arrival opens access immediately");
        }
        $test->assertEquals('arrived', $movements->findById($movement->id)->status, 'the read persisted the arrival');
        $test->assertEquals(true, $probes->localLogbookVisibility($target, $reader->playerId)[$author->id], "$moving local visibility follows the persisted arrival");
        $scan = $api->handle('GET', '/api/probe/sector', $headers['David']);
        $test->assertEquals(true, array_column($scan->body['sector']['probes'], 'hasPublicLogbook', 'id')[$author->id], "$moving local discovery after arrival");
    }
})();
