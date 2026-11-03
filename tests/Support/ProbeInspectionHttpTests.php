<?php

declare(strict_types=1);
require_once __DIR__ . '/ProbeInspectionFixture.php';

(static function () use ($test, $auth, $players, $probes, $mannies, $pdo, $kernel, $scheduledEvents, $mannyService): void {
    $actor = $auth->registerPlayerWithPassword('v3-http-observer', 'secret', 'Inspecteur');
    $victim = $auth->registerPlayerWithPassword('v3-http-victim', 'secret', 'Victime');
    $observer = $probes->findByPlayerId($actor->id);
    $target = $probes->findByPlayerId($victim->id);
    $target->currentSector = $observer->currentSector; $probes->save($target);
    $manny = $mannies->findByProbeId($observer->id)[0];
    $headers = ['Authorization' => 'Bearer ' . $auth->createSessionForPlayer($actor)['token']];
    $victimHeaders = ['Authorization' => 'Bearer ' . $auth->createSessionForPlayer($victim)['token']];
    $pdo->prepare('UPDATE players SET last_game_action_at=? WHERE id=?')->execute([gmdate('c', time()-60*86400-30), $victim->id]);
    $path = '/api/probe/' . $observer->id . '/mannies/' . $manny->uid . '/inspect-sector-object';
    $response = $kernel->handle('POST', $path, $headers, json_encode(['objectId' => 'probe-' . $target->id], JSON_THROW_ON_ERROR));
    $test->assertEquals(202, $response->status, 'HTTP accepts inspection of foreign probe');
    $test->assertEquals(1800, $response->body['manny']['task']['durationSeconds'] ?? null, 'HTTP probe inspection uses common default duration');
    $test->assertEquals('probe', $response->body['manny']['task']['target']['type'] ?? null, 'HTTP inspection target has probe type');
    $test->assert(!isset($response->body['manny']['task']['inspectionActor']), 'HTTP hides frozen actor delivery metadata');
    $fixture = ['mannies' => $mannies, 'events' => $scheduledEvents, 'mining' => $mannyService];
    $id = probeInspectionDue($fixture, $manny);
    probeInspectionExecute($fixture, $id);
    $response = $kernel->handle('GET', '/api/probe/' . $observer->id . '/mannies/' . $manny->uid, $headers);
    $test->assertEquals('inactive', $response->body['manny']['task']['probeReport']['activityStatus'] ?? null, 'HTTP exposes binary inspection report');
    $alerts = $kernel->handle('GET', '/api/probe/' . $target->id . '/alerts', $victimHeaders);
    $reports = array_values(array_filter($alerts->body['alerts'] ?? [], static fn(array $alert): bool => ($alert['report']['objectType'] ?? null) === 'probe'));
    $test->assertEquals(1, count($reports), 'victim receives one public probe inspection alert');
    $test->assert(str_contains($reports[0]['message'] ?? '', $manny->name) && str_contains($reports[0]['message'] ?? '', $observer->name), 'public alert identifies actor and origin');
    $payload = json_encode([$response->body, $reports], JSON_THROW_ON_ERROR);
    $test->assert(!str_contains($payload, 'last_game_action_at') && !str_contains($payload, $observer->currentSector->toKey()), 'inspection contract has no private activity or absolute coordinates');
    $own = $kernel->handle('POST', $path, $headers, json_encode(['objectId' => 'probe-' . $observer->id], JSON_THROW_ON_ERROR));
    $test->assertEquals(404, $own->status, 'HTTP refuses inspecting own probe');
    $implicit = '/api/probe/mannies/' . $manny->uid . '/inspect-sector-object';
    $second = $kernel->handle('POST', $implicit, $headers, json_encode(['objectId' => 'probe-' . $target->id], JSON_THROW_ON_ERROR));
    $test->assertEquals(202, $second->status, 'implicit selected-probe endpoint supports probe inspection');
})();
