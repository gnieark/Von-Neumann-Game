<?php

declare(strict_types=1);

use VonNeumannGame\Repository\NeumannProbeRepository;
use VonNeumannGame\Repository\PlayerRepository;
use VonNeumannGame\Repository\ProbeLogbookRepository;

require_once __DIR__ . '/LogbookSharingFixture.php';

(static function () use ($test, $tmp, $openApiDocument): void {
    $setting = 'suspendLogbookSharingOnContactLoss';
    $schemas = $openApiDocument['components']['schemas'];
    foreach (['ProbePatchRequest' => $setting, 'ProbeLogbookPageUpdateRequest' => 'public'] as $schema => $field) {
        $test->assertEquals(['boolean', false, false], [
            $schemas[$schema]['properties'][$field]['type'],
            array_key_exists('default', $schemas[$schema]['properties'][$field]),
            in_array($field, $schemas[$schema]['required'] ?? [], true),
        ], "$schema documents optional $field without a PATCH default");
    }
    $test->assertEquals(false, $schemas['ProbeLogbookPageRequest']['properties']['public']['default'], 'new pages default to private in OpenAPI');
    $test->assertEquals(['title', 'content'], $schemas['ProbeLogbookPageRequest']['required'], 'creation still requires only title and content');
    $test->assert(in_array('public', $schemas['ProbeLogbookPageSummary']['required'], true)
        && in_array($setting, $schemas['ProbeSummary']['required'], true), 'owner summaries always document the stored flags');
    foreach (['logbook-page', 'logbook-pages'] as $route) {
        $path = '/api/probe/{probeId}/' . $route;
        $detail = $openApiDocument['paths'][$path . '/{logbookPageId}'];
        $test->assert(isset($openApiDocument['paths'][$path]['post'], $detail['get']['responses'][200]['headers']['ETag'],
            $detail['patch']['responses'][412], $detail['delete'])
            && in_array('If-Match', array_column($detail['patch']['parameters'], 'name'), true), "$route documents conditional updates and existing methods");
    }

    [$api, $db, $ships, $headers] = LogbookSharingFixture::api($tmp . '/logbook-sharing');
    $alice = $headers['Alice'];
    $bob = $headers['Bob'];
    $drone = $ships['drone'];
    $probePath = "/api/probe/$drone->id";
    $single = "$probePath/logbook-page";
    $plural = "$probePath/logbook-pages";
    $pages = new ProbeLogbookRepository($db);
    $probes = new NeumannProbeRepository($db);
    $players = new PlayerRepository($db);
    $summary = static fn($response) => array_column($response->body['probes'], null, 'id')[$drone->id];
    $patchProbe = static fn(array $changes) => $api->handle('PATCH', $probePath, $alice, json_encode($changes, JSON_THROW_ON_ERROR));
    $test->assertEquals(true, $summary($api->handle('GET', '/api/probes', $alice))[$setting], 'automatic suspension starts enabled');
    $test->assertEquals(false, $summary($patchProbe([$setting => false]))[$setting], 'control over A can disable suspension');
    $test->assertEquals(false, $summary($patchProbe(['name' => 'Scout']))[$setting], 'rename alone preserves disabled suspension');
    $test->assertEquals(404, $api->handle('PATCH', $probePath, $bob, json_encode([$setting => true]))->status, 'shared B does not allow Bob to configure the drone');
    $test->assertEquals(400, $patchProbe(['name' => null, $setting => true])->status, 'invalid name blocks the sharing update');
    $test->assertEquals(400, $patchProbe(['isDefault' => 'true', $setting => true])->status, 'invalid mixed default selection blocks the sharing update');

    $text = ['title' => 'Contact', 'content' => '<b>Étoile</b>'];
    foreach ([$single, $plural] as $route) {
        foreach ([false, true] as $public) {
            $created = $api->handle('POST', $route, $alice, json_encode($text + ['public' => $public]));
            $test->assertEquals([201, $public], [$created->status, $created->body['page']['public']], "POST $route stores explicit visibility");
        }
    }
    $list = $api->handle('GET', $plural, $alice)->body['pages'];
    $test->assertEquals([false, true, false, true], array_column($list, 'public'), 'owner sees visibility for every page');
    $id = $list[0]['id'];
    $path = "$single/$id";
    $alternate = "$plural/$id";
    $read = static fn() => $api->handle('GET', $path, $alice);
    $review = $read();
    $tag = $review->headers['ETag'];
    $test->assert(preg_match('/^"[a-f0-9]{64}"$/D', $tag) === 1, 'detail has a strong quoted ETag');
    $test->assertEquals($tag, $api->handle('GET', $alternate, $alice)->headers['ETag'], 'both detail paths share the validator');
    $before = $pages->findByIdForProbe($id, $drone->id)->contentReference();

    // Simulate two edits within the timestamp resolution, even across a clock tick.
    $api->handle('PATCH', $alternate, $alice, '{"content":"Revised"}');
    $db->prepare('UPDATE probe_logbook_pages SET updated_at=? WHERE id=?')->execute([$review->body['page']['updatedAt'], $id]);
    $latest = $read();
    $fresh = $latest->headers['ETag'];
    $test->assert($tag !== $fresh, 'same-second text edits invalidate the reviewed version');
    $ref = $pages->findByIdForProbe($id, $drone->id)->contentReference();
    $test->assert($ref !== $before, 'content reference changes after correction');
    foreach ([$tag, 'W/' . $fresh] as $invalid) {
        $conflict = $api->handle('PATCH', $path, $alice + ['if-match' => $invalid], '{"title":"Stale","public":true}');
        $test->assertEquals(412, $conflict->status, 'a stale or weak validator cannot publish');
        $test->assertEquals($latest->body, $read()->body, 'conflict writes no fields');
    }
    $published = $api->handle('PATCH', $alternate, $alice + ['If-Match' => $fresh], '{"public":true}');
    $test->assertEquals([200, true, 'Revised'], [$published->status, $published->body['page']['public'], $published->body['page']['content']], 'matching validator publishes reviewed text');
    $test->assert($published->headers['ETag'] !== $fresh, 'visibility changes invalidate the old detail');
    $test->assertEquals($ref, $pages->findByIdForProbe($id, $drone->id)->contentReference(), 'publication preserves content reference');
    $db->prepare('UPDATE probe_logbook_pages SET sort_order=99 WHERE id=?')->execute([$id]);
    $test->assertEquals($ref, $pages->findByIdForProbe($id, $drone->id)->contentReference(), 'content reference is independent of page rank');
    $test->assert($read()->headers['ETag'] !== $published->headers['ETag'], 'the detail validator includes the displayed order');
    $test->assertEquals(true, $api->handle('PATCH', $path, $alice, '{"public":true}')->body['page']['public'], 'repeating publication keeps visibility');
    $test->assertEquals(true, $api->handle('PATCH', $path, $alice, '{"title":"Corrected"}')->body['page']['public'], 'editing text without visibility preserves publication');
    $test->assertEquals(false, $api->handle('PATCH', $alternate, $alice, '{"public":false}')->body['page']['public'], 'standalone withdrawal works');
    $mixed = $api->handle('PATCH', $path, $alice, '{"title":"Final","content":"New text","public":true}');
    $test->assertEquals([true, 'Final', 'New text'], [$mixed->body['page']['public'], $mixed->body['page']['title'], $mixed->body['page']['content']], 'mixed publication changes all supplied fields');

    foreach ([null, 'false', 0, 1, []] as $invalid) {
        $test->assertEquals(400, $api->handle('POST', $plural, $alice, json_encode($text + ['public' => $invalid]))->status, 'POST requires boolean public');
        $test->assertEquals(400, $api->handle('PATCH', $path, $alice, json_encode(['title' => 'Invalid', 'public' => $invalid]))->status, 'PATCH requires boolean public');
        $test->assertEquals(400, $patchProbe(['name' => 'Invalid', 'isDefault' => true, $setting => $invalid])->status, 'suspension must be a JSON boolean');
    }
    foreach (['{}', '{"title":"  "}', '{"content":null}', json_encode(['title' => str_repeat('a', 121)]), json_encode(['content' => str_repeat('a', 20001)])] as $body) {
        $test->assertEquals(400, $api->handle('PATCH', $alternate, $alice, $body)->status, 'empty and invalid text patches remain rejected');
    }
    $test->assertEquals(400, $api->handle('POST', $single, $alice, '{"public":true}')->status, 'public creation still requires text');
    $test->assertEquals(4, $pages->countByProbe($drone->id), 'failed creations insert nothing');
    $test->assertEquals($mixed->body, $read()->body, 'invalid updates leave the page intact');
    foreach ([['GET', $plural], ['GET', $path], ['PATCH', $alternate], ['DELETE', $path], ['POST', $plural]] as [$method, $url]) {
        $test->assertEquals(404, $api->handle($method, $url, $bob, json_encode($text))->status, "$method $url stays owner-only even on network B");
    }

    // Only the drone moves. Alice loses contact while Bob still shares B.
    $moved = $probes->findById($drone->id);
    $moved->currentSector = $ships['Bob']->currentSector;
    $probes->save($moved);
    foreach ([[], ['name' => 'Rejected'], ['isDefault' => true], ['name' => 'Rejected', 'isDefault' => true]] as $changes) {
        $test->assertEquals(422, $patchProbe($changes + [$setting => true])->status, 'out-of-range suspension request is rejected as a unit');
    }
    $saved = $probes->findById($drone->id);
    $test->assertEquals(['Scout', false, $ships['Alice']->id], [$saved->name, $saved->suspendLogbookSharingOnContactLoss, $players->findById($drone->playerId)->defaultProbeId], 'no partial rename, suspension or default switch');
    foreach ([['POST', $single, json_encode($text)], ['PATCH', $alternate, '{"public":false}'], ['DELETE', $path, null]] as [$method, $url, $body]) {
        $test->assertEquals(422, $api->handle($method, $url, $alice, $body)->status, "$method blocked while out of range even with suspension disabled");
    }
    $test->assertEquals(true, $pages->findByIdForProbe($id, $drone->id)->public, 'contact loss does not withdraw or remove a page');
    $test->assertEquals('Remote', $summary($patchProbe(['name' => 'Remote']))['name'], 'name-only PATCH remains available out of range');
    $moved = $probes->findById($drone->id);
    $moved->currentSector = $drone->currentSector;
    $probes->save($moved);
    $db->exec("CREATE TRIGGER reject_default BEFORE UPDATE OF default_probe_id ON players
        BEGIN SELECT RAISE(ABORT, 'simulated failure'); END");
    $failed = $patchProbe(['name' => 'Rollback', 'isDefault' => true, $setting => true]);
    $db->exec('DROP TRIGGER reject_default');
    $saved = $probes->findById($drone->id);
    $test->assertEquals([500, 'Remote', false], [$failed->status, $saved->name, $saved->suspendLogbookSharingOnContactLoss],
        'failure of the last write rolls back both probe changes');
    $changed = $patchProbe(['name' => 'Home', 'isDefault' => true, $setting => true]);
    $test->assertEquals([$drone->id, 'Home', true], [$changed->body['defaultProbeId'], $summary($changed)['name'], $summary($changed)[$setting]], 'reachable mixed probe update applies all fields');
    $test->assertEquals(204, $api->handle('DELETE', $alternate, $alice)->status, 'owner can delete through the plural path');
    $test->assertEquals($ships['Alice']->id, $api->handle('PATCH', '/api/probe/' . $ships['Alice']->id, $alice)->body['defaultProbeId'],
        'PATCH without a body still selects the default probe');
})();
