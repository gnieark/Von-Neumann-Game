<?php

declare(strict_types=1);

// Included after the ordinary messaging tests, with their local probe/planet fixtures.
(function () use ($test, $kernel, $headers, $stationaryHeaders, $createdProbe, $stationaryNeighborProbe, $messages, $pdo, $probes): void {
    $choices = [['value' => 'accept', 'label' => 'Oui'], ['value' => 'later', 'label' => 'Plus tard']];
    $send = fn(array $extra) => $kernel->handle('POST', '/api/probe/' . $createdProbe->id . '/messages', $headers, json_encode(array_merge([
        'recipient' => ['type' => 'probe', 'id' => $stationaryNeighborProbe->id], 'body' => 'Une proposition',
    ], $extra), JSON_THROW_ON_ERROR));
    foreach ([null, 'yes', ['accept'], [['value' => 'a', 'label' => '']], [['value' => '', 'label' => 'Yes']], [['value' => 1, 'label' => 'Yes']], [['value' => 'a', 'label' => 'Yes', 'extra' => true]], [['value' => str_repeat('a', 65), 'label' => 'Yes']], [['value' => 'a', 'label' => str_repeat('é', 201)]], array_fill(0, 11, $choices[0]), [$choices[0], $choices[0]]] as $invalid) {
        $test->assertEquals(400, $send(['expectedAnswers' => $invalid])->status, 'invalid expected answers rejected');
    }
    $test->assertEquals([], $send([])->body['message']['expectedAnswers'] ?? null, 'omitted choices produce an empty form');
    $test->assertEquals(201, $send(['expectedAnswers' => [['value' => str_repeat('a', 64), 'label' => str_repeat('é', 200)]]])->status, 'choice limits count Unicode characters');
    $source = $send(['expectedAnswers' => $choices]);
    $test->assertEquals(201, $source->status, 'form message created');
    $id = $source->body['message']['id'];
    $path = '/api/probe/' . $stationaryNeighborProbe->id . '/messages/' . $id . '/reply-to-expected-answers';
    $reply = fn($answer) => $kernel->handle('POST', $path, $stationaryHeaders, json_encode(['answer' => $answer]));
    $test->assertEquals($choices, $source->body['message']['expectedAnswers'], 'creation returns choices');
    foreach ([['/api/probe/' . $stationaryNeighborProbe->id . '/messages', $stationaryHeaders], ['/api/probe/messages/sent', $headers]] as [$listPath, $listHeaders]) {
        $list = $kernel->handle('GET', $listPath, $listHeaders);
        $test->assertEquals($choices, $list->body['messages'][0]['expectedAnswers'] ?? null, 'received and sent messages expose choices');
    }
    $senderReply = $kernel->handle('POST', '/api/probe/' . $createdProbe->id . '/messages/' . $id . '/reply-to-expected-answers', $headers, '{"answer":"accept"}');
    $test->assertEquals(404, $senderReply->status, 'sender cannot answer own form');
    $test->assertEquals(401, $kernel->handle('POST', $path, [], '{"answer":"accept"}')->status, 'form reply requires authentication');
    $test->assertEquals(400, $reply(null)->status, 'answer must be a string');
    $test->assertEquals(422, $reply('Oui')->status, 'reply selects value rather than label');
    $test->assertEquals($choices, $messages->findById($id)->expectedAnswers, 'invalid answer preserves choices');
    $origin = $createdProbe->currentSector;
    $createdProbe->currentSector = new \VonNeumannGame\Sector\SectorCoordinates(123456, 0, 0);
    $probes->save($createdProbe);
    $test->assertEquals(422, $reply('accept')->status, 'out of range probe cannot receive form reply');
    $test->assertEquals($choices, $messages->findById($id)->expectedAnswers, 'communication failure preserves choices');
    $createdProbe->currentSector = $origin;
    $probes->save($createdProbe);
    $response = $reply('later');
    $test->assertEquals(201, $response->status, 'local form reply created');
    $test->assertEquals("inreplyTomessageId {$id}:\nPlus tard", $response->body['message']['body'] ?? null, 'reply body contains source ID and exact label');
    $test->assertEquals($createdProbe->id, $response->body['message']['recipient']['probeId'] ?? null, 'reply addressed to original sender');
    $test->assertEquals([], $response->body['sourceMessage']['expectedAnswers'] ?? null, 'later closes the entire form');
    $count = $pdo->query('SELECT COUNT(*) FROM probe_messages')->fetchColumn();
    $test->assertEquals(409, $reply('accept')->status, 'second answer rejected');
    $test->assertEquals($count, $pdo->query('SELECT COUNT(*) FROM probe_messages')->fetchColumn(), 'repeated answer creates no duplicate');

    $createPlanetForm = fn($sector, $type = 'planet') => $messages->createForEndpoints(
        $type, 'message-life-planet', 'Warm Chorus', null,
        'probe', (string) $createdProbe->id, null, $createdProbe->id, $sector, 'Choisissez', $choices,
    );
    foreach ([[$origin, 'planet', 201], [new \VonNeumannGame\Sector\SectorCoordinates(123456, 0, 0), 'planet', 422], [$origin, 'unknown', 422]] as [$sector, $type, $status]) {
        $planet = $createPlanetForm($sector, $type);
        $planetReply = $kernel->handle('POST', '/api/probe/' . $createdProbe->id . '/messages/' . $planet->id . '/reply-to-expected-answers', $headers, '{"answer":"accept"}');
        $test->assertEquals($status, $planetReply->status, 'planet reply checks original sector and sender type');
        if ($status === 201) {
            $test->assertEquals('planet', $planetReply->body['message']['recipient']['type'] ?? null, 'planet receives form reply');
        } else {
            $test->assertEquals($choices, $messages->findById($planet->id)->expectedAnswers, 'unreachable planet or unknown sender preserves form');
        }
    }
    $rollbackSource = $createPlanetForm($origin);
    $count = $pdo->query('SELECT COUNT(*) FROM probe_messages')->fetchColumn();
    $test->assertThrows(function () use ($messages, $rollbackSource, $createPlanetForm, $origin): void {
        $messages->replyToExpectedAnswers($rollbackSource, function () use ($createPlanetForm, $origin): never {
            $createPlanetForm($origin);
            throw new RuntimeException('Simulated insertion failure');
        });
    }, 'reply transaction propagates insertion failure');
    $test->assertEquals($choices, $messages->findById($rollbackSource->id)->expectedAnswers, 'rollback restores form');
    $test->assertEquals($count, $pdo->query('SELECT COUNT(*) FROM probe_messages')->fetchColumn(), 'rollback removes inserted response');
})();
