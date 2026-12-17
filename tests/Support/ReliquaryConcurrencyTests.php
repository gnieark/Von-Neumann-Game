<?php

declare(strict_types=1);

use VonNeumannGame\AppFactory;
use VonNeumannGame\Domain\ProbeMessage;
use VonNeumannGame\Repository\{NeumannProbeRepository, PlayerRepository, ProbeDamageWarningRepository, ProbeMessageRepository, ReliquaryRepository};
use VonNeumannGame\Sector\{SectorContent, SectorCoordinates, SectorContentGenerator, SectorDriftingItem, SectorFileRepository, SectorService};
use VonNeumannGame\Service\ReliquaryService;

(function () use ($directory, $connect, $assert, $race): void {
    $db = $connect();
    $source = new SectorCoordinates(60214, 640, 0);
    $files = new SectorFileRepository($directory);
    $files->save(new SectorContent($source));
    $sectors = new SectorService($files, new SectorContentGenerator(), 'race', $db);
    (new AppFactory(dirname(__DIR__, 2)))->reliquaryPlacement($db, $sectors, $files)->place($source, "$directory/pair.json");
    $planet = $files->load($source)->getObjects()[0];
    $service = static fn(PDO $db) => new ReliquaryService(new ReliquaryRepository($db), new ProbeMessageRepository($db),
        new PlayerRepository($db), new ProbeDamageWarningRepository($db),
        new SectorService($files, new SectorContentGenerator(), 'race', $db), []);
    $operations = [];
    foreach (['A', 'B'] as $name) {
        $player = (new PlayerRepository($db))->createPlayer('reliquary-' . $name, null);
        $probe = (new NeumannProbeRepository($db))->createForPlayer($player->id, $name, $source);
        $service($db)->contact($probe, $planet, null);
        $form = (new ProbeMessageRepository($db))->receivedByProbe($probe->id)[0];
        $operations[] = static function (PDO $db) use ($service, $form, $player, $probe, $source, $planet): bool {
            $messages = new ProbeMessageRepository($db);
            return $service($db)->reply($player, $form, 'accept', static fn() =>
                $messages->replyToExpectedAnswers($form, static fn(): ProbeMessage =>
                    $messages->createForEndpoints('probe', (string) $probe->id, null, $probe->id,
                        'planet', $planet->getId(), $planet->getName(), null, $source, 'Yes'))) !== null;
        };
    }
    unset($sectors, $db);
    $results = $race($operations);
    $assert(count(array_filter($results, fn($r) => $r['ok'])) === 2
        && count(array_filter($results, fn($r) => $r['result'])) === 1, 'Reliquary simultaneous acceptances have one winner');
    $objects = array_values(array_filter($files->load($source)->getObjects(), fn($o) => $o instanceof SectorDriftingItem));
    $assert(count($objects) === 1 && $objects[0]->getQuantity() === 1, 'Reliquary launched exactly once');
    $db = $connect();
    $id = (new ReliquaryRepository($db))->world($source)['delivery_id'];
    $assert((int) $db->query("SELECT COUNT(*) FROM reliquary_participants WHERE delivery_id=$id")->fetchColumn() === 1,
        'only winning volunteer participates');
})();
