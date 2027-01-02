<?php

declare(strict_types=1);

use VonNeumannGame\FrontRoute\FrontRouteHome;
use VonNeumannGame\I18n\Translator;
use VonNeumannGame\Repository\NeumannProbeRepository;
use VonNeumannGame\Repository\VisitedSectorRepository;
use VonNeumannGame\Sector\SectorContent;
use VonNeumannGame\Sector\SectorFileRepository;

require __DIR__ . '/../../vendor/autoload.php';
require __DIR__ . '/LogbookSharingFixture.php';

// A single SQLite game shared by the browser tabs. No web server or development database.
[$api, $db, $ships, $headers] = LogbookSharingFixture::api($argv[1]);
$files = new SectorFileRepository($argv[1] . '/universe');
$visited = new VisitedSectorRepository($db);
foreach ($ships as $ship) {
    if (!$files->exists($ship->currentSector)) {
        $files->save(new SectorContent($ship->currentSector));
    }
    $visited->markVisitedByProbe($ship->playerId, $ship->id, $ship->currentSector);
}
$center = $ships['drone']->currentSector;
$home = new FrontRouteHome();
while ($line = fgets(STDIN)) {
    $request = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
    $answer = match ($request['action']) {
        'init' => ['ids' => array_map(fn($s) => $s->id, $ships), 'messages' => (new Translator($request['lang']))->jsMessages()],
        'page' => (static function () use ($request, $home): string {
            $lang = $request['lang'];
            $path = $request['path'];
            $home->configureRequestContext($path, $path === '/' ? null : (int) substr($path, 1));
            $content = $home->getContent('GET', $path, 'fixture', $lang);
            return (new ReflectionMethod($home, 'renderMainPage'))->invoke($home, $content, 'fixture', $lang);
        })(),
        'contact' => (static function () use ($db, $ships, $center, $request): bool {
            $ships['drone']->currentSector = $request['active'] ? $center : $ships['Bob']->currentSector;
            (new NeumannProbeRepository($db))->save($ships['drone']);
            return true;
        })(),
        'api' => $api->handle($request['method'], $request['path'],
            $headers[$request['user']] + $request['headers'], $request['body']),
    };
    echo json_encode($answer, JSON_THROW_ON_ERROR) . "\n";
}
