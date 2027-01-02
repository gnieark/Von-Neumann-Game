<?php

declare(strict_types=1);

use VonNeumannGame\FrontRoute\FrontRouteFactory;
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
$routes = [
    ['methods' => ['GET'], 'uriPattern' => '#^/(?:\d+)?$#', 'routeClass' => 'FrontRouteHome', 'name' => 'Probe', 'linkUri' => '/', 'displayOnMainMenu' => true],
    ['methods' => ['GET'], 'uriPattern' => '#^/scut(?:/\d+)?$#', 'routeClass' => 'FrontRouteScut', 'name' => 'SCUT', 'linkUri' => '/scut', 'displayOnMainMenu' => true],
    ['methods' => ['GET'], 'uriPattern' => '#^/sensors(?:/\d+)?$#', 'routeClass' => 'FrontRouteSensors', 'name' => 'Sensors', 'linkUri' => '/sensors', 'displayOnMainMenu' => true],
    ['methods' => ['GET'], 'uriPattern' => '#^/logbook/\d+$#', 'routeClass' => 'FrontRouteLogbook', 'linkUri' => '/logbook'],
];
while ($line = fgets(STDIN)) {
    $request = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
    $answer = match ($request['action']) {
        'init' => ['ids' => array_map(fn($s) => $s->id, $ships), 'messages' => (new Translator($request['lang']))->jsMessages()],
        'page' => (static function () use ($request, $routes, $headers, $argv): array {
            $lang = $request['lang'];
            $path = $request['path'];
            $bearer = $headers[$request['user']]['Authorization'] ?? null;
            parse_str($request['query'] ?? '', $query);
            $route = FrontRouteFactory::getRoute($routes, 'GET', $path, $bearer, $lang, $argv[1], $query);
            if (str_starts_with($path, '/logbook/')) {
                http_response_code(200);
                ob_start();
                $route->handle('GET', $path, $bearer, $lang);
                return ['status' => http_response_code(), 'body' => ob_get_clean()];
            }
            $content = $route->getContent('GET', $path, $bearer, $lang);
            return ['status' => 200, 'body' => (new ReflectionMethod($route, 'renderMainPage'))->invoke($route, $content, $bearer, $lang)];
        })(),
        'visit' => (static function () use ($db, $ships, $center): bool {
            $ships['Bob']->currentSector = $center;
            $ships['Bob']->name = '<em>Bob & Co</em>';
            (new NeumannProbeRepository($db))->save($ships['Bob']);
            return true;
        })(),
        'contact' => (static function () use ($db, $ships, $center, $request): bool {
            $ships['drone']->currentSector = $request['active'] ? $center : $ships['Bob']->currentSector;
            (new NeumannProbeRepository($db))->save($ships['drone']);
            return true;
        })(),
        'api' => $api->handle($request['method'], $request['path'],
            $headers[$request['user']] + $request['headers'], $request['body']),
    };
    fwrite(STDOUT, json_encode($answer, JSON_THROW_ON_ERROR) . "\n");
}
