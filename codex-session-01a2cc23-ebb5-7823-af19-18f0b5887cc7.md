# Codex conversation

## User

Sur la série de mission, on va faire quelques tests du lot 2. Sur la vm de prod ( tu disposes du root 192.168.100.20 via la clef ~/id_tempkeylnmp ) et d'un acces à la bdd via var/database-prod.json. Sonde 700 (une des miennes) le secteur relatif 1:4:9 . Transforme une des planetes en ayant la mission reliquaire. Je ferai le déplacement de la sonde 700 dans ce secteur ensuite.

## Assistant

Je vais vérifier comment le lot 2 initialise un reliquaire, puis confirmer le secteur vu par la sonde 700 avant de modifier une seule planète en production. Je vous laisse le déplacement de la sonde.

## Activity

    $ git status --short --branch; rg -il 'reliquaire|reliquary' | head -100; ls -l var/database-prod.json ~/id_tempkeylnmp; ls scripts/one-shot-scripts | tail -70
    ## main...origin/main
     M .gitignore
    CHANGELOG.md
    tests/StorageConcurrencyTests.php
    tests/SectorTests.php
    tests/MessageFormsUiTests.cjs
    tests/Support/TransportApiTests.php
    tests/Support/ReliquaryApiTests.php
    tests/ApiTests.php
    tests/Support/ReliquaryConcurrencyTests.php
    src/Sector/SectorDriftingItem.php
    src/Service/MannyCargoService.php
    src/Service/ProbeStorageService.php
    src/Service/ReliquaryService.php
    src/Service/ReliquaryPlacement.php
    src/Service/MannyStorageTransferService.php
    src/Service/ProbeMovementService.php
    src/Service/MannyService.php
    src/Service/MissionService.php
    src/Service/SchedulerService.php
    src/Service/SectorObservationService.php
    src/Domain/ProbeItem.php
    src/Repository/DispatchRepository.php
    src/Repository/ProbeItemRepository.php
    src/Repository/TransportRepository.php
    src/Repository/Storage/SqlInventoryTransferRepository.php
    scripts/one-shot-scripts/migrate-reliquary-missions.php
    src/Repository/ReliquaryRepository.php
    src/Repository/ReliquaryPlacementRepository.php
    scripts/one-shot-scripts/migrate-reliquary-transport.php
    src/Repository/Others/FleetLifecycle.php
    scripts/one-shot-scripts/create-reliquary-mission.php
    src/Database/SchemaInitializer.php
    src/Http/ApiKernel.php
    scripts/others_control/README.md
    src/AppFactory.php
    src/I18n/ReliquaryText.php
    src/I18n/Translator.php
    public/index.php
    public/assets/messaging.js
    public/assets/mannies.js
    public/assets/inventories.js
    public/assets/sector-storage.js
    config/gameplay.json
    docs/openapi.yaml
    docs/reliquary-transport.md
    -rw------- 1 gnieark gnieark 411 Nov  4 11:45 /home/gnieark/id_tempkeylnmp
    -rw-rw-r-- 1 gnieark gnieark 185 Jul 27 23:49 var/database-prod.json
    create-reliquary-mission.php
    export-mineable-maintenance-copy.sh
    initialize-probe-looting-activity.php
    migrate-active-crafts-to-output-reservations.php
    migrate-alert-illustration-images.php
    migrate-archive-provenance.php
    migrate-asteroid-impact-alerts.php
    migrate-asteroid-snapshot-descriptors.php
    migrate-asteroid-trajectories.php
    migrate-collective-depot-deposits.php
    migrate-detached-container-mannies.php
    migrate-detached-containers-to-database.php
    migrate-deuterium-engine-container-space.php
    migrate-forgotten-mannies.php
    migrate-item-metadata-storage.php
    migrate-manny-blocked-mining-timeouts.php
    migrate-manny-target-container-index.php
    migrate-manny-task-storage.php
    migrate-manny-tasks-to-scheduled-events.php
    migrate-manny-waiting-for-space-timeouts.php
    migrate-message-expected-answers.php
    migrate-mineable-object-stock-schema.php
    migrate-mineable-object-stocks.php
    migrate-mining-admission-locks.php
    migrate-mining-order-locks.php
    migrate-mining-to-terminal-events.php
    migrate-others-alerts.php
    migrate-others-anomaly-alert-ids.php
    migrate-others-combat-schema.php
    migrate-others-fleet-owner.php
    migrate-others-integrity.php
    migrate-others-known-depots.php
    migrate-others-persistence.php
    migrate-others-schema.php
    migrate-others-visited-sectors.php
    migrate-player-last-game-action.php
    migrate-player-others-destruction-counters.php
    migrate-probe-improvements.php
    migrate-probe-item-names.php
    migrate-probe-looting.php
    migrate-probe-missions-to-player.php
    migrate-probe-operations.php
    migrate-reliquary-missions.php
    migrate-reliquary-transport.php
    migrate-scheduler-event-leases.php
    migrate-scheduler-mining-conflicts.php
    migrate-scheduler-storage-recovery.php
    migrate-scut-coverage.php
    migrate-sector-creation-effects-schema.php
    migrate-sector-effect-payload.php
    migrate-sector-storage.php
    migrate-visited-sectors-to-probes.php
    name-generated-asteroids.php
    recall-chris-failed-detachment.php
    recall-failed-container-miners.php
    relink-additional-containers-to-core.php
    relocate-inactive-others-fleet-to-origin.php
    remove-legacy-probe-resource-stocks.php
    repair-storage-containers.php
    requeue-bonsi-missile-preparations.php
    requeue-failed-manny-storage-transactions.php
    requeue-failed-mining-storage-waits.php
    requeue-failed-oracle-container-drop.php
    requeue-failed-others-reservation-events.php
    requeue-mothership-e4-fatal-missile.php
    requeue-mothership-e4-stranded-missiles.php
    reschedule-sonek-return.php
    restore-probe-17.php
    restore-probes-973-974.php
    translate-bonsi-depot-inspection-alert.php
    ✓ • 51ms

## Activity

    $ cat scripts/one-shot-scripts/create-reliquary-mission.php; cat docs/reliquary-transport.md | head -110; cat src/Service/ReliquaryPlacement.php; rg -n 'toAbsolute|fromRelative|relativeToAbsolute' src | head -45
    <?php
    
    declare(strict_types=1);
    
    use VonNeumannGame\AppFactory;
    use VonNeumannGame\Sector\{SectorContentGenerator, SectorCoordinates, SectorFileRepository, SectorService};
    
    require dirname(__DIR__, 2) . '/vendor/autoload.php';
    
    $usage = "Usage: php scripts/one-shot-scripts/create-reliquary-mission.php --source=X:Y:Z [--database-config=PATH --universe=PATH] [--dry-run | --apply --backup=NEW_FILE]\n";
    $args = [];
    foreach (array_slice($argv, 1) as $arg) {
        if ($arg === '--help') { echo $usage; exit; }
        if (!preg_match('/^--(?:(apply|dry-run)|(source|database-config|universe|backup)=(.+))$/D', $arg, $match)) {
            fwrite(STDERR, $usage); exit(2);
        }
        $key = $match[1] ?: $match[2];
        if (isset($args[$key])) { fwrite(STDERR, $usage); exit(2); }
        $args[$key] = $match[3] ?? true;
    }
    if (!preg_match('/^-?\d+:-?\d+:-?\d+$/D', $args['source'] ?? '')
        || isset($args['apply'], $args['dry-run']) || isset($args['apply']) !== isset($args['backup'])
        || isset($args['database-config']) !== isset($args['universe'])) {
        fwrite(STDERR, $usage); exit(2);
    }
    try {
        $root = dirname(__DIR__, 2);
        $factory = new AppFactory($root);
        $config = $factory->appConfig();
        $source = SectorCoordinates::fromKey($args['source']);
        $pdo = $factory->pdo($args['database-config'] ?? null);
        $path = $args['universe'] ?? $config['universePath'];
        $files = new SectorFileRepository(str_starts_with($path, '/') ? $path : $root . '/' . $path);
        $sectors = new SectorService($files, new SectorContentGenerator($factory->universeConfig()), $config['worldSeed'], $pdo);
        $placement = $factory->reliquaryPlacement($pdo, $sectors, $files);
        $destination = $placement->place($source, $args['backup'] ?? null);
        echo (isset($args['apply']) ? 'Placed' : 'Preview'), ' ', $source->toKey(), ' -> ', $destination->toKey(), "\n";
    } catch (Throwable $e) {
        fwrite(STDERR, $e->getMessage() . "\n");
        exit(1);
    }
    # Transport du Reliquaire et interventions des Others
    
    La version 160 relie le scheduler du jeu au gestionnaire Others Control 0.6.0.
    Le scénario conserve un poids de génération nul. Son placement manuel est indépendant du danger.
    
    ## Règles
    
    Le compteur suit le Reliquaire en soute dans chaque secteur admissible. À 6 h, 12 h et 18 h, la probabilité d’intervention est de 25 %. Une préparation annulée conserve le temps cumulé. Le départ effectif termine le séjour. Une transmission sur place conserve les paliers, et le temps hors soute est suspendu. La destination et les trous noirs sont exclus.
    
    Chaque livraison peut subir une attaque par séjour et doit attendre 24 h entre deux engagements. Une seule intervention de mission peut réserver le même secteur. La flotte apparaît dans un secteur voisin libre. Sa cible reste fixe même si le porteur change de secteur. Elle comprend un vaisseau mère et deux à cinq escorteurs auxquels s’ajoute un escorteur par sonde locale admissible. Chaque escorteur emporte un auxiliaire et un missile. La mère emporte six missiles et un auxiliaire par escorteur, dont trois missiles au total pour sa défense.
    
    ## Préparer une instance
    
    1. Sauvegardez la base du jeu. Avant de redémarrer les processus PHP, appliquez la migration du lot 2 au même univers que le lot 1. La simulation est le mode par défaut. La commande crée les six tables du lot, neutralise les anciennes descriptions de mission et conserve la trace des flottes déjà dissoutes. `--init-owner` crée le compte technique sans sonde ni accès interactif. Une collision de nom interrompt l’opération.
    
       ```sh
       php scripts/one-shot-scripts/migrate-reliquary-transport.php --dry-run --init-owner
       php scripts/one-shot-scripts/migrate-reliquary-transport.php --apply --init-owner
       ```
    
    2. Mettez à jour le jeu et ses workers, puis installez le paquet Python 0.6.0 sur l’instance de contrôle correspondante. Redémarrez son API et son superviseur. Cette mise à jour conserve le registre SQLite et les instantanés tactiques v3 existants. La nouvelle stratégie persistante a son propre type d’état.
    3. Renseignez `config/others-control-api.json` à partir de [l’exemple](../config/others-control-api-sample.json). Gardez ce fichier privé. `baseUrl` est l’origine HTTPS fixe, sans chemin. Utilisez `https://others-controls.lan2:8443` pour le développement et une configuration indépendante pour la production. `resolveAddress` peut fixer une IPv4 tout en vérifiant le certificat du nom indiqué. `caFile` désigne l’autorité de confiance. `secret` est le jeton entrant de cette instance du gestionnaire. Ne réutilisez aucun secret entre univers.
    4. Configurez `keyFile` hors dépôt, lisible uniquement par le compte du worker PHP. Créez une seule fois les 32 octets aléatoires de la clé de chiffrement des jetons sortants. Conservez-la pendant toute la durée de vie des envois. PHP CLI doit disposer de cURL et de Sodium.
    
       ```sh
       php -r 'umask(0077); $f=fopen($argv[1],"xb"); if (!$f) exit(1); fwrite($f,random_bytes(32)); fclose($f);' /etc/von-neumann/others-dispatch.key
       php scripts/others-intervention-worker.php --check
       ```
    
    5. Lancez `php scripts/others-intervention-worker.php` sous supervision, séparément du scheduler. L’option `--once` exécute au plus une transition. Les appels HTTP s’effectuent hors transaction. Le contrôle initial utilise une échéance persistante à dix secondes. Les lectures de suivi ont lieu toutes les trente secondes.
    6. Activez `intelligentLife.scenarios.ancestral_reliquary.transport.enabled` dans la configuration de l’univers choisi. Redémarrez le scheduler et le worker pour prendre en compte la configuration. Pour les objets déjà en soute, exécutez au démarrage `php scripts/one-shot-scripts/migrate-reliquary-transport.php --apply --activate`. Le suivi débute à l’activation sans reprendre le temps antérieur. Ramener `enabled` à `false` et redémarrer les processus coupe les nouveaux départs. Laissez le worker actif pour suivre les interventions engagées.
    
    ## Contrôle et fin de mission
    
    Le jeu soumet `attaque_brutale_avec_desengagement` avec une clé d’idempotence et une cible relative à l’origine du propriétaire. Chaque flotte a un jeton distinct pour les quotas. Les droits restent communs au compte. Aucun jeton de pilotage n’est enregistré en clair dans la base.
    
    - Le jeu vérifie `GET /v1/fleets/{fleetId}/directive` dix secondes après le premier envoi. Une directive en file suffit. Une erreur de ce contrôle initial provoque la suppression immédiate de la flotte et la demande d’arrêt à distance. Le prochain palier du même séjour permet de réessayer sans nouveau tirage. Une panne ultérieure du suivi conserve la flotte.
    - À chaque démarrage, le pilote relit la flotte. Une erreur réseau ou un 404 de proxy conserve la réservation. Un `404 others_fleet_gone` sur la lecture de la flotte confirme sa disparition pour son propriétaire. Les identifiants étrangers restent masqués.
    - Le pilote demande `DELETE /api/others/fleets/{fleetId}` avec une clé stable si la mère atteint 15 % d’intégrité, si tous les escorteurs sont perdus, si l’offensive ne peut plus être ravitaillée ou après une heure d’observations sans sonde ni manny sur place. Une interruption des observations remet le compteur à zéro. La stratégie ordinaire reste inchangée.
    - Après le `202`, le jeu termine les trajets et supprime la flotte sans arrivée dans le secteur voisin. Les missiles en vol, les alertes, les résultats des combats et les reçus de commande restent indépendants. Une flotte détruite au combat est clôturée sans repli simulé.
    
    Les contrats détaillés figurent dans [l’API du gestionnaire](openapi-others-control.yaml) et [l’API Others du jeu](openapi-others.yaml).
    <?php
    
    declare(strict_types=1);
    
    namespace VonNeumannGame\Service;
    
    use VonNeumannGame\Database\StorageTransaction;
    use VonNeumannGame\Repository\{ReliquaryRepository, ReliquaryPlacementRepository};
    use VonNeumannGame\Repository\Storage\SectorEffectRepository;
    use VonNeumannGame\Sector\{Planet, SectorContent, SectorCoordinates, SectorFileRepository, SectorGrid, SectorService, Star};
    
    /** Game-master operation only. No generation or write while enumerating candidates. */
    final class ReliquaryPlacement
    {
        public function __construct(
            private readonly ReliquaryRepository $deliveries,
            private readonly ReliquaryPlacementRepository $locations,
            private readonly StorageTransaction $transaction,
            private readonly SectorEffectRepository $effects,
            private readonly SectorEffectService $outbox,
            private readonly SectorService $sectors,
            private readonly SectorFileRepository $files,
        ) {}
    
        public function place(SectorCoordinates $source, ?string $backup = null): SectorCoordinates
        {
            $previous = $this->deliveries->world($source);
            if ($previous) {
                if ($previous['world_role'] !== 'source') { throw new \RuntimeException('Source is already a destination.'); }
                $target = $this->deliveries->destination((int) $previous['delivery_id']);
                if ($backup !== null) { $this->publish([$target, $source]); }
                return $target;
            }
            $this->checkSource($source);
            $target = $this->choose($source);
            if ($backup === null) { return $target; }
    
            $this->transaction->run(function () use ($source, $target, $backup): void {
                $pair = [$source, $target];
                usort($pair, static fn($a, $b) => strcmp($a->toKey(), $b->toKey()));
                foreach ($pair as $sector) {
                    $this->effects->lockSector($sector);
                    if ($this->effects->pendingInSector($sector, currentRead: true)->valid()) {
                        throw new \RuntimeException('Pending sector publication. Retry after publication.');
                    }
                }
                $this->checkSource($source);
                if ($this->excluded($target, 0, true) !== [] || !$this->replaceable($target)) {
                    throw new \RuntimeException('Destination changed. Run a fresh preview.');
                }
    
                $old = $this->files->exists($target) ? $this->files->load($target) : null;
                $stocks = $this->sectors->mineableStocks();
                $locked = $stocks->lockMany($old?->mineableIds() ?? []);
                $this->backup($backup, $source, $target, $locked);
    
                $sender = self::planet('Asteria');
                $recipient = self::planet('Hesperia');
                $this->deliveries->register($source, $sender->getId(), $target, $recipient->getId());
                $star = new Star('star-' . bin2hex(random_bytes(12)), 'Hesper', 'G', 1, 5778, 1, 1);
                if ($old === null) {
                    $now = gmdate('c');
                    $this->sectors->preparePlacedSector(new SectorContent($target, [$star, $recipient], $now, $now, 5, 'manual'));
                } else {
                    $this->sectors->changeObjectsAfterCommit($target, static function (SectorContent $sector) use ($star, $recipient): void {
                        foreach ($sector->getObjects() as $object) { $sector->removeObjectById($object->getId()); }
                        $sector->addObject($star);
                        $sector->addObject($recipient);
                    });
                    foreach (array_keys($locked) as $uid) { $stocks->delete($uid); }
                }
                $this->sectors->changeObjectsAfterCommit($source, static function (SectorContent $sector) use ($sender): void {
                    if ($sector->hasBlackHole()) { throw new \RuntimeException('Source contains a black hole.'); }
                    $sector->addObject($sender);
                });
            });
            $this->publish([$target, $source]);
            return $target;
        }
    
        private static function planet(string $name): Planet
        {
            return new Planet(ReliquaryService::PLANET_PREFIX . bin2hex(random_bytes(12)), $name, 'terrestrial',
                1, 1, true, 0.85, intelligentLife: true);
        }
    
        private function publish(array $pair): void
        {
            foreach ($pair as $sector) {
                foreach ($this->effects->pendingInSector($sector) as $effect) {
                    $this->outbox->deliverAfterCommit((int) $effect['id']);
                }
            }
        }
    
        private function checkSource(SectorCoordinates $source): void
        {
            $content = $this->files->exists($source) ? $this->files->load($source) : $this->sectors->previewGeneration($source);
            if ($content->hasBlackHole()) {
                throw new \RuntimeException('Source contains a black hole.');
            }
        }
    
        private function backup(string $path, SectorCoordinates $source, SectorCoordinates $target, array $stocks): void
        {
            $data = ['mineableStocks' => $stocks];
            foreach ([$source, $target] as $sector) {
                $data['sectors'][$sector->toKey()] = $this->files->exists($sector)
                    ? file_get_contents($this->files->getPath($sector)) : null;
                if ($data['sectors'][$sector->toKey()] === false) { throw new \RuntimeException('Unable to back up sector.'); }
            }
            $json = json_encode($data, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT);
            $stream = fopen($path, 'xb');
            if (!$stream) { throw new \RuntimeException('A new backup path is required.'); }
            try {
                if (fwrite($stream, $json) !== strlen($json) || !fflush($stream) || !fsync($stream)) {
                    throw new \RuntimeException('Incomplete sector backup.');
                }
            } finally { fclose($stream); }
        }
    
        private function choose(SectorCoordinates $source): SectorCoordinates
        {
            for ($distance = 25; ; $distance++) {
                $blocked = $this->excluded($source, $distance);
                foreach (self::shell($source, $distance) as $candidate) {
                    if (!isset($blocked[$candidate->toKey()]) && $this->replaceable($candidate)) { return $candidate; }
                }
            }
        }
    
        /** Partition the six faces by the first axis reaching the Chebyshev radius. */
        public static function shell(SectorCoordinates $center, int $radius): \Generator
        {
            for ($axis = 0; $axis < 3; $axis++) {
                $a = $radius - ($axis > 0 ? 1 : 0);
                $b = $radius - ($axis > 1 ? 1 : 0);
                foreach ([-$radius, $radius] as $fixed) {
                    for ($i = -$a; $i <= $a; $i++) {
                        for ($j = -$b; $j <= $b; $j++) {
                            if (($fixed + $i + $j) % 2 !== 0) { continue; }
                            yield match ($axis) {
                                0 => $center->add($fixed, $i, $j),
                                1 => $center->add($i, $fixed, $j),
                                2 => $center->add($i, $j, $fixed),
                            };
                        }
                    }
                }
            }
        }
    
        /** Batch the whole shell. On apply use current locking reads for the selected destination only. */
        private function excluded(SectorCoordinates $center, int $radius, bool $lock = false): array
        {
            $blocked = [];
            $grid = new SectorGrid();
            foreach ($this->locations->exclusions($center, $radius, $lock) as [$point, $margin]) {
                if (abs($grid->getDistance($center, $point) - $radius) > $margin) { continue; }
                if ($lock) { return [$center->toKey() => true]; }
                $blocked[$point->toKey()] = true;
                for ($r = 1; $r <= $margin; $r++) {
                    foreach (self::shell($point, $r) as $neighbor) { $blocked[$neighbor->toKey()] = true; }
                }
            }
            return $blocked;
        }
    
        private function replaceable(SectorCoordinates $sector): bool
        {
            if (!$this->files->exists($sector)) { return true; }
            $descriptor = $this->files->load($sector)->toDescriptor();
            if ($descriptor['returnToSpaceProgramMaterialDonations'] !== []) { return false; }
            return $this->naturalObjects($descriptor['objects']);
        }
    
        private function naturalObjects(array $data): bool
        {
            if (!empty($data['waypointBookmarks']) || !empty($data['harvestedByOthers'])
                || !empty($data['motorized']) || !empty($data['distinctiveFeature'])) { return false; }
            if (isset($data['type']) && !in_array($data['type'],
                ['star', 'solar_system', 'planet', 'asteroid', 'dust_cloud', 'black_hole'], true)) { return false; }
            foreach ($data as $child) {
                if (is_array($child) && !$this->naturalObjects($child)) { return false; }
            }
            return true;
        }
    }
    src/Service/SectorObservationService.php:194:    public function relativeToAbsolute(Player $player, int $x, int $y, int $z): SectorCoordinates
    src/Http/ApiKernel.php:2537:        $target = $this->observations->relativeToAbsolute($player, (int) $query['x'], (int) $query['y'], (int) $query['z']);
    src/Http/ApiKernel.php:2947:        $target = $this->observations->relativeToAbsolute($player, $data['target']['x'], $data['target']['y'], $data['target']['z']);
    ✓ • 0ms

## Activity

    $ cat src/Service/ReliquaryService.php | head -220; sed -n '187,205p' src/Service/SectorObservationService.php; cat src/Sector/Planet.php | head -195; rg -n 'function (pdo|playerRepository|probeRepository|reliquaryPlacement|sectorService)' src/AppFactory.php; rg -n 'origin_|CREATE TABLE IF NOT EXISTS probes' src/Database/SchemaInitializer.php | head -20
    <?php
    
    declare(strict_types=1);
    
    namespace VonNeumannGame\Service;
    
    use VonNeumannGame\Config\Config;
    use VonNeumannGame\Domain\{Manny, NeumannProbe, Player, ProbeItem, ProbeMessage};
    use VonNeumannGame\I18n\ReliquaryText;
    use VonNeumannGame\Repository\{PlayerRepository, ProbeDamageWarningRepository, ProbeMessageRepository, ReliquaryRepository};
    use VonNeumannGame\Sector\{Planet, PlayerReferenceFrame, SectorContent, SectorCoordinates, SectorDriftingItem, SectorService};
    
    final class ReliquaryService
    {
        public const PLANET_PREFIX = 'reliquary-world-';
    
        public function __construct(
            private readonly ReliquaryRepository $deliveries,
            private readonly ProbeMessageRepository $messages,
            private readonly PlayerRepository $players,
            private readonly ProbeDamageWarningRepository $alerts,
            private readonly SectorService $sectors,
            private readonly array $config,
        ) {}
    
        public function contact(NeumannProbe $probe, Planet $planet, ?int $movementId): void
        {
            $sector = $probe->currentSector;
            $this->deliveries->atSource($sector, $planet->getId(), function (array $delivery) use ($probe, $planet, $movementId, $sector): void {
                $id = (int) $delivery['id'];
                $player = $probe->playerId;
                if ($delivery['status'] === 'failed' || $this->deliveries->participated($id, $player)) { return; }
                $contact = $this->deliveries->contact($id, $player);
                if ($contact === null && !$this->deliveries->destinationReady($id)) { return; }
                if ($contact && ($contact['informed_at'] !== null || $contact['decision'] === 'decline')) { return; }
                if ($contact && $contact['decision'] === 'later'
                    && ($movementId === null || (int) $contact['last_movement_id'] >= $movementId)) { return; }
                if ($delivery['status'] === 'active') {
                    $name = $this->players->findById((int) $delivery['volunteer_id'])?->username ?? '—';
                    $this->send($probe->id, $sector, $planet->getId(), $planet->getName(), sprintf(ReliquaryText::VISITOR, $name));
                    $this->deliveries->recordContact($id, $player, 'informed', $movementId);
                    return;
                }
                if (isset($contact['message_id'])) {
                    $old = $this->messages->findById((int) $contact['message_id']);
                    if ($old?->recipientProbeId === $probe->id || ($old?->recipientProbeId !== null && $movementId === null)) { return; }
                    $this->deliveries->closeForm((int) $contact['message_id']);
                }
                $message = $this->send($probe->id, $sector, $planet->getId(), $planet->getName(), ReliquaryText::OFFER, ReliquaryText::answers('en'));
                $this->deliveries->recordContact($id, $player, 'offered', $movementId, $message->id);
            });
        }
    
        public function reply(Player $player, ProbeMessage $source, string $value, callable $claim): ?array
        {
            return $this->deliveries->atSource($source->sector, $source->senderId, function (array $delivery) use ($player, $source, $value, $claim): ?array {
                $id = (int) $delivery['id'];
                $contact = $this->deliveries->contact($id, $player->id);
                if ($delivery['status'] !== 'available' || !$contact || (int) $contact['message_id'] !== $source->id) { return null; }
                $result = $claim();
                if ($result === null) { return null; }
                $this->deliveries->recordContact($id, $player->id, $value,
                    $contact['last_movement_id'] === null ? null : (int) $contact['last_movement_id']);
                if ($value !== 'accept') { return $result; }
    
                $uid = 'itm_' . bin2hex(random_bytes(12));
                $this->deliveries->launch($id, $player->id, $uid);
                $object = SectorDriftingItem::reliquary($uid, Config::float($this->config, 'manny.cargoCapacity', Manny::CARGO_CAPACITY));
                $this->sectors->changeObjectsAfterCommit($source->sector, static fn(SectorContent $sector) => $sector->addObject($object));
                $relative = (new PlayerReferenceFrame($player->homeSector))->globalToRelative($this->deliveries->destination($id));
                $this->send($source->recipientProbeId, $source->sector, $source->senderId, $source->senderName,
                    sprintf(ReliquaryText::ACCEPTED, '[' . implode(', ', $relative) . ']'));
                $this->alerts->createSectorObjectDetectedAlert($source->recipientProbeId, null, $source->sector, $object->getId(),
                    'drifting_item', ProbeItem::RELIQUARY_NAME,
                    sprintf(ReliquaryText::ALERT, $source->senderName));
    
                foreach ($this->deliveries->openForms($id) as $other) {
                    $this->deliveries->closeForm((int) $other['message_id']);
                    if ($other['recipient_probe_id'] !== null) {
                        $this->send((int) $other['recipient_probe_id'], $source->sector, $source->senderId, $source->senderName,
                            sprintf(ReliquaryText::VISITOR, $player->username));
                        $this->deliveries->recordContact($id, (int) $other['player_id'], 'superseded', null);
                    }
                }
                return $result;
            });
        }
    
        private function send(int $probeId, SectorCoordinates $sector, string $planetId, ?string $name, string $body, array $answers = []): ProbeMessage
        {
            return $this->messages->createForEndpoints(ProbeMessage::ENDPOINT_PLANET, $planetId, $name, null,
                ProbeMessage::ENDPOINT_PROBE, (string) $probeId, null, $probeId, $sector, $body, $answers);
        }
    }
                    'navigationalRisk' => $content->hasBlackHole() ? 'high' : 'unknown',
                    'message' => 'Insufficient sensor accuracy.',
                ],
                $scan,
            );
        }
    
        public function relativeToAbsolute(Player $player, int $x, int $y, int $z): SectorCoordinates
        {
            return (new PlayerReferenceFrame($player->homeSector))->relativeToGlobal($x, $y, $z);
        }
    
        private function residenceSeconds(NeumannProbe $probe): int
        {
            $entered = new \DateTimeImmutable($probe->enteredCurrentSectorAt);
            $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    
            return max(0, $now->getTimestamp() - $entered->getTimestamp());
        }
    <?php
    
    declare(strict_types=1);
    
    namespace VonNeumannGame\Sector;
    
    final class Planet extends UniverseObject
    {
        public function __construct(
            string $id,
            ?string $name,
            private readonly string $category,
            float $mass,
            float $radius,
            private readonly bool $atmosphere,
            private readonly float $habitabilityScore,
            private readonly array $resourceHints = [],
            private readonly bool $intelligentLife = false,
            ?string $description = null,
            array $waypointBookmarks = [],
            private readonly array $resourceAmounts = ['deuterium' => 0.0, 'metals' => 0.0, 'ice' => 0.0, 'carbon_compounds' => 0.0],
            private readonly bool $harvestedByOthers = false,
        ) {
            $unsupported = array_diff(array_keys($resourceAmounts), \VonNeumannGame\Domain\ResourceComposition::TYPES);
            if ($unsupported !== [] || array_diff(\VonNeumannGame\Domain\ResourceComposition::TYPES, array_keys($resourceAmounts)) !== []) {
                throw new \InvalidArgumentException('Planet resourceAmounts must contain exactly the four canonical resource types.');
            }
            parent::__construct($id, $name, UniverseObjectType::Planet, $mass, $radius, $description, $waypointBookmarks);
        }
    
        public function getCategory(): string
        {
            return $this->category;
        }
    
        public function getHabitabilityScore(): float
        {
            return $this->habitabilityScore;
        }
    
        public function hasIntelligentLife(): bool
        {
            return $this->intelligentLife;
        }
    
        public function hasAtmosphere(): bool { return $this->atmosphere; }
        public function getResourceHints(): array { return $this->resourceHints; }
        public function getResourceAmounts(): array { return array_map(static fn(mixed $value): float => round(max(0.0, (float) $value), 4), $this->resourceAmounts); }
        public function wasHarvestedByOthers(): bool { return $this->harvestedByOthers; }
    
        public function withResourceAmounts(array $amounts, ?bool $harvestedByOthers = null, ?bool $intelligentLife = null): self
        {
            return new self($this->getId(), $this->getName(), $this->category, $this->getMass(), $this->getRadius(), $this->atmosphere,
                $this->habitabilityScore, $this->resourceHints, $intelligentLife ?? $this->intelligentLife, $this->getDescription(),
                $this->getWaypointBookmarks(), $amounts, $harvestedByOthers ?? $this->harvestedByOthers);
        }
    
        public function toArray(): array
        {
            return parent::toArray() + [
                'category' => $this->category,
                'atmosphere' => $this->atmosphere,
                'habitabilityScore' => $this->habitabilityScore,
                'intelligentLife' => $this->intelligentLife,
                'resourceHints' => $this->resourceHints,
                'resourceAmounts' => $this->getResourceAmounts(),
                'harvestedByOthers' => $this->harvestedByOthers,
            ];
        }
    
        public static function fromArray(array $data): self
        {
            if (!isset($data['resourceAmounts']) || !is_array($data['resourceAmounts']) || !array_key_exists('harvestedByOthers', $data) || !is_bool($data['harvestedByOthers'])) {
                throw new \InvalidArgumentException('Planet is missing canonical resourceAmounts or harvestedByOthers; run the planet resource migration.');
            }
            return new self(
                (string) $data['id'],
                $data['name'] ?? null,
                (string) $data['category'],
                (float) $data['mass'],
                (float) $data['radius'],
                (bool) $data['atmosphere'],
                (float) $data['habitabilityScore'],
                $data['resourceHints'] ?? [],
                (bool) ($data['intelligentLife'] ?? false),
                $data['description'] ?? null,
                is_array($data['waypointBookmarks'] ?? null) ? $data['waypointBookmarks'] : [],
                $data['resourceAmounts'],
                $data['harvestedByOthers'],
            );
        }
    }
    120:    public function reliquaryPlacement(PDO $pdo, SectorService $sectors, SectorFileRepository $files): \VonNeumannGame\Service\ReliquaryPlacement
    140:    public function pdo(?string $configPath = null, bool $initializeSchema = false): PDO
    85:                origin_sector VARCHAR(96), probes INTEGER, escorts INTEGER, fleet_public_id VARCHAR(96) UNIQUE,
    344:                origin_probe_id INTEGER NULL,
    420:                origin_x INTEGER NOT NULL,
    421:                origin_y INTEGER NOT NULL,
    422:                origin_z INTEGER NOT NULL,
    558:                origin_sector_x INTEGER NOT NULL,
    559:                origin_sector_y INTEGER NOT NULL,
    560:                origin_sector_z INTEGER NOT NULL,
    ✓ • 0ms

## Activity

    $ cat src/Sector/PlayerReferenceFrame.php; sed -n '110,164p' src/AppFactory.php; sed -n '308,365p' src/Database/SchemaInitializer.php; rg -n 'PLANET_PREFIX|reliquary|intelligentLife' src/Service/MissionService.php; head -125 src/Repository/ReliquaryRepository.php
    <?php
    
    declare(strict_types=1);
    
    namespace VonNeumannGame\Sector;
    
    /**
     * Represents a player's or lineage's local reference frame.
     *
     * Currently implements simple translation. Future extensions (rotation/permutation)
     * should be added via composition or subclassing without breaking this interface.
     */
    final class PlayerReferenceFrame
    {
        public function __construct(
            private readonly SectorCoordinates $globalOrigin,
        ) {}
    
        /**
         * Get the global origin of this reference frame.
         */
        public function getGlobalOrigin(): SectorCoordinates
        {
            return $this->globalOrigin;
        }
    
        /**
         * Convert global coordinates to relative coordinates.
         *
         * Result is an array [x, y, z] where each value is the difference
         * from this frame's origin to the given global coordinates.
         *
         * @return array{x: int, y: int, z: int}
         */
        public function globalToRelative(SectorCoordinates $globalCoords): array
        {
            return $globalCoords->subtract($this->globalOrigin);
        }
    
        /**
         * Convert relative coordinates to global coordinates.
         *
         * @throws InvalidSectorCoordinatesException If resulting coordinates are invalid.
         */
        public function relativeToGlobal(int $relX, int $relY, int $relZ): SectorCoordinates
        {
            return $this->globalOrigin->add($relX, $relY, $relZ);
        }
    
        /**
         * Create a reference frame with origin at (0, 0, 0).
         */
        public static function atOrigin(): self
        {
            return new self(SectorCoordinates::origin());
        }
    
        /**
         * Create a reference frame with a specific global origin.
         */
        public static function atGlobalCoordinates(int $x, int $y, int $z): self
        {
            return new self(new SectorCoordinates($x, $y, $z));
        }
    }
            return new \VonNeumannGame\Service\ProbeLootingStorageService(
                new \VonNeumannGame\Service\ProbeLootingAccessService(new NeumannProbeRepository($pdo), new PlayerRepository($pdo),
                    new \VonNeumannGame\Repository\PlayerProbeInspectionRepository($pdo), new StorageContainerRepository($pdo)),
                new \VonNeumannGame\Repository\ProbeLootingStorageRepository($pdo),
                new \VonNeumannGame\Repository\Storage\StorageLockRepository($pdo),
                new \VonNeumannGame\Database\StorageTransaction($pdo, readCommitted: true),
                $this->probeLootingTransferService($pdo),
            );
        }
    
        public function reliquaryPlacement(PDO $pdo, SectorService $sectors, SectorFileRepository $files): \VonNeumannGame\Service\ReliquaryPlacement
        {
            $effects = new \VonNeumannGame\Repository\Storage\SectorEffectRepository($pdo);
            return new \VonNeumannGame\Service\ReliquaryPlacement(
                new \VonNeumannGame\Repository\ReliquaryRepository($pdo),
                new \VonNeumannGame\Repository\ReliquaryPlacementRepository($pdo),
                new \VonNeumannGame\Database\StorageTransaction($pdo, maxAttempts: 1),
                $effects, new \VonNeumannGame\Service\SectorEffectService($effects, new ScheduledEventRepository($pdo), $sectors),
                $sectors, $files,
            );
        }
    
        public function databaseFactory(?string $configPath = null): DatabaseConnectionFactory
        {
            return new DatabaseConnectionFactory(
                DatabaseConfig::fromFile($configPath ?? $this->projectRoot . '/config/database.json'),
                $this->projectRoot,
            );
        }
    
        public function pdo(?string $configPath = null, bool $initializeSchema = false): PDO
        {
            $factory = $this->databaseFactory($configPath);
            $pdo = $factory->create();
            if ($initializeSchema) {
                $factory->initializeSchema($pdo);
            }
    
            return $pdo;
        }
    
        public function apiKernel(?PDO $pdo = null, string $language = 'en'): ApiKernel
        {
            $pdo ??= $this->pdo();
            (new \VonNeumannGame\Repository\StorageMigrationRepository($pdo))->assertReady();
            $appConfig = $this->appConfig();
            $gameplayConfig = $this->gameplayConfig();
            $universeConfig = $this->universeConfig();
            $players = new PlayerRepository($pdo);
            $authMethods = new PlayerAuthRepository($pdo);
            $probes = new NeumannProbeRepository($pdo, $gameplayConfig);
            $scheduledEvents = new ScheduledEventRepository($pdo);
            $mannies = new MannyRepository($pdo, $gameplayConfig, $scheduledEvents);
            $items = new ProbeItemRepository($pdo);
            $improvements = new ProbeImprovementRepository($pdo);
                    kind $text NOT NULL,
                    label $text NOT NULL,
                    sort_order INTEGER NOT NULL,
                    capacity $decimal NOT NULL DEFAULT 1,
                    storage_version INTEGER NOT NULL DEFAULT 1,
                    priority_filter_json TEXT NOT NULL,
                    exclusion_filter_json TEXT NOT NULL,
                    strict_exclusion_filter_json TEXT NOT NULL,
                    created_at $text NOT NULL,
                    updated_at $text NOT NULL,
                    UNIQUE(probe_id, uid),
                    FOREIGN KEY(probe_id) REFERENCES neumann_probes(id)
                )",
                "CREATE INDEX IF NOT EXISTS idx_storage_containers_probe_id ON storage_containers(probe_id)",
                "CREATE TABLE IF NOT EXISTS storage_container_resources (
                    id $id,
                    container_id INTEGER NOT NULL,
                    resource_type $text NOT NULL,
                    amount $decimal NOT NULL DEFAULT 0,
                    reserved_amount $decimal NOT NULL DEFAULT 0,
                    updated_at $text NOT NULL,
                    UNIQUE(container_id, resource_type),
                    FOREIGN KEY(container_id) REFERENCES storage_containers(id)
                )",
                "CREATE INDEX IF NOT EXISTS idx_storage_container_resources_container_id ON storage_container_resources(container_id)",
                "CREATE TABLE IF NOT EXISTS detached_storage_containers (
                    object_id $text PRIMARY KEY,
                    source_container_uid $text NOT NULL,
                    sector_x INTEGER NOT NULL,
                    sector_y INTEGER NOT NULL,
                    sector_z INTEGER NOT NULL,
                    mode $text NOT NULL,
                    status $text NOT NULL DEFAULT 'available',
                    reserved_by_manny_id INTEGER NULL,
                    owner_probe_id INTEGER NOT NULL,
                    owner_player_id INTEGER NOT NULL,
                    origin_probe_id INTEGER NULL,
                    target_object_id $nullableText,
                    name $nullableText,
                    description TEXT NULL,
                    container_kind $text NOT NULL,
                    container_label $text NOT NULL,
                    container_sort_order INTEGER NOT NULL,
                    capacity $decimal NOT NULL,
                    storage_version INTEGER NOT NULL DEFAULT 1,
                    capacity_unit $text NOT NULL,
                    created_at $text NOT NULL,
                    updated_at $text NOT NULL
                )",
                "CREATE INDEX IF NOT EXISTS idx_detached_storage_containers_sector ON detached_storage_containers(sector_x, sector_y, sector_z)",
                "CREATE INDEX IF NOT EXISTS idx_detached_storage_containers_status ON detached_storage_containers(status, reserved_by_manny_id)",
                "CREATE INDEX IF NOT EXISTS idx_detached_storage_containers_source_uid ON detached_storage_containers(source_container_uid)",
                "CREATE INDEX IF NOT EXISTS idx_detached_storage_containers_target ON detached_storage_containers(sector_x, sector_y, sector_z, target_object_id)",
                "CREATE TABLE IF NOT EXISTS detached_storage_container_resources (
                    container_object_id $text NOT NULL,
                    resource_type $text NOT NULL,
                    amount $decimal NOT NULL,
                    reserved_amount $decimal NOT NULL DEFAULT 0,
    71:        private readonly ?ReliquaryService $reliquary = null,
    111:        if (str_starts_with($planet->getId(), ReliquaryService::PLANET_PREFIX)) {
    112:            $this->reliquary?->contact($probe, $planet, $movementId);
    125:        return $this->reliquary?->reply($player, $source, $value, $claim);
    173:            'intelligentLife.scenarios.oracle.queryCooldownSeconds',
    571:                    $minimum = Config::float($this->gameplayConfig, 'intelligentLife.scenarios.oracle.minimumDestinationHabitabilityScore', 0.5);
    629:        $planetData['intelligentLife'] = false;
    1317:        $scenarios = Config::getArray($this->gameplayConfig, 'intelligentLife.scenarios', []);
    <?php
    
    declare(strict_types=1);
    
    namespace VonNeumannGame\Repository;
    
    use PDO;
    use VonNeumannGame\Database\StorageTransaction;
    use VonNeumannGame\Domain\Mission;
    use VonNeumannGame\Sector\SectorCoordinates;
    
    /** The delivery row serializes all contacts and changes of custody across players. */
    final class ReliquaryRepository
    {
        private readonly string $lock;
    
        public function __construct(private readonly PDO $pdo)
        {
            $this->lock = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
        }
    
        private function query(string $sql, array $params): \PDOStatement
        {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
            return $stmt;
        }
    
        public function register(SectorCoordinates $source, string $sender, SectorCoordinates $target, string $recipient): void
        {
            $this->pdo->exec("INSERT INTO reliquary_deliveries(status) VALUES('available')");
            $id = (int) $this->pdo->lastInsertId();
            foreach ([['source', $source, $sender], ['destination', $target, $recipient]] as [$role, $sector, $planet]) {
                $this->query('INSERT INTO reliquary_worlds(delivery_id,world_role,sector_x,sector_y,sector_z,planet_id)
                    VALUES(?,?,?,?,?,?)', [$id, $role, ...array_values($sector->toArray()), $planet]);
            }
        }
    
        public function world(SectorCoordinates $sector): ?array
        {
            return $this->query('SELECT * FROM reliquary_worlds WHERE sector_x=? AND sector_y=? AND sector_z=?',
                array_values($sector->toArray()))->fetch(PDO::FETCH_ASSOC) ?: null;
        }
    
        public function destination(int $id): SectorCoordinates
        {
            $world = $this->query("SELECT * FROM reliquary_worlds WHERE delivery_id=? AND world_role='destination'", [$id])->fetch(PDO::FETCH_ASSOC);
            if (!$world) { throw new \LogicException('Missing sister world.'); }
            return new SectorCoordinates((int) $world['sector_x'], (int) $world['sector_y'], (int) $world['sector_z']);
        }
    
        public function destinationReady(int $id): bool
        {
            $effects = new Storage\SectorEffectRepository($this->pdo);
            return !$effects->pendingInSector($this->destination($id))->valid();
        }
    
        public function atSource(SectorCoordinates $sector, string $planetId, callable $action): mixed
        {
            return (new StorageTransaction($this->pdo))->run(function () use ($sector, $planetId, $action) {
                $world = $this->world($sector);
                if (!$world || $world['planet_id'] !== $planetId || $world['world_role'] !== 'source') { return null; }
                $row = $this->query('SELECT * FROM reliquary_deliveries WHERE id=?' . $this->lock, [$world['delivery_id']])->fetch(PDO::FETCH_ASSOC);
                return $action($row);
            });
        }
    
        public function contact(int $id, int $player): ?array
        {
            return $this->query('SELECT * FROM reliquary_contacts WHERE delivery_id=? AND player_id=?' . $this->lock,
                [$id, $player])->fetch(PDO::FETCH_ASSOC) ?: null;
        }
    
        public function recordContact(int $id, int $player, string $decision, ?int $movement, ?int $message = null): void
        {
            if ($this->contact($id, $player) === null) {
                $this->query('INSERT INTO reliquary_contacts(delivery_id,player_id,decision) VALUES(?,?,?)', [$id, $player, $decision]);
            }
            $this->query('UPDATE reliquary_contacts SET decision=?,last_movement_id=?,message_id=?,informed_at=? WHERE delivery_id=? AND player_id=?',
                [$decision, $movement, $message, in_array($decision, ['informed','superseded','carrier'], true) ? gmdate('c') : null, $id, $player]);
        }
    
        public function closeForm(int $message): void
        {
            $this->query("UPDATE probe_messages SET expected_answers='[]',updated_at=? WHERE id=?", [gmdate('c'), $message]);
        }
    
        public function openForms(int $id): array
        {
            return $this->query('SELECT c.*,m.recipient_probe_id FROM reliquary_contacts c JOIN probe_messages m ON m.id=c.message_id
                WHERE c.delivery_id=? ORDER BY c.player_id' . $this->lock, [$id])->fetchAll(PDO::FETCH_ASSOC);
        }
    
        public function launch(int $id, int $player, string $uid): void
        {
            $now = gmdate('c');
            if ($this->query("UPDATE reliquary_deliveries SET status='active',volunteer_id=?,item_uid=?,accepted_at=?
                    WHERE id=? AND status='available'", [$player, $uid, $now, $id])->rowCount() !== 1) {
                throw new \LogicException('Delivery already claimed.');
            }
            $this->join($id, $player, false);
            $this->recordLocation($uid, 'drifting');
        }
    
        public function participated(int $id, int $player): bool
        {
            return (bool) $this->query('SELECT 1 FROM reliquary_participants WHERE delivery_id=? AND player_id=?' . $this->lock, [$id, $player])->fetchColumn();
        }
    
        private function join(int $id, int $player, bool $carried): void
        {
            $now = gmdate('c');
            $missionId = $this->query('SELECT mission_id FROM reliquary_participants WHERE delivery_id=? AND player_id=?' . $this->lock,
                [$id, $player])->fetchColumn();
            if ($missionId !== false) {
                $this->query("UPDATE probe_missions SET status='active',abandoned_at=NULL,updated_at=? WHERE id=? AND status='abandoned'", [$now, $missionId]);
                $this->query('UPDATE reliquary_participants SET first_carried_at=COALESCE(first_carried_at,?) WHERE mission_id=?', [$now, $missionId]);
                return;
            }
    
            $mission = (new MissionRepository($this->pdo))->create(
                $player, 'first_contact.ancestral_reliquary', 'Le Reliquaire ancestral',
                'Transportez le Reliquaire ancestral jusqu’à la planète sœur.',
                Mission::STEP_ORDER_SEQUENTIAL,
                ['scenario' => 'ancestral_reliquary', 'destinationSector' => $this->destination($id)->toArray()],
    ✓ • 0ms

## Activity

    $ ssh -i /home/gnieark/id_tempkeylnmp -o BatchMode=yes -o ConnectTimeout=6 root@192.168.100.20 'cd /var/www/neumann-probe.tinad.fr && ls -ld *; ps -eo user,comm,args | grep -E '\''[s]cheduler-worker.php|[o]thers-intervention-worker.php'\'' | cut -c1-160; sha256sum src/Service/ReliquaryPlacement.php; php -v | head -1'
    -rw-rw-r--  1 www-data www-data 178173 Dec 30 11:19 CHANGELOG.md
    -rw-r--r--  1 www-data www-data   2726 Jun 10  2026 LICENSE.md
    -rw-r--r--  1 www-data www-data  14091 Sep 14 21:47 README.md
    -rw-r--r--  1 www-data www-data    734 Sep  1 16:43 composer.json
    -rw-r--r--  1 www-data www-data  31342 Jul  2 18:20 composer.lock
    drwxr-xr-x  2 www-data www-data   4096 Dec 28 22:00 config
    drwxr-xr-x  3 www-data www-data   4096 May 31  2026 data
    drwxr-xr-x  2 www-data www-data   4096 Dec 29 10:27 docs
    drwxr-x---  5 www-data www-data   4096 Dec 17 18:40 public
    drwxr-xr-x  4 www-data www-data   4096 Dec 30 11:19 scripts
    drwxr-xr-x 16 www-data www-data   4096 Dec 29 10:27 src
    drwxr-xr-x  2 www-data www-data   4096 Dec 17 18:40 templates
    drwxr-xr-x  3 www-data www-data   4096 Dec 30 11:19 tests
    -rwxr-xr-x  1 www-data www-data   3401 Oct 19 19:41 update-production.sh
    drwxr-xr-x  5 www-data www-data   4096 Dec 31 13:12 var
    drwxr-xr-x  9 www-data www-data   4096 Jun 10  2026 vendor
    www-data php8.4          /usr/bin/php8.4 /var/www/neumann-probe.tinad.fr/scripts/others-intervention-worker.php
    www-data php8.4          /usr/bin/php8.4 /var/www/neumann-probe.tinad.fr/scripts/scheduler-worker.php
    78d1986f65cfb413ec6a4159bdddfef5eed550323c161a02a07230f74481ad90  src/Service/ReliquaryPlacement.php
    PHP 8.4.29 (cli) (built: Dec 17 2026 07:02:15) (NTS)
    ✓ • 129ms

## Activity

    $ sha256sum src/Service/ReliquaryPlacement.php; rg -n 'function (findById|__construct)' src/Repository/{Player,NeumannProbe}Repository.php; rg -n 'function ' src/Sector/{SectorContent,SolarSystem}.php; sed -n '73,122p' src/Service/MissionService.php; rg -n 'ancestral_reliquary' -A10 config/gameplay.json
    78d1986f65cfb413ec6a4159bdddfef5eed550323c161a02a07230f74481ad90  src/Service/ReliquaryPlacement.php
    src/Repository/NeumannProbeRepository.php:17:    public function __construct(
    src/Repository/NeumannProbeRepository.php:85:    public function findById(int $id): ?NeumannProbe
    src/Repository/PlayerRepository.php:13:    public function __construct(private readonly PDO $pdo) {}
    src/Repository/PlayerRepository.php:45:    public function findById(int $id): ?Player
    src/Sector/SolarSystem.php:12:    public function __construct(
    src/Sector/SolarSystem.php:26:    public function getPrimaryStar(): Star
    src/Sector/SolarSystem.php:31:    public function getSecondaryStar(): ?Star
    src/Sector/SolarSystem.php:39:    public function getStars(): array
    src/Sector/SolarSystem.php:47:    public function getOrbitalBodies(): array
    src/Sector/SolarSystem.php:52:    public function withOrbitalBody(OrbitingBody $body): self
    src/Sector/SolarSystem.php:62:    public function toArray(): array
    src/Sector/SolarSystem.php:74:    public static function fromArray(array $data): self
    src/Sector/SectorContent.php:12:    public function hydrateForgottenMannies(array $mannies): void { $this->sqlForgottenMannies = $mannies; }
    src/Sector/SectorContent.php:16:    public function persistedRevision(): ?string { return $this->persistedRevision; }
    src/Sector/SectorContent.php:17:    public function markPersisted(string $revision): void { $this->persistedRevision = $revision; }
    src/Sector/SectorContent.php:18:    public function hydrateGerminationDepots(array $depots): void { $this->sqlDepots = $depots; }
    src/Sector/SectorContent.php:19:    public function hasAppliedEffect(string $id): bool { return isset($this->appliedEffects[$id]); }
    src/Sector/SectorContent.php:20:    public function markEffectApplied(string $id): void { $this->appliedEffects[$id] = true; }
    src/Sector/SectorContent.php:28:    public function __construct(
    src/Sector/SectorContent.php:55:    public function getCoordinates(): SectorCoordinates
    src/Sector/SectorContent.php:60:    public function hasStar(): bool
    src/Sector/SectorContent.php:71:    public function hasBlackHole(): bool
    src/Sector/SectorContent.php:85:    public function getObjects(): array
    src/Sector/SectorContent.php:93:    public function getHiddenDetachedContainers(): array
    src/Sector/SectorContent.php:101:    public function getPlanetDroppedContainers(): array
    src/Sector/SectorContent.php:109:    public function hiddenDetachedContainersForObject(string $objectId): array
    src/Sector/SectorContent.php:118:    public function containersForObject(string $objectId): array
    src/Sector/SectorContent.php:129:    public function planetDroppedContainersForObject(string $objectId): array
    src/Sector/SectorContent.php:137:    public function findObjectById(string $id): ?UniverseObject
    src/Sector/SectorContent.php:167:    public function findDetachedContainerById(string $id): ?SectorDetachedContainer
    src/Sector/SectorContent.php:178:    public function addObject(UniverseObject $object): void
    src/Sector/SectorContent.php:198:    public function addHiddenDetachedContainer(SectorDetachedContainer $container): void
    src/Sector/SectorContent.php:205:    public function addPlanetDroppedContainer(SectorDetachedContainer $container): void
    src/Sector/SectorContent.php:218:    public function hydrateDetachedContainers(array $containers): void
    src/Sector/SectorContent.php:230:    public function hydrateContainersForTargets(array $targetIds, array $containers): void
    src/Sector/SectorContent.php:242:    public function getDetachedContainerChanges(): array
    src/Sector/SectorContent.php:247:    public function markDetachedContainerChangesPersisted(): void
    src/Sector/SectorContent.php:256:    public function ensureReturnToSpaceProgramMaterialCounter(string $planetId, ?string $planetName, array $requirements): array
    src/Sector/SectorContent.php:292:    public function returnToSpaceProgramMaterialCounterForPlanet(string $planetId): ?array
    src/Sector/SectorContent.php:302:    public function returnToSpaceProgramMaterialCounters(): array
    src/Sector/SectorContent.php:310:    public function markReturnToSpaceProgramCompletionMessageSent(string $planetId, ?string $stationAvailableAt = null): void
    src/Sector/SectorContent.php:326:    public function markReturnToSpaceProgramStationActivated(string $planetId, string $stationObjectId): void
    src/Sector/SectorContent.php:346:    public function recordReturnToSpaceProgramMaterialDonation(
    src/Sector/SectorContent.php:383:    public function replaceObject(UniverseObject $replacement): bool
    src/Sector/SectorContent.php:419:    public function replaceObjectAndReferences(string $oldObjectId, UniverseObject $replacement): bool
    src/Sector/SectorContent.php:456:    public function replaceDetachedContainer(SectorDetachedContainer $replacement): bool
    src/Sector/SectorContent.php:470:    public function removeObjectById(string $id): bool
    src/Sector/SectorContent.php:500:    public function removeContainersForObject(string $objectId): void
    src/Sector/SectorContent.php:517:    public function retargetContainers(array $oldObjectIds, string $newObjectId): void
    src/Sector/SectorContent.php:532:    public function findHiddenDetachedContainerById(string $id): ?SectorDetachedContainer
    src/Sector/SectorContent.php:543:    public function removeHiddenDetachedContainerById(string $id): ?SectorDetachedContainer
    src/Sector/SectorContent.php:556:    public function getSource(): string
    src/Sector/SectorContent.php:561:    public function toDescriptor(): array
    src/Sector/SectorContent.php:568:    public static function fromDescriptor(array $data, string $source = 'loaded'): self
    src/Sector/SectorContent.php:574:    public function mapMineables(callable $transform): void
    src/Sector/SectorContent.php:582:    public function mineableIds(): array
    src/Sector/SectorContent.php:586:            MineableDescriptors::map($object->toArray(), static function (array $data) use (&$ids): array {
    src/Sector/SectorContent.php:594:    public function toArray(): array
    src/Sector/SectorContent.php:611:    public static function fromArray(array $data, string $source = 'loaded'): self
    src/Sector/SectorContent.php:635:    private function normalizedMaterialAmounts(array $amounts): array
    src/Sector/SectorContent.php:657:    private function remainingMaterialAmounts(array $requirements, array $totals): array
    src/Sector/SectorContent.php:670:    private function replaceObjectInSystem(SolarSystem $system, UniverseObject $replacement): ?SolarSystem
    src/Sector/SectorContent.php:713:    private function replaceObjectInSystemById(SolarSystem $system, string $oldObjectId, UniverseObject $replacement): ?SolarSystem
    src/Sector/SectorContent.php:753:    private function removeObjectFromSystem(SolarSystem $system, string $objectId): ?SolarSystem
    src/Sector/SectorContent.php:774:    private function addDetachedContainerToCanonicalCollection(SectorDetachedContainer $container): void
    src/Sector/SectorContent.php:793:    private function removeDetachedContainerFromAllCollections(string $id): ?SectorDetachedContainer
    src/Sector/SectorContent.php:801:    private function removeDetachedContainersFromAllCollections(string $id): array
    src/Sector/SectorContent.php:814:    private function removeDetachedContainersFrom(array &$containers, string $id): array
    src/Sector/SectorContent.php:831:    private function removeDetachedContainerFrom(array &$containers, string $id): ?SectorDetachedContainer
    src/Sector/SectorContent.php:836:    private function mergeDetachedContainer(SectorDetachedContainer $existing, SectorDetachedContainer $replacement): SectorDetachedContainer
    src/Sector/SectorContent.php:865:    private function mergeDetachedContainerPayload(array $existingPayload, array $replacementPayload): array
    src/Sector/SectorContent.php:888:    private function touch(): void
    
        /**
         * @return array<Mission>
         */
        public function activeMissionsForPlayer(int $playerId): array
        {
            return $this->missions->activeForPlayer($playerId);
        }
    
        /**
         * @param array<string, mixed> $metadata
         * @param array<string, mixed>|null $createdByEvent
         * @param list<array{uid?:string,title:string,description?:?string,metadata?:array<string,mixed>}> $steps
         */
        public function startMission(
            NeumannProbe $probe,
            string $type,
            string $title,
            ?string $description = null,
            string $stepOrder = Mission::STEP_ORDER_FREE,
            array $metadata = [],
            ?array $createdByEvent = null,
            array $steps = [],
            ?string $uid = null,
        ): Mission {
            $stepOrder = in_array($stepOrder, [Mission::STEP_ORDER_FREE, Mission::STEP_ORDER_SEQUENTIAL], true)
                ? $stepOrder
                : Mission::STEP_ORDER_FREE;
    
            return $this->missions->create($probe->playerId, $type, $title, $description, $stepOrder, $metadata, $createdByEvent, $steps, $uid);
        }
    
        public function startIntelligentLifeScenario(
            NeumannProbe $probe,
            SectorCoordinates $sector,
            Planet $planet,
            ?int $movementId = null,
        ): ?Mission {
            if (str_starts_with($planet->getId(), ReliquaryService::PLANET_PREFIX)) {
                $this->reliquary?->contact($probe, $planet, $movementId);
                return null;
            }
            $scenario = $this->selectIntelligentLifeScenario($probe, $sector, $planet);
            return match ($scenario) {
                self::SCENARIO_RETURN_TO_SPACE_PROGRAM => $this->startReturnToSpaceProgram($probe, $sector, $planet, $movementId),
                self::SCENARIO_ORACLE => $this->startOracle($probe, $sector, $planet, $movementId),
                default => null,
            };
        }
    
    180:      "ancestral_reliquary": {
    181-        "weight": 0,
    182-        "transport": {
    183-          "enabled": false,
    184-          "intervalSeconds": 21600,
    185-          "probabilityPercent": 25,
    186-          "cooldownSeconds": 86400
    187-        }
    188-      },
    189-      "oracle": {
    190-        "weight": 20,
    ✓ • 0ms

## Activity

    $ ssh -i /home/gnieark/id_tempkeylnmp -o BatchMode=yes -o ConnectTimeout=6 root@192.168.100.20 'cd /var/www/neumann-probe.tinad.fr && runuser -u www-data -- php <<'\''VNGPHP'\''
        <?php
        use VonNeumannGame\AppFactory;
        use VonNeumannGame\Sector\{SectorContentGenerator, SectorCoordinates, SectorFileRepository, SectorService, PlayerReferenceFrame, Planet, SectorContent};
        use VonNeumannGame\Repository\{NeumannProbeRepository,PlayerRepository,ReliquaryRepository};
        require '\''vendor/autoload.php'\'';
        $root=getcwd();
        $factory = new AppFactory($root);
        $config = $factory->appConfig();
        $g=$factory->gameplayConfig();
        $pdo=$factory->pdo();
        $probe=(new NeumannProbeRepository($pdo,$g))->findById(700);
        $player=(new PlayerRepository($pdo))->findById($probe->playerId);
        $frame=new PlayerReferenceFrame($player->homeSector);
        $source=$frame->relativeToGlobal(1,4,9);
        $path=$config['\''universePath'\''];
        $files=new SectorFileRepository(str_starts_with($path, '\''/'\'') ? $path : $root . '\''/'\'' . $path);
        $sectors=new SectorService($files,new SectorContentGenerator($factory->universeConfig()),$config['\''worldSeed'\''],$pdo);
        $repo=new ReliquaryRepository($pdo);
        $placement=$factory->reliquaryPlacement($pdo,$sectors,$files);
        $content=$files->exists($source)?$files->load($source):$sectors->previewGeneration($source);
        echo json_encode(['\''relative'\''=>$frame->globalToRelative($source),'\''current'\''=>$frame->globalToRelative($probe->currentSector),'\''exists'\''=>$files->exists($source),'\''world'\''=>$repo->world($source)['\''world_role'\'']??null,'\''transport'\''=>$g['\''intelligentLife'\'']['\''scenarios'\'']['\''ancestral_reliquary'\'']['\''transport'\'']]),PHP_EOL;
        function inspectObjects($data){
         if(isset($data['\''type'\''],$data['\''id'\''])) {echo json_encode(array_intersect_key($data,array_flip(['\''type'\'','\''id'\'','\''name'\'','\''category'\'','\''habitabilityScore'\'','\''intelligentLife'\'','\''harvestedByOthers'\'','\''atmosphere'\'','\''waypointBookmarks'\'','\''resourceAmounts'\'']))),PHP_EOL;}
         foreach($data as $row){if(is_array($row))inspectObjects($row);}
        }
        inspectObjects($content->toArray()['\''objects'\'']);
        $target=$placement->place($source);
        echo '\''destination exists='\'',(int)$files->exists($target),PHP_EOL;
        VNGPHP'
    {"relative":{"x":1,"y":4,"z":9},"current":{"x":2,"y":3,"z":9},"exists":true,"world":null,"transport":{"enabled":false,"intervalSeconds":21600,"probabilityPercent":25,"cooldownSeconds":86400}}
    {"id":"971d15db289546d376cc","name":"System d2d521","type":"solar_system"}
    {"id":"f7858b00e1c1338c4855","name":null,"type":"star"}
    {"id":"8b355d432be753fe2710","name":null,"type":"planet","category":"rocky","atmosphere":true,"habitabilityScore":0.009118,"intelligentLife":false,"resourceAmounts":{"deuterium":1512.5412,"metals":104301.6471,"ice":10674.2436,"carbon_compounds":26459.0837},"harvestedByOthers":false}
    {"id":"bfc5a2062c2600b7d1d3","name":null,"type":"planet","category":"rocky","atmosphere":true,"habitabilityScore":0.011186,"intelligentLife":false,"resourceAmounts":{"deuterium":9966.9964,"metals":657038.234,"ice":68288.7474,"carbon_compounds":197425.7481},"harvestedByOthers":false}
    destination exists=0
    ✓ • 2.55s

## Assistant

Le secteur `1:4:9` contient deux planètes sans vie intelligente. Le script standard ajouterait une troisième planète. Je vais l’adapter pour convertir celle qui a le meilleur score d’habitabilité et conserver ses ressources. J’ai aussi constaté que les interventions des Others du lot 2 sont désactivées en production. Je laisse ce réglage global inchangé.

## Activity

    $ ssh -i /home/gnieark/id_tempkeylnmp -o BatchMode=yes -o ConnectTimeout=6 root@192.168.100.20 'hostname; ls -la /var/www; find /var/www /srv /opt /home -name create-reliquary-mission.php 2>/dev/null; ps -eo user,comm,args | grep -E '\''[s]cheduler-worker.php|[o]thers-intervention-worker.php'\'' | cut -c1-160'
    lnmp2
    total 64
    drwxr-xr-x 15 www-data www-data 4096 Dec 28 22:01 .
    drwxr-xr-x 12 root     root     4096 Oct 14 10:44 ..
    -rw-------  1 www-data www-data 1444 Dec 17 16:43 .bash_history
    drwx------  2 www-data www-data 4096 Oct 19 09:32 .ssh
    drwxr-x--- 24 www-data www-data 4096 Dec  8  2025 blog-du-grouik.tinad.fr
    drwxr-x--- 15 www-data www-data 4096 Oct 22 11:09 cloud.tinad.fr
    drwxr-x---  5 www-data www-data 4096 Apr 18  2018 curieuxmouvement.tinad.fr
    drwxr----- 12 www-data www-data 4096 Dec  8  2025 dotclear
    drwxr-xr-x  2 www-data www-data 4096 Oct 14 10:44 html
    drwxr-xr-x 13 www-data www-data 4096 May 30  2026 jdr.tinad.fr
    drwxr-x--- 13 www-data www-data 4096 May 22  2024 matomo.tinad.fr
    drwxr-xr-x 13 www-data www-data 4096 Dec 30 11:19 neumann-probe.tinad.fr
    drwxr-x---  6 www-data www-data 4096 Apr  7  2025 qcm.tinad.fr
    drwxr-xr-x 14 www-data www-data 4096 Nov 22  2024 simplePad
    drwxr-x---  2 www-data www-data 4096 Jun 15  2026 tinad.fr
    drwxr-x---  7 www-data www-data 4096 Apr 20  2022 www.ventresmous.fr
    /var/www/neumann-probe.tinad.fr/scripts/one-shot-scripts/create-reliquary-mission.php
    www-data php8.4          /usr/bin/php8.4 /var/www/neumann-probe.tinad.fr/scripts/others-intervention-worker.php
    www-data php8.4          /usr/bin/php8.4 /var/www/neumann-probe.tinad.fr/scripts/scheduler-worker.php
    ✓ • 1m 13s

## Activity

    $ sed -n '415,455p;713,752p' src/Sector/SectorContent.php; cat src/Sector/MineableDescriptors.php | head -135; rg -n 'intelligentLife|IntelligentLife|reliquary' src/Service/{ProbeMovementService,SectorObservationService}.php; rg -n 'function (changeObjectsAfterCommit|preparePlacedSector|.*ffect|.*Objects)' src/Sector/SectorService.php; rg -n 'ancestral_reliquary.transport|transport.enabled' src; cat src/Sector/OrbitingBody.php | head -110; rg -n 'CREATE TABLE IF NOT EXISTS (manny|probe_mission|probe_messages|.*mining)|target_object_id|planet_id' src/Database/SchemaInitializer.php
    
            return false;
        }
    
        public function replaceObjectAndReferences(string $oldObjectId, UniverseObject $replacement): bool
        {
            $replaced = false;
            foreach ($this->objects as $index => $object) {
                if ($object->getId() === $oldObjectId) {
                    $this->objects[$index] = $replacement;
                    $replaced = true;
                    break;
                }
                if ($object instanceof SolarSystem) {
                    $updatedSystem = $this->replaceObjectInSystemById($object, $oldObjectId, $replacement);
                    if ($updatedSystem !== null) {
                        $this->objects[$index] = $updatedSystem;
                        $replaced = true;
                        break;
                    }
                }
            }
            if (!$replaced) {
                return false;
            }
    
            foreach (['detachedContainers', 'hiddenDetachedContainers', 'planetDroppedContainers'] as $collectionName) {
                foreach ($this->{$collectionName} as $index => $container) {
                    if ($container->getTargetObjectId() !== $oldObjectId) {
                        continue;
                    }
                    $updated = $container->withTargetObjectId($replacement->getId());
                    $this->{$collectionName}[$index] = $updated;
                    $this->detachedContainerChanges[$updated->getId()] = $updated;
                }
            }
            $this->touch();
    
            return true;
        }
    
        private function replaceObjectInSystemById(SolarSystem $system, string $oldObjectId, UniverseObject $replacement): ?SolarSystem
        {
            $primaryStar = $system->getPrimaryStar();
            $secondaryStar = $system->getSecondaryStar();
            $updatedBodies = [];
            $replaced = false;
    
            if ($replacement instanceof Star && $primaryStar->getId() === $oldObjectId) {
                $primaryStar = $replacement;
                $replaced = true;
            }
            if ($replacement instanceof Star && $secondaryStar !== null && $secondaryStar->getId() === $oldObjectId) {
                $secondaryStar = $replacement;
                $replaced = true;
            }
            foreach ($system->getOrbitalBodies() as $body) {
                if ($body->getObject()->getId() === $oldObjectId) {
                    $updatedBodies[] = new OrbitingBody($replacement, $body->getOrbit());
                    $replaced = true;
                } else {
                    $updatedBodies[] = $body;
                }
            }
            if (!$replaced) {
                return null;
            }
    
            return new SolarSystem(
                $system->getId(),
                $system->getName(),
                $primaryStar,
                $secondaryStar,
                $updatedBodies,
                $system->getMass(),
                $system->getRadius(),
                $system->getDescription(),
                $system->getWaypointBookmarks(),
            );
        }
    
    <?php
    
    declare(strict_types=1);
    
    namespace VonNeumannGame\Sector;
    
    use VonNeumannGame\Domain\MineableResourceAmounts;
    
    /** The persisted representation never owns stocks, including exhausted sources. */
    final class MineableDescriptors
    {
        public static function covers(array $object): bool
        {
            return ($object['type'] ?? null) === 'asteroid'
                || (($object['type'] ?? null) === 'dormant_construct'
                    && ($object['subtype'] ?? null) === DormantConstruct::SUBTYPE_OTHERS_MOTHERSHIP_WRECK);
        }
    
        public static function descriptor(array $data): array
        {
            return self::map($data, static function (array $object): array {
                unset($object['resourceAmounts']);
                return $object;
            });
        }
    
        /** Decode only canonical descriptors. No JSON stock or mass reconstruction. */
        public static function decode(array $data): array
        {
            return self::map($data, static function (array $object): array {
                if (array_key_exists('resourceAmounts', $object)) {
                    throw new SectorStorageException('Mineable JSON stocks require the explicit stock migration.');
                }
                $object['resourceAmounts'] = MineableResourceAmounts::zero();
                return $object;
            });
        }
    
        /** Traverse object trees, including solar systems and nested orbital bodies. */
        public static function map(array $data, callable $transform): array
        {
            if (self::covers($data)) { return $transform($data); }
            if (($data['type'] ?? null) === 'manny' && ($data['state'] ?? null) === 'forgotten') {
                throw new SectorStorageException('Forgotten Manny JSON presence requires explicit migration.');
            }
            foreach ($data as $key => $value) {
                if (is_array($value)) { $data[$key] = self::map($value, $transform); }
            }
            return $data;
        }
    }
    src/Service/ProbeMovementService.php:241:            $this->createIntelligentLifeAlerts($probe, $movement);
    src/Service/ProbeMovementService.php:244:            $this->startIntelligentLifeScenarios($probe, $movement, $alreadyVisited);
    src/Service/ProbeMovementService.php:296:    public function ensureCurrentSectorIntelligentLifeScenarios(NeumannProbe $probe): void
    src/Service/ProbeMovementService.php:304:        foreach ($this->intelligentLifePlanets($sector->getObjects()) as $planet) {
    src/Service/ProbeMovementService.php:305:            $this->missions->startIntelligentLifeScenario($probe, $probe->currentSector, $planet, null);
    src/Service/ProbeMovementService.php:487:    private function createIntelligentLifeAlerts(NeumannProbe $probe, ProbeMovement $movement): void
    src/Service/ProbeMovementService.php:494:        foreach ($this->intelligentLifePlanets($sector->getObjects()) as $planet) {
    src/Service/ProbeMovementService.php:500:            $this->damageWarnings->createIntelligentLifeAlert(
    src/Service/ProbeMovementService.php:511:    private function startIntelligentLifeScenarios(NeumannProbe $probe, ProbeMovement $movement, bool $alreadyVisited): void
    src/Service/ProbeMovementService.php:518:        foreach ($this->intelligentLifePlanets($sector->getObjects()) as $planet) {
    src/Service/ProbeMovementService.php:520:            $this->missions->startIntelligentLifeScenario($probe, $movement->target, $planet, $movement->id);
    src/Service/ProbeMovementService.php:579:    private function intelligentLifePlanets(array $objects): array
    src/Service/ProbeMovementService.php:583:            if ($object instanceof Planet && $object->hasIntelligentLife()) {
    src/Service/ProbeMovementService.php:591:                    if ($bodyObject instanceof Planet && $bodyObject->hasIntelligentLife()) {
    src/Service/SectorObservationService.php:307:                $data['intelligentLife'] = $object->hasIntelligentLife();
    src/Service/SectorObservationService.php:436:    private function intelligentLifePlanets(array $objects): array
    src/Service/SectorObservationService.php:440:            if ($object instanceof Planet && $object->hasIntelligentLife()) {
    src/Service/SectorObservationService.php:447:                    if ($bodyObject instanceof Planet && $bodyObject->hasIntelligentLife()) {
    src/Service/SectorObservationService.php:509:                $target['intelligentLife'] = $object->hasIntelligentLife();
    src/Service/SectorObservationService.php:563:            $target['intelligentLife'] = $object->hasIntelligentLife();
    src/Service/SectorObservationService.php:601:        if (!$object instanceof Planet || !$object->hasIntelligentLife()) {
    96:    public function applySectorEffect(SectorCoordinates $coordinates, string $operationId, string $type, string $objectId, array $payload): void
    244:    public function getSectorForEffects(SectorCoordinates $coordinates): SectorContent
    262:    public function preparePlacedSector(SectorContent $sector): void
    310:    public function changeObjectsAfterCommit(SectorCoordinates $coordinates, callable $change): mixed
    <?php
    
    declare(strict_types=1);
    
    namespace VonNeumannGame\Sector;
    
    final class OrbitingBody
    {
        public function __construct(
            private readonly UniverseObject $object,
            private readonly OrbitDescriptor $orbit,
        ) {}
    
        public function getObject(): UniverseObject
        {
            return $this->object;
        }
    
        public function getOrbit(): OrbitDescriptor
        {
            return $this->orbit;
        }
    
        public function toArray(): array
        {
            return [
                'object' => $this->object->toArray(),
                'orbit' => $this->orbit->toArray(),
            ];
        }
    
        public static function fromArray(array $data): self
        {
            return new self(
                UniverseObject::fromArray($data['object']),
                OrbitDescriptor::fromArray($data['orbit']),
            );
        }
    }
    51:        $sql = "CREATE TABLE IF NOT EXISTS manny_task_recoveries (
    117:                planet_id VARCHAR(96) NOT NULL UNIQUE,
    345:                target_object_id $nullableText,
    360:            "CREATE INDEX IF NOT EXISTS idx_detached_storage_containers_target ON detached_storage_containers(sector_x, sector_y, sector_z, target_object_id)",
    446:            "CREATE TABLE IF NOT EXISTS probe_messages (
    487:            "CREATE TABLE IF NOT EXISTS probe_missions (
    508:            "CREATE TABLE IF NOT EXISTS probe_mission_steps (
    568:                target_object_id $nullableText,
    618:            "CREATE TABLE IF NOT EXISTS manny_tasks (
    629:                target_object_id $nullableText,
    646:            "CREATE TABLE IF NOT EXISTS manny_task_consumed_items (
    968:                target_object_id $caseSensitiveText NOT NULL,
    1248:        $sql = "CREATE TABLE IF NOT EXISTS mining_admission_locks (object_id $identity NOT NULL PRIMARY KEY)";
    1256:        $sql = "CREATE TABLE IF NOT EXISTS mining_order_locks (
    ✓ • 0ms

## Activity

    $ sed -n '303,394p;96,166p' src/Sector/SectorService.php; sed -n '511,523p' src/Service/ProbeMovementService.php; rg -n 'ancestral_reliquary|function enabled' src/{Service,Repository} | head -55; sed -n '547,574p;618,644p;955,975p' src/Database/SchemaInitializer.php; cat src/Repository/ReliquaryPlacementRepository.php | head -108; cat src/Sector/UniverseObject.php | head -110
        public function applySectorEffect(SectorCoordinates $coordinates, string $operationId, string $type, string $objectId, array $payload): void
        {
            if ($type === 'create_sector') {
                $this->repository->publishCreation($coordinates, $operationId, $payload);
                return;
            }
            if (!$this->repository->exists($coordinates)) { throw new SectorStorageException('Publish sector creation before its object effects.'); }
            $this->repository->mutate($coordinates, static function (SectorContent $sector) use ($operationId, $type, $objectId, $payload): void {
                SectorEffect::apply($sector, $operationId, $type, $objectId, $payload);
            });
        }
    
        public function addDriftingItem(SectorCoordinates $coordinates, string $operationId, string $itemType, string $name, float $containerSpace): SectorDriftingItem
        {
            $this->getOrCreateSector($coordinates);
            $objectId = SectorDriftingItem::objectIdForItemType($itemType);
            $result = null;
            $this->repository->mutate($coordinates, static function (SectorContent $sector) use ($operationId, $objectId, $itemType, $name, $containerSpace, &$result): void {
                $existing = $sector->findObjectById($objectId);
                if ($sector->hasAppliedEffect($operationId)) {
                    if (!$existing instanceof SectorDriftingItem) { throw new \LogicException('Applied drifting item effect has no sector object.'); }
                    $result = $existing;
                    return;
                }
                if ($existing !== null && !$existing instanceof SectorDriftingItem) { throw new \LogicException('Drifting item identifier is already occupied.'); }
                $result = $existing instanceof SectorDriftingItem
                    ? $existing->withQuantity($existing->getQuantity() + 1)
                    : new SectorDriftingItem($objectId, $name, $itemType, 1, $containerSpace);
                if ($existing instanceof SectorDriftingItem) { $sector->replaceObject($result); }
                else { $sector->addObject($result); }
                $sector->markEffectApplied($operationId);
            });
            return $result ?? throw new \LogicException('Drifting item was not created.');
        }
    
        public function reserveDetachedContainer(string $objectId, int $mannyId): bool
        {
            return $this->detachedContainers?->reserve($objectId, $mannyId) ?? false;
        }
    
        public function releaseDetachedContainerReservation(string $objectId, int $mannyId): bool
        {
            return $this->detachedContainers?->releaseReservation($objectId, $mannyId) ?? false;
        }
    
        public function reservedDetachedContainer(string $objectId, int $mannyId): ?SectorDetachedContainer
        {
            return $this->detachedContainers?->findReservedByObjectId($objectId, $mannyId);
        }
    
        public function deleteDetachedContainer(string $objectId): bool
        {
            return $this->detachedContainers?->delete($objectId) ?? false;
        }
    
        public function lockMiningDestination(SectorCoordinates $sector, string $objectId): float
        {
            return ($this->detachedContainers ?? throw new \LogicException('Detached storage repository required.'))->lockMiningDestination($sector, $objectId);
        }
    
        public function creditMiningDestination(SectorCoordinates $sector, string $objectId, array $amounts): void
        {
            ($this->detachedContainers ?? throw new \LogicException('Detached storage repository required.'))->creditMiningDestination($sector, $objectId, $amounts);
        }
    
        public function recordDetachedContainerDiscovery(string $objectId, int $playerId): void
        {
            ($this->detachedContainers ?? throw new \LogicException('Detached storage repository required.'))->recordDiscovery($objectId, $playerId);
        }
    
        /**
            if ($object->getState() !== SectorManny::STATE_ABANDONED) { throw new \InvalidArgumentException('Only abandoned Mannies have a persistent descriptor.'); }
            $this->changeObjectsAfterCommit($coordinates, static function (SectorContent $sector) use ($object): void {
                if (!$sector->replaceObject($object)) { $sector->addObject($object); }
            });
        }
    
        /** Rare structural changes join the caller transaction; no file write before commit. */
        public function changeObjectsAfterCommit(SectorCoordinates $coordinates, callable $change): mixed
        {
            return $this->effects->withSectorLock($coordinates, function () use ($coordinates, $change): mixed {
                $changes = new \VonNeumannGame\Service\OthersSectorService($this->effects, $this->outbox, $this);
                $sector = $changes->getOrCreateSector($coordinates);
                $result = $change($sector);
                $changes->saveSector($sector);
                return $result;
            });
        }
    
        /** Structural decisions may compose committed intentions; public presence still comes from the file.
         * Source locks are shared with mining and held through the caller's commit. Hydrate from the
         * locking read, not a repeatable-read snapshot taken before a concurrent debit committed.
         */
        public function changeMineablesAfterCommit(SectorCoordinates $coordinates, array $sourceIds, callable $change): mixed
        {
            return $this->changeObjectsAfterCommit($coordinates, function (SectorContent $sector) use ($coordinates, $sourceIds, $change): mixed {
                $stocks = $this->stocks->lockMany($sourceIds);
                if ($this->detachedContainers !== null) {
                    $sector->hydrateContainersForTargets($sourceIds, $this->detachedContainers->lockAttachedToTargets($coordinates, $sourceIds));
                }
                $sector->mapMineables(static function (array $object) use ($stocks): array {
                    if (isset($stocks[$object['id']])) { $object['resourceAmounts'] = $stocks[$object['id']]['amounts']; }
                    return $object;
                });
                return $change($sector);
            });
        }
    
        /** Explicit creation only; generic sector saves never create or reset SQL stocks. */
        public function createMineable(SectorCoordinates $coordinates, string $operation, Asteroid|DormantConstruct $object): UniverseObject
        {
            if (!MineableDescriptors::covers($object->toArray())) { throw new \InvalidArgumentException('Object is outside the SQL stock scope.'); }
            $result = $this->effects->withSectorLock($coordinates, function () use ($coordinates, $operation, $object): UniverseObject {
                $existing = $this->effects->findByOperation($operation);
                if ($existing !== null) {
                    if ($existing['effect_type'] !== 'add_object'
                        || (int) $existing['sector_x'] !== $coordinates->getX()
                        || (int) $existing['sector_y'] !== $coordinates->getY()
                        || (int) $existing['sector_z'] !== $coordinates->getZ()) {
                        throw new \LogicException('Creation operation is already attributed to another publication.');
                    }
                    return UniverseObject::fromDescriptor(json_decode($existing['payload_json'], true, 512, JSON_THROW_ON_ERROR));
                }
                if (!$this->repository->exists($coordinates)) { $this->prepareCreation($coordinates); }
                $data = $object->toArray();
                $data['id'] = $this->stocks->create($operation, $data['id'], $data['resourceAmounts']);
                $id = $this->outbox->enqueue($operation, $coordinates, 'add_object', $data['id'], MineableDescriptors::descriptor($data), gmdate('c'));
                $this->deliverWhenCommitted($id);
                return UniverseObject::fromArray($data);
            });
            return $result->withResourceAmounts($this->stocks->find($result->getId())['amounts']);
        }
    
        /**
         * @return array<SectorContent>
         */
        private function loadExistingNeighbors(SectorCoordinates $coordinates): array
        {
            $neighbors = [];
            foreach ($this->grid->getNeighbors($coordinates) as $neighbor) {
                if ($this->repository->exists($neighbor)) {
                    $neighbors[] = $this->repository->load($neighbor);
                }
            }
    
            return $neighbors;
        }
    }
        private function startIntelligentLifeScenarios(NeumannProbe $probe, ProbeMovement $movement, bool $alreadyVisited): void
        {
            if ($this->sectors === null || $this->missions === null) {
                return;
            }
    
            $sector = $this->sectors->getOrCreateSector($movement->target);
            foreach ($this->intelligentLifePlanets($sector->getObjects()) as $planet) {
                if ($alreadyVisited && !str_starts_with($planet->getId(), ReliquaryService::PLANET_PREFIX)) { continue; }
                $this->missions->startIntelligentLifeScenario($probe, $movement->target, $planet, $movement->id);
            }
        }
    
    src/Repository/TransportRepository.php:72:            JOIN reliquary_transport_stays s ON s.current_delivery=d.id WHERE i.container_object_id=? AND i.type='ancestral_reliquary'
    src/Repository/ReliquaryRepository.php:122:            $player, 'first_contact.ancestral_reliquary', 'Le Reliquaire ancestral',
    src/Repository/ReliquaryRepository.php:125:            ['scenario' => 'ancestral_reliquary', 'destinationSector' => $this->destination($id)->toArray()],
                    FOREIGN KEY(probe_id) REFERENCES neumann_probes(id),
                    FOREIGN KEY(movement_id) REFERENCES probe_movements(id)
                )",
                "CREATE INDEX IF NOT EXISTS idx_probe_damage_warnings_probe_status ON probe_damage_warnings(probe_id, status, created_at)",
                "CREATE INDEX IF NOT EXISTS idx_probe_damage_warnings_movement ON probe_damage_warnings(movement_id)",
                "CREATE TABLE IF NOT EXISTS asteroid_trajectories (
                    id $id,
                    uid $text NOT NULL UNIQUE,
                    asteroid_id $text NOT NULL,
                    mode $text NOT NULL,
                    status $text NOT NULL,
                    origin_sector_x INTEGER NOT NULL,
                    origin_sector_y INTEGER NOT NULL,
                    origin_sector_z INTEGER NOT NULL,
                    current_sector_x INTEGER NOT NULL,
                    current_sector_y INTEGER NOT NULL,
                    current_sector_z INTEGER NOT NULL,
                    direction_x INTEGER NULL,
                    direction_y INTEGER NULL,
                    direction_z INTEGER NULL,
                    launcher_probe_id INTEGER NULL,
                    target_object_id $nullableText,
                    target_probe_id INTEGER NULL,
                    target_speed_c $decimal NULL,
                    asteroid_mass_earth $decimal NOT NULL,
                    star_mass_solar $decimal NULL,
                    acceleration_started_at $nullableText,
                    acceleration_ends_at $nullableText,
                "CREATE TABLE IF NOT EXISTS manny_tasks (
                    id $id,
                    manny_id INTEGER NOT NULL UNIQUE,
                    scheduled_event_id INTEGER NOT NULL UNIQUE,
                    task_type $text NOT NULL,
                    recipe $nullableText,
                    crafting_run_id $nullableText,
                    resource_type $nullableText,
                    target_amount $decimal NULL,
                    extracted_amount $decimal NULL,
                    object_id $nullableText,
                    target_object_id $nullableText,
                    target_container_id $nullableText,
                    source_container_id $nullableText,
                    destination_container_id $nullableText,
                    target_probe_id INTEGER NULL,
                    relay_id INTEGER NULL,
                    improvement $nullableText,
                    result $nullableText,
                    failure_reason $nullableText,
                    created_at $text NOT NULL,
                    updated_at $text NOT NULL,
                    FOREIGN KEY(manny_id) REFERENCES mannies(id) ON DELETE CASCADE,
                    FOREIGN KEY(scheduled_event_id) REFERENCES scheduled_events(id) ON DELETE CASCADE
                )",
                "CREATE INDEX IF NOT EXISTS idx_manny_tasks_type ON manny_tasks(task_type)",
                "CREATE INDEX IF NOT EXISTS idx_manny_tasks_object ON manny_tasks(object_id)",
                    recipe_id $text NOT NULL,
                    ingredients_json TEXT NOT NULL,
                    output_space $decimal NOT NULL DEFAULT 0,
                    status $text NOT NULL,
                    created_at $text NOT NULL,
                    updated_at $text NOT NULL,
                    FOREIGN KEY(action_id) REFERENCES others_actions(id)
                )",
                "CREATE INDEX IF NOT EXISTS idx_others_crafts_ship_status ON others_crafts(ship_id, status, public_id)",
                "CREATE TABLE IF NOT EXISTS others_harvests (
                    id $id,
                    action_id INTEGER NOT NULL UNIQUE,
                    ship_id INTEGER NOT NULL,
                    target_object_id $caseSensitiveText NOT NULL,
                    phase $text NOT NULL,
                    phase_started_at $text NOT NULL,
                    auxiliary_count INTEGER NOT NULL,
                    reserved_capacity $decimal NOT NULL,
                    biological_carbon $decimal NOT NULL DEFAULT 0,
                    pending_output_json TEXT NULL,
                    created_at $text NOT NULL,
    <?php
    
    declare(strict_types=1);
    
    namespace VonNeumannGame\Repository;
    
    use PDO;
    use VonNeumannGame\Sector\SectorCoordinates;
    
    final class ReliquaryPlacementRepository
    {
        public function __construct(private readonly PDO $pdo) {}
    
        /** @return \Generator<int, array{SectorCoordinates, int}> */
        public function exclusions(SectorCoordinates $center, int $radius, bool $lock): \Generator
        {
            $suffix = $lock && $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
            $tables = ['visited_sectors', 'others_visited_sectors', 'reliquary_worlds', 'neumann_probes', 'mannies',
                'detached_storage_containers', 'scut_relays', 'others_ships', 'others_auxiliaries', 'germination_depots',
                'others_projectiles', 'missile_launches', 'probe_movements', 'others_movements', 'asteroid_trajectories', 'sector_effects'];
            foreach ($tables as $table) {
                $margin = str_ends_with($table, 'visited_sectors') ? 2 : 0;
                $prefix = match ($table) {
                    'probe_movements', 'others_movements' => 'target',
                    'asteroid_trajectories' => 'current_sector',
                    default => 'sector',
                };
                $range = $radius + $margin;
                $conditions = [];
                $params = [];
                foreach ($center->toArray() as $axis => $value) {
                    $conditions[] = "{$prefix}_$axis BETWEEN ? AND ?";
                    array_push($params, $value - $range, $value + $range);
                }
                if ($table === 'sector_effects') { $conditions[] = "status <> 'applied'"; }
                $stmt = $this->pdo->prepare("SELECT {$prefix}_x,{$prefix}_y,{$prefix}_z FROM $table WHERE " . implode(' AND ', $conditions) . $suffix);
                $stmt->execute($params);
                while ($row = $stmt->fetch(PDO::FETCH_NUM)) {
                    $point = new SectorCoordinates(...array_map('intval', $row));
                    yield [$point, $margin];
                }
            }
        }
    }
    <?php
    
    declare(strict_types=1);
    
    namespace VonNeumannGame\Sector;
    
    abstract class UniverseObject
    {
        public function __construct(
            private readonly string $id,
            private readonly ?string $name,
            private readonly UniverseObjectType $type,
            private readonly float $mass,
            private readonly float $radius,
            private readonly ?string $description = null,
            private readonly array $waypointBookmarks = [],
        ) {}
    
        public function getId(): string
        {
            return $this->id;
        }
    
        public function getName(): ?string
        {
            return $this->name;
        }
    
        public function getType(): UniverseObjectType
        {
            return $this->type;
        }
    
        public function getMass(): float
        {
            return $this->mass;
        }
    
        public function getRadius(): float
        {
            return $this->radius;
        }
    
        public function getDescription(): ?string
        {
            return $this->description;
        }
    
        public function getWaypointBookmarks(): array
        {
            return $this->waypointBookmarks;
        }
    
        public function withWaypointBookmark(string $name, array $bookmark): self
        {
            $data = $this->toArray();
            $data['name'] = $name;
            $data['waypointBookmarks'] = [...$this->waypointBookmarks, $bookmark];
    
            return self::fromArray($data);
        }
    
        public function toDescriptor(): array
        {
            return MineableDescriptors::descriptor($this->toArray());
        }
    
        public static function fromDescriptor(array $data): UniverseObject
        {
            return self::fromArray(MineableDescriptors::decode($data));
        }
    
        public function toArray(): array
        {
            $data = [
                'id' => $this->id,
                'name' => $this->name,
                'type' => $this->type->value,
                'mass' => $this->mass,
                'radius' => $this->radius,
                'description' => $this->description,
            ];
    
            if ($this->waypointBookmarks !== []) {
                $data['waypointBookmarks'] = $this->waypointBookmarks;
            }
    
            return $data;
        }
    
        public static function fromArray(array $data): self
        {
            return UniverseObjectFactory::fromArray($data);
        }
    }
    ✓ • 0ms

## Activity

    $ cat src/Service/OthersSectorService.php | head -175; rg -n 'transport|Transport' src/AppFactory.php src/Repository/TransportRepository.php | head -45; rg 'ancestral_reliquary' src/Config src/Domain; cat .gitignore | tail -50; head -110 src/Sector/SectorEffect.php
    <?php
    
    declare(strict_types=1);
    
    namespace VonNeumannGame\Service;
    
    use VonNeumannGame\Repository\Storage\SectorEffectRepository;
    use VonNeumannGame\Sector\SectorContent;
    use VonNeumannGame\Sector\SectorCoordinates;
    use VonNeumannGame\Sector\SectorDriftingItem;
    use VonNeumannGame\Sector\SectorService;
    
    /** SQL decisions use a locked projection; files are only changed by committed outbox workers. */
    final class OthersSectorService
    {
        private \WeakMap $snapshots;
    
        public function __construct(private readonly SectorEffectRepository $effects, private readonly SectorEffectService $outbox, private readonly SectorService $sectors)
        {
            $this->snapshots = new \WeakMap();
        }
    
        private function enqueue(string $operation, SectorCoordinates $sector, string $type, string $objectId, array $payload, string $now): void
        {
            $id = $this->outbox->enqueue($operation, $sector, $type, $objectId, $payload, $now);
            $this->effects->afterCommit(function () use ($id): void {
                try { $this->outbox->deliverAfterCommit($id); }
                catch (\Throwable) { /* apply recorded the failure; its durable scheduled event will retry. */ }
            });
        }
    
        public function getOrCreateSector(SectorCoordinates $coordinates): SectorContent
        {
            if ($this->effects->inTransaction()) { $this->effects->lockSector($coordinates); }
            $sector = $this->sectors->getSectorForEffects($coordinates);
            $this->effects->project($sector);
            $this->snapshots[$sector] = array_column($sector->toDescriptor()['objects'], null, 'id');
            return $sector;
        }
    
        public function saveSector(SectorContent $sector, ?string $operation = null): void
        {
            if (!$this->effects->inTransaction()) { throw new \LogicException('Others sector changes must join their SQL transaction.'); }
            $this->sectors->saveDetachedContainerChanges($sector);
            $before = $this->snapshots[$sector] ?? throw new \LogicException('Read the sector projection before changing it.');
            $after = array_column($sector->toDescriptor()['objects'], null, 'id');
            $changes = [];
            foreach (array_unique([...array_keys($before), ...array_keys($after)]) as $id) {
                if (($before[$id] ?? null) != ($after[$id] ?? null)) {
                    $changes[] = ['id' => $id, 'before' => $before[$id] ?? null, 'after' => $after[$id] ?? null];
                }
            }
            if ($changes !== []) {
                $operation ??= 'others-sector-' . bin2hex(random_bytes(16));
                $this->enqueue($operation, $sector->getCoordinates(), 'patch_objects', '', ['changes' => $changes], gmdate('c'));
                $sector->markEffectApplied($operation);
            }
            $this->snapshots[$sector] = $after;
        }
    
        public function addDriftingItem(SectorCoordinates $coordinates, string $operationId, string $itemType, string $name, float $containerSpace): SectorDriftingItem
        {
            $sector = $this->getOrCreateSector($coordinates);
            $objectId = SectorDriftingItem::objectIdForItemType($itemType);
            $existing = $sector->findObjectById($objectId);
            if ($sector->hasAppliedEffect($operationId)) {
                return $existing instanceof SectorDriftingItem ? $existing : throw new \LogicException('Missing drifting item.');
            }
            if ($existing !== null && !$existing instanceof SectorDriftingItem) { throw new \LogicException('Drifting item identity is occupied.'); }
            $result = $existing instanceof SectorDriftingItem ? $existing->withQuantity($existing->getQuantity() + 1) : new SectorDriftingItem($objectId, $name, $itemType, 1, $containerSpace);
            $this->enqueue($operationId, $coordinates, 'patch_objects', $objectId, ['changes' => [['id' => $objectId, 'before' => $existing?->toArray(), 'after' => $result->toArray()]]], gmdate('c'));
            return $result;
        }
    }
    src/Repository/TransportRepository.php:13:final class TransportRepository
    src/Repository/TransportRepository.php:36:        (new ScheduledEventRepository($this->pdo))->schedule('reliquary.transport_risk', 'transport_stay', $stay,
    src/Repository/TransportRepository.php:42:        $stay = $this->query('SELECT * FROM reliquary_transport_stays WHERE current_delivery=?'.$this->lock, [$id])->fetch();
    src/Repository/TransportRepository.php:48:                $this->query('UPDATE reliquary_transport_stays SET elapsed=elapsed+?,started_at=NULL,probe_id=NULL,
    src/Repository/TransportRepository.php:57:            $this->query('INSERT INTO reliquary_transport_stays(delivery_id,current_delivery,sector_x,sector_y,sector_z,probe_id,started_at,seed)
    src/Repository/TransportRepository.php:61:            $this->query('UPDATE reliquary_transport_stays SET probe_id=?,started_at=COALESCE(started_at,?),revision=revision+1 WHERE id=?',
    src/Repository/TransportRepository.php:72:            JOIN reliquary_transport_stays s ON s.current_delivery=d.id WHERE i.container_object_id=? AND i.type='ancestral_reliquary'
    src/Repository/TransportRepository.php:95:                    SELECT 1 FROM reliquary_transport_stays s WHERE s.current_delivery=d.id AND
    src/Repository/TransportRepository.php:96:                    (s.milestone>0 OR EXISTS (SELECT 1 FROM scheduled_events e WHERE e.entity_type='transport_stay'
    src/Repository/TransportRepository.php:117:        return !$this->query("SELECT 1 FROM others_interventions i JOIN reliquary_transport_stays s ON s.id=i.stay_id
    src/Repository/TransportRepository.php:126:        $row = $this->query('SELECT * FROM reliquary_transport_stays WHERE id=?', [$id])->fetch();
    src/Repository/TransportRepository.php:132:            $s = $this->query('SELECT * FROM reliquary_transport_stays WHERE id=?'.$this->lock, [$id])->fetch();
    src/Repository/TransportRepository.php:165:                    $this->query('INSERT INTO reliquary_transport_checks(stay_id,milestone,outcome,roll,original_milestone,checked_at)
    src/Repository/TransportRepository.php:168:                $this->query('UPDATE reliquary_transport_stays SET milestone=?,triggered_at=? WHERE id=?', [$due,$trigger,$id]);
    src/AppFactory.php:236:            $this->gameplayConfig()['intelligentLife']['scenarios']['ancestral_reliquary']['transport'] ?? [],
    src/AppFactory.php:331:            transportRisk: fn($event) => (new \VonNeumannGame\Repository\TransportRepository($pdo))->process(
    src/AppFactory.php:332:                $event, $gameplayConfig['intelligentLife']['scenarios']['ancestral_reliquary']['transport'] ?? [], $sectorService, time())), $othersService, $sectorService];
    src/Domain/ProbeItem.php:    public const TYPE_RELIQUARY = 'ancestral_reliquary';
    # Local runtime data
    /var/
    /data/
    
    # SQLite databases and sidecar files
    *.sqlite
    *.sqlite3
    *.db
    *.db-journal
    *.db-shm
    *.db-wal
    
    # Environment and local configuration overrides
    .env
    .env.*
    !.env.example
    /config/oauth.json
    /config/*-local.json
    /config/*.local.json
    /scripts/others_control/config.json
    /scripts/others_control/config.toml
    /scripts/others_control/manager.toml
    /scripts/others_control/secrets.key
    /scripts/others_control/api-token
    /scripts/others_control/.venv/
    /scripts/others_control/build/
    /scripts/others_control/*.egg-info/
    
    # Logs and cache
    /scripts/others_control/logs/
    *.log
    __pycache__/
    *.py[cod]
    /cache/
    /tmp/
    .phpunit.result.cache
    
    # Local production deployment helper (contains host-specific service names)
    /update-production.sh
    
    # IDE/editor files
    .idea/
    .vscode/
    *.swp
    *.swo
    *~
    
    # OS files
    .DS_Store
    Thumbs.db
    <?php
    
    declare(strict_types=1);
    
    namespace VonNeumannGame\Sector;
    
    /** The same deterministic projection is used for reads and durable file application. */
    final class SectorEffect
    {
        public static function apply(SectorContent $sector, string $operation, string $type, string $objectId, array $payload): void
        {
            if ($sector->hasAppliedEffect($operation)) { return; }
            if ($type === 'add_object') {
                if ($sector->findObjectById($objectId) === null) { $sector->addObject(UniverseObject::fromDescriptor($payload)); }
            } elseif ($type === 'consume_object') {
                $sector->removeObjectById($objectId);
            } elseif ($type === 'patch_objects') {
                $objects = array_column($sector->toDescriptor()['objects'], null, 'id');
                foreach ($payload['changes'] as $change) {
                    if (($objects[$change['id']] ?? null) != $change['before']) {
                        throw new SectorStorageException('Sector object changed outside its durable operation; refusing to overwrite it: ' . $change['id']);
                    }
                }
                foreach ($payload['changes'] as $change) {
                    if ($change['after'] === null) { $sector->removeObjectById($change['id']); }
                    else {
                        $object = UniverseObject::fromDescriptor($change['after']);
                        if ($change['before'] === null) { $sector->addObject($object); }
                        elseif (!$sector->replaceObject($object)) { throw new SectorStorageException('Sector object disappeared during projection.'); }
                    }
                }
            } else { throw new \LogicException('Unsupported sector effect.'); }
            $sector->markEffectApplied($operation);
        }
    }
    ✓ • 0ms

## Activity

    $ sed -n '119,146p' src/Repository/TransportRepository.php; sed -n '242,280p' src/Sector/SectorService.php; sed -n '130,166p' src/Sector/SectorContent.php; sed -n '1,108p' src/Database/StorageTransaction.php; head -88 src/Sector/SectorGrid.php; rg 'function (getPath|exists|load)' src/Sector/SectorFileRepository.php; rg -n 'CREATE TABLE IF NOT EXISTS neumann_probes' -A27 src/Database/SchemaInitializer.php
                [$stay['delivery_id'], $except, $now-$cooldown])->fetchColumn();
        }
    
        public function process(ScheduledEvent $event, array $settings, SectorService $sectors, int $now): bool
        {
            if (empty($settings['enabled'])) { return true; }
            $id = $event->entityId;
            $row = $this->query('SELECT * FROM reliquary_transport_stays WHERE id=?', [$id])->fetch();
            if (!$row || $row['revision'] != $event->payload['revision'] || !$row['probe_id']) { return true; }
            $sector = self::sector($row);
            if ($sectors->getOrCreateSector($sector)->hasBlackHole()) { return true; }
            (new StorageTransaction($this->pdo))->run(function () use ($event,$settings,$now,$id,$row,$sector) {
                $this->query('SELECT id FROM reliquary_deliveries WHERE id=?'.$this->lock, [$row['delivery_id']])->fetch();
                $s = $this->query('SELECT * FROM reliquary_transport_stays WHERE id=?'.$this->lock, [$id])->fetch();
                $next = (int)$s['milestone'] + 1;
                if ($s['revision'] != $event->payload['revision'] || $next !== $event->payload['milestone']
                    || !$s['probe_id'] || $s['engaged'] || $next > 3) { return; }
                $interval = max(1, (int)$settings['intervalSeconds']);
                $start = (int)$s['started_at'] - (int)$s['elapsed'];
                $due = min(3, intdiv(max(0,$now-$start), $interval));
                if ($due >= $next) {
                    // Serialize competing reservations, including the first one for a sector.
                    $this->query("SELECT player_id FROM system_accounts WHERE role_name='others_missions'".$this->lock)->fetch();
                    $key = implode(',', $sector->toArray());
                    $eligible = $this->eligible($s, $now, (int)$settings['cooldownSeconds']);
                    $busy = $this->query('SELECT 1 FROM others_interventions WHERE target_key=?'.$this->lock, [$key])->fetchColumn();
                    $trigger = $s['triggered_at'];
                    for ($n=$next; $n<=$due; ++$n) {
    
        /** Structural decisions alone may compose unpublished descriptors in their transaction. */
        public function getSectorForEffects(SectorCoordinates $coordinates): SectorContent
        {
            if (!$this->repository->exists($coordinates)) {
                $effect = $this->prepareCreation($coordinates);
                if ($effect === null) { return $this->getSectorForEffects($coordinates); }
                $sector = SectorContent::fromDescriptor(json_decode($effect['payload_json'], true, 512, JSON_THROW_ON_ERROR));
                $sector->markEffectApplied($effect['operation_id']);
            } else { $sector = $this->repository->load($coordinates); }
            $this->effects->project($sector);
            return $this->withSqlDetachedContainers($sector);
        }
    
        public function previewGeneration(SectorCoordinates $coordinates): SectorContent
        {
            return $this->generator->generate($coordinates, $this->worldSeed, $this->loadExistingNeighbors($coordinates));
        }
    
        /** Explicit world placement uses the same durable creation identity as normal generation. */
        public function preparePlacedSector(SectorContent $sector): void
        {
            if ($this->prepareCreation($sector->getCoordinates(), $sector) === null) {
                throw new SectorStorageException('The sector was created during placement.');
            }
        }
    
        private function prepareCreation(SectorCoordinates $coordinates, ?SectorContent $placed = null): ?array
        {
            return $this->effects->withSectorLock($coordinates, function () use ($coordinates, $placed): ?array {
                if ($this->repository->exists($coordinates)) { return null; }
                $operation = 'sector-create-' . hash('sha256', $this->worldSeed . ':' . $coordinates->toKey());
                $existing = $this->effects->findByOperation($operation);
                if ($existing !== null) {
                    if ($placed !== null) { throw new SectorStorageException('A sector creation already exists.'); }
                    if ($existing['status'] === 'applied') { throw new SectorStorageException('Published sector file is missing; restore it explicitly.'); }
                    return $existing;
                }
                $sector = $placed ?? $this->previewGeneration($coordinates);
        {
            return array_values(array_filter(
                $this->planetDroppedContainers,
                static fn(SectorDetachedContainer $container): bool => $container->getTargetObjectId() === $objectId,
            ));
        }
    
        public function findObjectById(string $id): ?UniverseObject
        {
            foreach ([...$this->detachedContainers, ...$this->sqlDepots, ...$this->sqlForgottenMannies] as $container) {
                if ($container->getId() === $id) {
                    return $container;
                }
            }
    
            foreach ($this->objects as $object) {
                if ($object->getId() === $id) {
                    return $object;
                }
    
                if ($object instanceof SolarSystem) {
                    foreach ($object->getStars() as $star) {
                        if ($star->getId() === $id) {
                            return $star;
                        }
                    }
                    foreach ($object->getOrbitalBodies() as $body) {
                        if ($body->getObject()->getId() === $id) {
                            return $body->getObject();
                        }
                    }
                }
            }
    
            return null;
        }
    
    <?php
    
    declare(strict_types=1);
    
    namespace VonNeumannGame\Database;
    
    use PDO;
    use PDOException;
    
    /** The owner retries the entire unit of work; participants never commit or swallow errors. */
    final class StorageTransaction
    {
        private static ?\WeakMap $owners = null;
    
        public function __construct(private readonly PDO $pdo, private readonly int $maxAttempts = 3, private readonly bool $sqliteWriteIntent = true, private readonly bool $readCommitted = false) {}
    
        public function run(callable $operation): mixed
        {
            if ($this->pdo->inTransaction()) { return $operation(); }
            for ($attempt = 0; ; $attempt++) {
                // Only the next transaction: do not change the connection's default
                // isolation or the semantics of unrelated legacy handlers.
                if ($this->readCommitted && $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
                    $this->pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
                }
                $this->pdo->beginTransaction();
                self::$owners ??= new \WeakMap();
                self::$owners[$this->pdo] = [];
                try {
                    // A write before decision reads upgrades SQLite's deferred transaction.
                    if ($this->sqliteWriteIntent && $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
                        $this->pdo->exec('UPDATE sector_effect_locks SET sector_x=sector_x WHERE 1=0');
                    }
                    $result = $operation();
                    $this->pdo->commit();
                } catch (\Throwable $error) {
                    if ($this->pdo->inTransaction()) { $this->pdo->rollBack(); }
                    unset(self::$owners[$this->pdo]);
                    $code = $error instanceof PDOException ? (int) ($error->errorInfo[1] ?? 0) : 0;
                    if (!in_array($code, [5, 6, 1205, 1213], true)) { throw $error; }
                    if ($attempt >= $this->maxAttempts - 1) { throw new StorageBusyException('Storage transaction retries exhausted.', 0, $error); }
                    usleep(10000 * ($attempt + 1));
                    continue;
                }
                $callbacks = self::$owners[$this->pdo];
                unset(self::$owners[$this->pdo]);
                foreach ($callbacks as $callback) { $callback(); }
                return $result;
            }
        }
    
        /** A partially accepted collection rolls back each refused member, including its intentions. */
        public function isolated(callable $operation): mixed
        {
            if (!$this->pdo->inTransaction()) { return $this->run($operation); }
            static $sequence = 0;
            $name = 'storage_member_' . ++$sequence;
            $callbacks = self::$owners[$this->pdo] ?? [];
            $this->pdo->exec('SAVEPOINT ' . $name);
            try {
                $result = $operation();
                $this->pdo->exec('RELEASE SAVEPOINT ' . $name);
                return $result;
            } catch (\Throwable $error) {
                // InnoDB rolls back the entire deadlock victim, including savepoints.
                // PDO may still report a transaction until the next server response:
                // attempting ROLLBACK TO would replace native 1213 with error 1305.
                $deadlock = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
                    && $error instanceof PDOException && (int) ($error->errorInfo[1] ?? 0) === 1213;
                if (!$deadlock && $this->pdo->inTransaction()) {
                    $this->pdo->exec('ROLLBACK TO SAVEPOINT ' . $name);
                    $this->pdo->exec('RELEASE SAVEPOINT ' . $name);
                }
                if (self::$owners !== null && isset(self::$owners[$this->pdo])) { self::$owners[$this->pdo] = $callbacks; }
                throw $error;
            }
        }
    
        /** Opportunistic delivery only. Callbacks must leave durable retry records on failure. */
        public static function afterCommit(PDO $pdo, callable $callback): void
        {
            if (self::$owners !== null && isset(self::$owners[$pdo])) {
                $callbacks = self::$owners[$pdo];
                $callbacks[] = $callback;
                self::$owners[$pdo] = $callbacks;
            }
        }
    
        public function isActive(): bool
        {
            return $this->pdo->inTransaction();
        }
    
    }
    <?php
    
    declare(strict_types=1);
    
    namespace VonNeumannGame\Sector;
    
    /**
     * Manages the FCC lattice structure and provides sector neighbors, distances, and queries.
     *
     * A dodecahedral/FCC lattice with 12 neighbors per cell.
     */
    final class SectorGrid
    {
        /**
         * The 12 neighbor offsets for a dodecahedral/rhombic FCC lattice.
         * These are the face-diagonal offsets at distance 1.
         * Each offset sums to an even number (FCC parity constraint).
         */
        private const NEIGHBOR_OFFSETS = [
            [1, 1, 0],
            [1, -1, 0],
            [-1, 1, 0],
            [-1, -1, 0],
            [1, 0, 1],
            [1, 0, -1],
            [-1, 0, 1],
            [-1, 0, -1],
            [0, 1, 1],
            [0, 1, -1],
            [0, -1, 1],
            [0, -1, -1],
        ];
    
        /**
         * Get the raw neighbor offsets (for debugging or iteration).
         *
         * @return array<array{int, int, int}>
         */
        public function getNeighborOffsets(): array
        {
            return self::NEIGHBOR_OFFSETS;
        }
    
        /**
         * Get all 12 direct neighbors of a sector.
         *
         * @return array<SectorCoordinates>
         */
        public function getNeighbors(SectorCoordinates $coordinates): array
        {
            $neighbors = [];
            foreach (self::NEIGHBOR_OFFSETS as [$dx, $dy, $dz]) {
                try {
                    $neighbors[] = $coordinates->add($dx, $dy, $dz);
                } catch (InvalidSectorCoordinatesException) {
                    // This should never happen if offsets are correct
                }
            }
            return $neighbors;
        }
    
        /**
         * Calculate the Chebyshev distance (max coordinate distance) between two sectors.
         *
         * For the FCC lattice with 12 face-diagonal neighbors, this represents
         * the minimum number of steps needed to move between sectors.
         */
        public function getDistance(SectorCoordinates $a, SectorCoordinates $b): int
        {
            $dx = abs($b->getX() - $a->getX());
            $dy = abs($b->getY() - $a->getY());
            $dz = abs($b->getZ() - $a->getZ());
    
            return max($dx, $dy, $dz);
        }
    
        /**
         * Get all sectors at exactly a given distance from center.
         *
         * Warning: This can be computationally expensive for large distances.
         * The number of sectors grows quadratically with distance.
         *
         * @return array<SectorCoordinates>
         */
        public function getSectorsAtDistance(SectorCoordinates $center, int $distance): array
        {
            if ($distance < 0) {
                return [];
        public function getPath(SectorCoordinates $coordinates): string
        public function exists(SectorCoordinates $coordinates): bool
        public function load(SectorCoordinates $coordinates): SectorContent
    199:            "CREATE TABLE IF NOT EXISTS neumann_probes (
    200-                id $id,
    201-                player_id INTEGER NOT NULL,
    202-                name $text NOT NULL,
    203-                model $text NOT NULL DEFAULT 'generic',
    204-                sector_x INTEGER NOT NULL,
    205-                sector_y INTEGER NOT NULL,
    206-                sector_z INTEGER NOT NULL,
    207-                velocity_c $decimal NOT NULL DEFAULT 0,
    208-                acceleration_c_per_day $decimal NOT NULL DEFAULT 0,
    209-                direction_x $decimal NOT NULL DEFAULT 0,
    210-                direction_y $decimal NOT NULL DEFAULT 0,
    211-                direction_z $decimal NOT NULL DEFAULT 0,
    212-                status $text NOT NULL,
    213-                integrity_percent $decimal NOT NULL DEFAULT 100,
    214-                energy_stored $decimal NOT NULL DEFAULT 0,
    215-                deuterium_stock $decimal NOT NULL DEFAULT 100,
    216-                internal_clock_rate $decimal NOT NULL DEFAULT 1,
    217-                current_task $nullableText,
    218-                entered_current_sector_at $text NOT NULL,
    219-                created_at $text NOT NULL,
    220-                updated_at $text NOT NULL,
    221-                exclude_from_stats $boolean,
    222-                FOREIGN KEY(player_id) REFERENCES players(id)
    223-            )",
    224-            "CREATE INDEX IF NOT EXISTS idx_neumann_probes_player_id ON neumann_probes(player_id)",
    225-            "CREATE INDEX IF NOT EXISTS idx_neumann_probes_sector ON neumann_probes(sector_x, sector_y, sector_z)",
    226-            "CREATE TABLE IF NOT EXISTS mannies (
    ✓ • 0ms

## Activity

    $ cat > var/migrate-reliquary-probe700.php <<'VNG'
        <?php
        declare(strict_types=1);
        // Run from the production project root via PHP stdin. Default mode is read-only.
        use VonNeumannGame\Database\StorageTransaction;
        use VonNeumannGame\Repository\ReliquaryPlacementRepository;
        use VonNeumannGame\Repository\Storage\SectorEffectRepository;
        use VonNeumannGame\Sector\Star;
        use VonNeumannGame\Service\ReliquaryService;
        use VonNeumannGame\AppFactory;
        use VonNeumannGame\Sector\{SectorContentGenerator, SectorCoordinates, SectorFileRepository, SectorService, PlayerReferenceFrame, Planet, SectorContent};
        use VonNeumannGame\Repository\{NeumannProbeRepository,PlayerRepository,ReliquaryRepository};
        require 'vendor/autoload.php';
        $root=getcwd();
        $factory = new AppFactory($root);
        $config = $factory->appConfig();
        $g=$factory->gameplayConfig();
        $pdo=$factory->pdo();
        $probe=(new NeumannProbeRepository($pdo,$g))->findById(700);
        $player=(new PlayerRepository($pdo))->findById($probe->playerId);
        $frame=new PlayerReferenceFrame($player->homeSector);
        $source=$frame->relativeToGlobal(1,4,9);
        $path=$config['universePath'];
        $files=new SectorFileRepository(str_starts_with($path, '/') ? $path : $root . '/' . $path);
        $sectors=new SectorService($files,new SectorContentGenerator($factory->universeConfig()),$config['worldSeed'],$pdo);
        $repo=new ReliquaryRepository($pdo);
        $placement=$factory->reliquaryPlacement($pdo,$sectors,$files);
        $content=$files->exists($source)?$files->load($source):$sectors->previewGeneration($source);
        
        function check700(bool $ok,string $why): void { if (!$ok) throw new RuntimeException($why); }
        $mode=getenv('VNG_700_MODE') ?: 'preview';
        $oldId='bfc5a2062c2600b7d1d3';
        $backup='var/reliquary-700-149-before.json';
        $effects=new SectorEffectRepository($pdo);
        function free700(PDO $pdo, SectorCoordinates $source, string $oldId): void {
            foreach (['manny_tasks','detached_storage_containers','asteroid_trajectories','others_harvests'] as $table) {
                $stmt=$pdo->prepare("SELECT 1 FROM $table WHERE target_object_id=?".($table==='manny_tasks'?' OR object_id=?':'').' LIMIT 1');
                $stmt->execute($table==='manny_tasks'?[$oldId,$oldId]:[$oldId]);
                check700(!$stmt->fetchColumn(),"Referenced by $table");
            }
            $stmt=$pdo->prepare('SELECT 1 FROM neumann_probes WHERE sector_x=? AND sector_y=? AND sector_z=? LIMIT 1');
            $stmt->execute(array_values($source->toArray()));
            check700(!$stmt->fetchColumn(),'Probe present in source');
        }
        function convert700(SectorContent $sector,string $oldId,string $newId): void {
            $old=$sector->findObjectById($oldId);
            check700($old instanceof Planet && !$old->hasIntelligentLife() && !$old->wasHarvestedByOthers()
                 && !$old->getWaypointBookmarks() && $old->getName()===null && !$sector->hasBlackHole()
                 && !$sector->returnToSpaceProgramMaterialCounterForPlanet($oldId),'Unexpected source');
            $planet=Planet::fromArray(['id'=>$newId,'name'=>'Asteria','intelligentLife'=>true]+$old->toArray());
            check700($sector->replaceObjectAndReferences($oldId,$planet),'Conversion failed');
        }
        if ($mode!=='verify') {
            check700(in_array($mode,['preview','apply'],true) && $files->exists($source) && !$repo->world($source) && !file_exists($backup),'Unexpected state');
            free700($pdo,$source,$oldId);
            $target=$placement->place($source);
            check700(!$files->exists($target),'Destination already generated');
            $sender=ReliquaryService::PLANET_PREFIX.bin2hex(random_bytes(12));
            convert700($content,$oldId,$sender);
            echo "Source eligible, conversion simulated, destination ungenerated.\n";
            if ($mode==='preview') exit;
            umask(0077);
            (new StorageTransaction($pdo,maxAttempts:1,readCommitted:true))->run(function()use($pdo,$effects,$source,$target,$repo,$files,$sectors,$oldId,$backup,$sender,$content){
                $pair=[$source,$target];
                usort($pair,static fn($a,$b)=>strcmp($a->toKey(),$b->toKey()));
                foreach($pair as $point) {
                    $effects->lockSector($point);
                    check700(!$effects->pendingInSector($point,currentRead:true)->valid(),'Pending effects');
                }
                check700(!$repo->world($source) && !$files->exists($target),'Placement changed');
                check700(!(new ReliquaryPlacementRepository($pdo))->exclusions($target,0,true)->valid(),'Destination busy');
                free700($pdo,$source,$oldId);
                $raw=file_get_contents($files->getPath($source));
                check700(is_string($raw) && $raw!=='','Missing source');
                $json=json_encode(['mineableStocks'=>[],'sectors'=>[$source->toKey()=>$raw,$target->toKey()=>null]],JSON_THROW_ON_ERROR);
                $stream=fopen($backup,'xb');
                check700($stream && fwrite($stream,$json)===strlen($json) && fflush($stream) && fsync($stream),'Backup failed');
                fclose($stream);
                $recipient=new Planet(ReliquaryService::PLANET_PREFIX.bin2hex(random_bytes(12)),'Hesperia','terrestrial',1,1,true,0.85,intelligentLife:true);
                $repo->register($source,$sender,$target,$recipient->getId());
                $star=new Star('star-'.bin2hex(random_bytes(12)),'Hesper','G',1,5778,1,1);
                $now=gmdate('c');
                $sectors->preparePlacedSector(new SectorContent($target,[$star,$recipient],$now,$now,5,'manual'));
                $sectors->changeObjectsAfterCommit($source,static function(SectorContent $sector)use($oldId,$sender,$content){
                    convert700($sector,$oldId,$sender);
                    check700($sector->toDescriptor()['objects']===$content->toDescriptor()['objects'],'Source changed since preview');
                });
            });
            echo "Committed.\n";
        }
        $world=$repo->world($source);
        check700($world && $world['world_role']==='source' && str_starts_with($world['planet_id'],ReliquaryService::PLANET_PREFIX),'Missing source world');
        $id=(int)$world['delivery_id'];
        $target=$repo->destination($id);
        $other=$repo->world($target);
        check700($repo->destinationReady($id) && !$effects->pendingInSector($source)->valid(),'Publication pending');
        $saved=json_decode(file_get_contents($backup),true,512,JSON_THROW_ON_ERROR)['sectors'];
        check700(array_key_exists($target->toKey(),$saved) && $saved[$target->toKey()]===null,'Wrong destination');
        $expected=SectorContent::fromDescriptor(json_decode($saved[$source->toKey()],true,512,JSON_THROW_ON_ERROR));
        convert700($expected,$oldId,$world['planet_id']);
        $live=$files->load($source);
        check700($expected->toDescriptor()['objects']==$live->toDescriptor()['objects'],'Source mismatch');
        $to=$files->load($target)->findObjectById($other['planet_id']);
        check700($to instanceof Planet && $to->hasIntelligentLife() && $to->getName()==='Hesperia','Destination mismatch');
        $status=$pdo->query("SELECT status FROM reliquary_deliveries WHERE id=$id")->fetchColumn();
        echo json_encode(['mission'=>$id,'status'=>$status,'source'=>$frame->globalToRelative($source),'planet'=>$live->findObjectById($world['planet_id'])->getName(),'otherObjectsAndResourcesPreserved'=>true,'destinationReady'=>true,'contact'=>$repo->contact($id,$player->id)['decision']??null,'probe700'=>$frame->globalToRelative($probe->currentSector),'transportEnabled'=>$g['intelligentLife']['scenarios']['ancestral_reliquary']['transport']['enabled']]),PHP_EOL;
        
        VNG
        php -l var/migrate-reliquary-probe700.php; sed -n '552,578p' src/Sector/SectorContent.php; rg -n 'fromDescriptor|json_decode' src/Sector/SectorFileRepository.php
    No syntax errors detected in var/migrate-reliquary-probe700.php
    
            return null;
        }
    
        public function getSource(): string
        {
            return $this->source;
        }
    
        public function toDescriptor(): array
        {
            $data = MineableDescriptors::descriptor($this->toArray());
            unset($data['detachedContainers'], $data['hiddenDetachedContainers'], $data['planetDroppedContainers']);
            return $data;
        }
    
        public static function fromDescriptor(array $data, string $source = 'loaded'): self
        {
            return self::fromArray(MineableDescriptors::decode($data), $source);
        }
    
        /** Transform the stored object tree without changing timestamps or SQL projections. */
        public function mapMineables(callable $transform): void
        {
            $this->objects = array_map(
                static fn(UniverseObject $object): UniverseObject => UniverseObject::fromArray(MineableDescriptors::map($object->toArray(), $transform)),
                $this->objects,
    43:            $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    69:        $sector = SectorContent::fromDescriptor($data, 'loaded');
    98:            $sector = SectorContent::fromDescriptor($descriptor, 'generated');
    ✓ • 0ms

## Assistant

La planète retenue est la deuxième du système. Je vais simuler sa conversion en Asteria et vérifier qu’aucune tâche ne la cible. Le jeu a aussi trouvé un secteur encore vierge pour la planète sœur, ce qui évite de remplacer un système existant.

## Activity

    $ ssh -i /home/gnieark/id_tempkeylnmp -o BatchMode=yes root@192.168.100.20 'cd /var/www/neumann-probe.tinad.fr && runuser -u www-data -- env VNG_700_MODE=preview php' < var/migrate-reliquary-probe700.php
    Source eligible, conversion simulated, destination ungenerated.
    ✓ • 8.93s

## Activity

    $ sed -n '30,79p' src/Sector/SectorFileRepository.php; sed -n '279,303p' src/Sector/SectorService.php; rg -n 'function (pendingInSector|lockSector)' src/Repository/Storage/SectorEffectRepository.php -A15; git status --short
        {
            return is_file($this->getPath($coordinates));
        }
    
        public function load(SectorCoordinates $coordinates): SectorContent
        {
            $path = $this->getPath($coordinates);
            $json = @file_get_contents($path);
            if ($json === false) {
                throw new SectorStorageException("Unable to read sector file '$path'");
            }
    
            try {
                $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException $e) {
                throw SectorStorageException::invalidJson($path, $e->getMessage());
            }
    
            if (!is_array($data)) {
                throw SectorStorageException::invalidJson($path, 'root value must be an object');
            }
    
            $legacyReferences = [];
            foreach (['detachedContainers', 'hiddenDetachedContainers', 'planetDroppedContainers'] as $collection) {
                if (array_key_exists($collection, $data)) {
                    $legacyReferences[] = $collection;
                }
            }
            if (is_array($data['objects'] ?? null)) {
                foreach ($data['objects'] as $index => $object) {
                    if (is_array($object) && ($object['type'] ?? null) === 'detached_container') {
                        $legacyReferences[] = "objects[{$index}]";
                    }
                }
            }
            if ($legacyReferences !== []) {
                throw SectorStorageException::legacyDetachedContainerData($path, $legacyReferences);
            }
    
            $sector = SectorContent::fromDescriptor($data, 'loaded');
            $sector->markPersisted(hash('sha256', $json));
            return $sector;
        }
    
        public function save(SectorContent $sector): void
        {
            $this->withLock($sector->getCoordinates(), fn() => $this->saveLocked($sector));
        }
    
        public function mutate(SectorCoordinates $coordinates, callable $delta): void
                }
                $sector = $placed ?? $this->previewGeneration($coordinates);
                $slot = 0;
                $sector->mapMineables(function (array $object) use ($operation, &$slot): array {
                    $object['id'] = $this->stocks->create($operation . ':' . $slot++, $object['id'], $object['resourceAmounts']);
                    return $object;
                });
                $id = $this->outbox->enqueue($operation, $coordinates, 'create_sector', '', $sector->toDescriptor(), gmdate('c'));
                $this->deliverWhenCommitted($id);
                return $this->effects->find($id);
            });
        }
    
        private function deliverWhenCommitted(int $id): void
        {
            $this->effects->afterCommit(function () use ($id): void {
                try { $this->outbox->deliverAfterCommit($id); }
                catch (\Throwable) { /* Durable event retains the failed publication for retry. */ }
            });
        }
    
        /** Exceptional abandonment joins SQL; only its committed descriptor is published. */
        public function publishAbandonedManny(SectorCoordinates $coordinates, SectorManny $object): void
        {
            if ($object->getState() !== SectorManny::STATE_ABANDONED) { throw new \InvalidArgumentException('Only abandoned Mannies have a persistent descriptor.'); }
    29:    public function lockSector(SectorCoordinates $sector): void
    30-    {
    31-        if (!$this->inTransaction()) { throw new \LogicException('Sector locks require a transaction.'); }
    32-        $mysql = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    33-        $coordinates = [$sector->getX(), $sector->getY(), $sector->getZ()];
    34-        // INSERT IGNORE takes a shared duplicate-key lock in InnoDB. Two callers
    35-        // then upgrading it with FOR UPDATE can deadlock on an existing sector.
    36-        $insert = $mysql
    37-            ? 'INSERT INTO sector_effect_locks(sector_x,sector_y,sector_z) VALUES(?,?,?) ON DUPLICATE KEY UPDATE sector_x=sector_x'
    38-            : 'INSERT OR IGNORE INTO sector_effect_locks(sector_x,sector_y,sector_z) VALUES(?,?,?)';
    39-        $this->pdo->prepare($insert)->execute($coordinates);
    40-        $statement = $this->pdo->prepare('SELECT sector_x FROM sector_effect_locks WHERE sector_x=? AND sector_y=? AND sector_z=?' . ($mysql ? ' FOR UPDATE' : ''));
    41-        $statement->execute($coordinates);
    42-        $statement->fetchColumn();
    43-    }
    44-
    --
    46:    public function pendingInSector(SectorCoordinates $sector, ?int $throughId = null, bool $currentRead = false): \Generator
    47-    {
    48-        $cursor = 0;
    49-        do {
    50-            $sql = "SELECT * FROM sector_effects WHERE sector_x=? AND sector_y=? AND sector_z=? AND status='pending' AND id>?";
    51-            $params = [$sector->getX(), $sector->getY(), $sector->getZ(), $cursor];
    52-            if ($throughId !== null) { $sql .= ' AND id<=?'; $params[] = $throughId; }
    53-            $suffix = $currentRead && $this->inTransaction() && $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
    54-            $statement = $this->pdo->prepare($sql . ' ORDER BY id LIMIT 100' . $suffix);
    55-            $statement->execute($params);
    56-            $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
    57-            foreach ($rows as $row) { $cursor = (int) $row['id']; yield $row; }
    58-        } while (count($rows) === 100);
    59-    }
    60-
    61-    public function project(\VonNeumannGame\Sector\SectorContent $sector, bool $includeMineables = true): void
     M .gitignore
    ✓ • 0ms

## Activity

    $ sed -i -e '/^    umask(0077);/d' -e '/^        \$stream=fopen/i\        $mask=umask(0077);' -e '/^        \$stream=fopen/a\        umask($mask);' var/migrate-reliquary-probe700.php; php -l var/migrate-reliquary-probe700.php
    No syntax errors detected in var/migrate-reliquary-probe700.php
    ✓ • 0ms

## Assistant

La simulation a réussi. L’opération en production prend plus de temps que prévu. Je vais vérifier son état avant toute autre écriture.

## Activity

    $ ssh -i /home/gnieark/id_tempkeylnmp -o BatchMode=yes -o ConnectTimeout=6 root@192.168.100.20 'cd /var/www/neumann-probe.tinad.fr && runuser -u www-data -- php <<'\''VNGPHP'\''
        <?php
        use VonNeumannGame\AppFactory;
        use VonNeumannGame\Sector\{SectorContentGenerator, SectorCoordinates, SectorFileRepository, SectorService, PlayerReferenceFrame, Planet, SectorContent};
        use VonNeumannGame\Repository\{NeumannProbeRepository,PlayerRepository,ReliquaryRepository};
        require '\''vendor/autoload.php'\'';
        $root=getcwd();
        $factory = new AppFactory($root);
        $config = $factory->appConfig();
        $g=$factory->gameplayConfig();
        $pdo=$factory->pdo();
        $probe=(new NeumannProbeRepository($pdo,$g))->findById(700);
        $player=(new PlayerRepository($pdo))->findById($probe->playerId);
        $frame=new PlayerReferenceFrame($player->homeSector);
        $source=$frame->relativeToGlobal(1,4,9);
        $path=$config['\''universePath'\''];
        $files=new SectorFileRepository(str_starts_with($path, '\''/'\'') ? $path : $root . '\''/'\'' . $path);
        $sectors=new SectorService($files,new SectorContentGenerator($factory->universeConfig()),$config['\''worldSeed'\''],$pdo);
        $repo=new ReliquaryRepository($pdo);
        $placement=$factory->reliquaryPlacement($pdo,$sectors,$files);
        $content=$files->exists($source)?$files->load($source):$sectors->previewGeneration($source);
        echo '\''backup='\'',(int)file_exists('\''var/reliquary-700-149-before.json'\''),'\'' role='\'',$repo->world($source)['\''world_role'\'']??'\''none'\'',PHP_EOL;
        foreach ($pdo->query("SHOW FULL PROCESSLIST") as $r) {if($r['\''Command'\'']!=='\''Sleep'\'' && $r['\''Time'\'']>1) echo json_encode([$r['\''Time'\''],$r['\''State'\''],preg_replace('\''/[0-9]+/'\'','\''?'\'',substr($r['\''Info'\''],0,84))]),PHP_EOL;}
        VNGPHP'
    backup=0 role=none
    [41,"Sending data","SELECT sector_x,sector_y,sector_z FROM visited_sectors WHERE sector_x BETWEEN '-?'"]
    [19,"Sending data","SELECT DISTINCT p.*\n             FROM neumann_probes p\n             LEFT JOIN probe_"]
    [17,"Sending data","SELECT DISTINCT p.*\n             FROM neumann_probes p\n             LEFT JOIN probe_"]
    [13,"Sending data","SELECT DISTINCT p.*\n             FROM neumann_probes p\n             LEFT JOIN probe_"]
    [13,"Sending data","SELECT DISTINCT p.*\n             FROM neumann_probes p\n             LEFT JOIN probe_"]
    [8,"Sending data","SELECT DISTINCT p.*\n             FROM neumann_probes p\n             LEFT JOIN probe_"]
    [8,"Sending data","SELECT DISTINCT p.*\n             FROM neumann_probes p\n             LEFT JOIN probe_"]
    [8,"Sending data","SELECT DISTINCT p.*\n             FROM neumann_probes p\n             LEFT JOIN probe_"]
    [8,"Sending data","SELECT DISTINCT p.*\n             FROM neumann_probes p\n             LEFT JOIN probe_"]
    [7,"Sending data","SELECT DISTINCT p.*\n             FROM neumann_probes p\n             LEFT JOIN probe_"]
    [6,"Sending data","SELECT DISTINCT p.*\n             FROM neumann_probes p\n             LEFT JOIN probe_"]
    [6,"Sending data","SELECT DISTINCT p.*\n             FROM neumann_probes p\n             LEFT JOIN probe_"]
    [2,"Sending data","SELECT DISTINCT coverage.scut_network_id\n             FROM visited_sectors visited\n "]
    [3,"Sending data","SELECT DISTINCT p.*\n             FROM neumann_probes p\n             LEFT JOIN probe_"]
    ✓ • 112ms

## Activity

    $ ssh -i /home/gnieark/id_tempkeylnmp -o BatchMode=yes -o ConnectTimeout=6 root@192.168.100.20 'cd /var/www/neumann-probe.tinad.fr && runuser -u www-data -- php <<'\''VNGPHP'\''
        <?php
        use VonNeumannGame\AppFactory;
        use VonNeumannGame\Sector\{SectorContentGenerator, SectorCoordinates, SectorFileRepository, SectorService, PlayerReferenceFrame, Planet, SectorContent};
        use VonNeumannGame\Repository\{NeumannProbeRepository,PlayerRepository,ReliquaryRepository};
        require '\''vendor/autoload.php'\'';
        $root=getcwd();
        $factory = new AppFactory($root);
        $config = $factory->appConfig();
        $g=$factory->gameplayConfig();
        $pdo=$factory->pdo();
        $probe=(new NeumannProbeRepository($pdo,$g))->findById(700);
        $player=(new PlayerRepository($pdo))->findById($probe->playerId);
        $frame=new PlayerReferenceFrame($player->homeSector);
        $source=$frame->relativeToGlobal(1,4,9);
        $path=$config['\''universePath'\''];
        $files=new SectorFileRepository(str_starts_with($path, '\''/'\'') ? $path : $root . '\''/'\'' . $path);
        $sectors=new SectorService($files,new SectorContentGenerator($factory->universeConfig()),$config['\''worldSeed'\''],$pdo);
        $repo=new ReliquaryRepository($pdo);
        $placement=$factory->reliquaryPlacement($pdo,$sectors,$files);
        $content=$files->exists($source)?$files->load($source):$sectors->previewGeneration($source);
        echo '\''backup='\'',(int)file_exists('\''var/reliquary-700-149-before.json'\''),'\'' role='\'',$repo->world($source)['\''world_role'\'']??'\''none'\'',PHP_EOL;
        foreach ($pdo->query("SHOW FULL PROCESSLIST") as $r) {if($r['\''Command'\'']!=='\''Sleep'\'' && $r['\''Time'\'']>1) { $k=$r['\''State'\''].'\'' '\''.preg_replace('\''/[0-9]+/'\'','\''?'\'',substr($r['\''Info'\''],0,54));$groups[$k][]= $r['\''Time'\''];}}
        foreach($groups??[] as $k=>$v)echo $k,'\'' max='\'',max($v),'\'' count='\'',count($v),PHP_EOL;
        VNGPHP'
    backup=0 role=none
    Sending data SELECT sector_x,sector_y,sector_z FROM visited_sectors max=57 count=1
    Sending data SELECT DISTINCT p.*
                 FROM neumann_probes p max=29 count=14
    ✓ • 78ms

## Activity

    $ ssh -i /home/gnieark/id_tempkeylnmp -o BatchMode=yes -o ConnectTimeout=6 root@192.168.100.20 'cd /var/www/neumann-probe.tinad.fr && runuser -u www-data -- php <<'\''VNGPHP'\''
        <?php
        use VonNeumannGame\AppFactory;
        use VonNeumannGame\Sector\{SectorContentGenerator, SectorCoordinates, SectorFileRepository, SectorService, PlayerReferenceFrame, Planet, SectorContent};
        use VonNeumannGame\Repository\{NeumannProbeRepository,PlayerRepository,ReliquaryRepository};
        require '\''vendor/autoload.php'\'';
        $root=getcwd();
        $factory = new AppFactory($root);
        $config = $factory->appConfig();
        $g=$factory->gameplayConfig();
        $pdo=$factory->pdo();
        $probe=(new NeumannProbeRepository($pdo,$g))->findById(700);
        $player=(new PlayerRepository($pdo))->findById($probe->playerId);
        $frame=new PlayerReferenceFrame($player->homeSector);
        $source=$frame->relativeToGlobal(1,4,9);
        $path=$config['\''universePath'\''];
        $files=new SectorFileRepository(str_starts_with($path, '\''/'\'') ? $path : $root . '\''/'\'' . $path);
        $sectors=new SectorService($files,new SectorContentGenerator($factory->universeConfig()),$config['\''worldSeed'\''],$pdo);
        $repo=new ReliquaryRepository($pdo);
        $placement=$factory->reliquaryPlacement($pdo,$sectors,$files);
        $content=$files->exists($source)?$files->load($source):$sectors->previewGeneration($source);
        echo '\''backup='\'',(int)file_exists('\''var/reliquary-700-149-before.json'\''),'\'' role='\'',$repo->world($source)['\''world_role'\'']??'\''none'\'',PHP_EOL;
        foreach ($pdo->query("SHOW FULL PROCESSLIST") as $r) {if($r['\''Command'\'']!=='\''Sleep'\'' && $r['\''Time'\'']>1) { $k=$r['\''State'\''].'\'' '\''.preg_replace('\''/[0-9]+/'\'','\''?'\'',substr($r['\''Info'\''],0,54));$groups[$k][]= $r['\''Time'\''];}}
        foreach($groups??[] as $k=>$v)echo $k,'\'' max='\'',max($v),'\'' count='\'',count($v),PHP_EOL;
        foreach ($pdo->query("SHOW INDEX FROM visited_sectors") as $r)echo json_encode([$r['\''Key_name'\''],$r['\''Column_name'\''],$r['\''Cardinality'\'']]),PHP_EOL;
        foreach ($pdo->query("SHOW GLOBAL STATUS WHERE Variable_name IN ('\''Threads_running'\'','\''Innodb_row_lock_current_waits'\'')") as $r)echo json_encode($r),PHP_EOL;
        VNGPHP'
    backup=0 role=none
    Sending data SELECT sector_x,sector_y,sector_z FROM visited_sectors max=64 count=1
    Sending data SELECT DISTINCT p.*
                 FROM neumann_probes p max=29 count=6
    ["PRIMARY","id",228152]
    ["probe_id","probe_id",3002]
    ["probe_id","sector_x",45630]
    ["probe_id","sector_y",228152]
    ["probe_id","sector_z",228152]
    ["idx_visited_sectors_player_id","player_id",1885]
    ["idx_visited_sectors_player_coords","player_id",1825]
    ["idx_visited_sectors_player_coords","sector_x",16296]
    ["idx_visited_sectors_player_coords","sector_y",114076]
    ["idx_visited_sectors_player_coords","sector_z",228152]
    ["idx_visited_sectors_probe_id","probe_id",6337]
    {"Variable_name":"Innodb_row_lock_current_waits","Value":"0"}
    {"Variable_name":"Threads_running","Value":"19"}
    ✓ • 163ms

## Activity

    $ ssh -i /home/gnieark/id_tempkeylnmp -o BatchMode=yes root@192.168.100.20 'cd /var/www/neumann-probe.tinad.fr && runuser -u www-data -- env VNG_700_MODE=apply php' < var/migrate-reliquary-probe700.php
    Source eligible, conversion simulated, destination ungenerated.
    Committed.
    {"mission":1,"status":"available","source":{"x":1,"y":4,"z":9},"planet":"Asteria","otherObjectsAndResourcesPreserved":true,"destinationReady":true,"contact":null,"probe700":{"x":2,"y":3,"z":9},"transportEnabled":false}
    ✓ • 1m 25s

## Activity

    $ ssh -i /home/gnieark/id_tempkeylnmp -o BatchMode=yes -o ConnectTimeout=6 root@192.168.100.20 'cd /var/www/neumann-probe.tinad.fr && runuser -u www-data -- php <<'\''VNGPHP'\''
        <?php
        use VonNeumannGame\AppFactory;
        use VonNeumannGame\Sector\{SectorContentGenerator, SectorCoordinates, SectorFileRepository, SectorService, PlayerReferenceFrame, Planet, SectorContent};
        use VonNeumannGame\Repository\{NeumannProbeRepository,PlayerRepository,ReliquaryRepository};
        require '\''vendor/autoload.php'\'';
        $root=getcwd();
        $factory = new AppFactory($root);
        $config = $factory->appConfig();
        $g=$factory->gameplayConfig();
        $pdo=$factory->pdo();
        $probe=(new NeumannProbeRepository($pdo,$g))->findById(700);
        $player=(new PlayerRepository($pdo))->findById($probe->playerId);
        $frame=new PlayerReferenceFrame($player->homeSector);
        $source=$frame->relativeToGlobal(1,4,9);
        $path=$config['\''universePath'\''];
        $files=new SectorFileRepository(str_starts_with($path, '\''/'\'') ? $path : $root . '\''/'\'' . $path);
        $sectors=new SectorService($files,new SectorContentGenerator($factory->universeConfig()),$config['\''worldSeed'\''],$pdo);
        $repo=new ReliquaryRepository($pdo);
        $placement=$factory->reliquaryPlacement($pdo,$sectors,$files);
        $content=$files->exists($source)?$files->load($source):$sectors->previewGeneration($source);
        echo '\''backup='\'',(int)file_exists('\''var/reliquary-700-149-before.json'\''),'\'' role='\'',$repo->world($source)['\''world_role'\'']??'\''none'\'',PHP_EOL;
        foreach ($pdo->query("SHOW FULL PROCESSLIST") as $r) {if($r['\''Command'\'']!=='\''Sleep'\'' && $r['\''Time'\'']>1) { $k=$r['\''State'\''].'\'' '\''.preg_replace('\''/[0-9]+/'\'','\''?'\'',substr($r['\''Info'\''],0,54));$groups[$k][]= $r['\''Time'\''];}}
        foreach($groups??[] as $k=>$v)echo $k,'\'' max='\'',max($v),'\'' count='\'',count($v),PHP_EOL;
        foreach ($pdo->query("SELECT TIME,STATE,EXAMINED_ROWS,PROGRESS FROM information_schema.processlist WHERE info LIKE '\''SELECT sector_x,sector_y,sector_z FROM visited_sectors%'\''") as $r)echo json_encode($r),PHP_EOL;
        VNGPHP'
    backup=1 role=source
    ✓ • 118ms

## Activity

    $ ssh -i /home/gnieark/id_tempkeylnmp -o BatchMode=yes root@192.168.100.20 'cd /var/www/neumann-probe.tinad.fr && runuser -u www-data -- env VNG_700_MODE=verify php' < var/migrate-reliquary-probe700.php
    {"mission":1,"status":"available","source":{"x":1,"y":4,"z":9},"planet":"Asteria","otherObjectsAndResourcesPreserved":true,"destinationReady":true,"contact":null,"probe700":{"x":2,"y":3,"z":9},"transportEnabled":false}
    ✓ • 87ms

## Assistant

C’est fait en production.

- **Secteur relatif `1:4:9`** — la deuxième planète est devenue Asteria, avec la mission du Reliquaire ancestral.
- La planète sœur Hesperia est créée et prête.
- Les ressources et les autres objets du secteur sont préservés.
- La mission est disponible et la sonde 700 n’a pas bougé.

Vous pouvez effectuer le déplacement. Le premier contact devrait se déclencher à l’arrivée.

**Attention pour le lot 2** — les interventions des Others pendant le transport sont actuellement désactivées en production (`transport.enabled = false`). J’ai laissé cette configuration inchangée.

## User

https://neumann-probe.net/api/probe/700/sector a mis 20 s à répondre tu peux regarder si tu vois des problemes sur le serveur?

## Assistant

Je vais comparer les horaires de la requête et du placement du Reliquaire, puis vérifier les journaux Nginx, PHP-FPM et MariaDB pour voir si le ralentissement persiste.

## Activity

    $ ssh -i /home/gnieark/id_tempkeylnmp -o BatchMode=yes -o ConnectTimeout=6 root@192.168.100.20 'date -Is; uptime; free -h; df -h / /var/lib/mysql; ls -l /var/log/nginx/*access* | head -28; grep -En '\''access_log|error_log|server_name|fastcgi_pass'\'' /etc/nginx/sites-enabled/*neumann*; grep -nE '\''log_format|request_time|access_log'\'' /etc/nginx/nginx.conf; ls -l /var/log/php* | head -25; ps -eo user,comm,%cpu,%mem,rss,stat,etime --sort=-%cpu | head -18; vmstat 1 3'
    2026-12-31T14:01:02+01:00
     14:01:02 up 3 days,  3:18,  1 user,  load average: 0.23, 0.26, 0.24
                   total        used        free      shared  buff/cache   available
    Mem:           7.8Gi       894Mi       2.1Gi        89Mi       5.2Gi       6.9Gi
    Swap:          5.1Gi        96Mi       5.0Gi
    df: /var/lib/mysql: No such file or directory
    Filesystem      Size  Used Avail Use% Mounted on
    /dev/sda1        93G   61G   28G  69% /
    -rw-r----- 1 www-data adm         0 Dec 29 00:50 /var/log/nginx/access.log
    -rw-r----- 1 www-data adm     10839 Dec 28 22:00 /var/log/nginx/access.log.1
    -rw-r----- 1 www-data adm     84313 Dec 31 13:39 /var/log/nginx/adminVentresMous.access.log
    -rw-r----- 1 www-data adm    246478 Dec 31 00:00 /var/log/nginx/adminVentresMous.access.log.1
    -rw-r----- 1 www-data adm     18830 Dec 21 23:34 /var/log/nginx/adminVentresMous.access.log.10.gz
    -rw-r----- 1 www-data adm     30687 Dec 21 00:03 /var/log/nginx/adminVentresMous.access.log.11.gz
    -rw-r----- 1 www-data adm     27329 Dec 20 00:32 /var/log/nginx/adminVentresMous.access.log.12.gz
    -rw-r----- 1 www-data adm     31655 Dec 19 00:47 /var/log/nginx/adminVentresMous.access.log.13.gz
    -rw-r----- 1 www-data adm     29725 Dec 18 00:29 /var/log/nginx/adminVentresMous.access.log.14.gz
    -rw-r----- 1 www-data adm     29066 Dec 30 00:03 /var/log/nginx/adminVentresMous.access.log.2.gz
    -rw-r----- 1 www-data adm     25981 Dec 29 00:46 /var/log/nginx/adminVentresMous.access.log.3.gz
    -rw-r----- 1 www-data adm     20880 Dec 28 00:37 /var/log/nginx/adminVentresMous.access.log.4.gz
    -rw-r----- 1 www-data adm     35147 Dec 27 00:08 /var/log/nginx/adminVentresMous.access.log.5.gz
    -rw-r----- 1 www-data adm     28669 Dec 26 00:21 /var/log/nginx/adminVentresMous.access.log.6.gz
    -rw-r----- 1 www-data adm     37708 Dec 25 00:55 /var/log/nginx/adminVentresMous.access.log.7.gz
    -rw-r----- 1 www-data adm     19647 Dec 24 00:35 /var/log/nginx/adminVentresMous.access.log.8.gz
    -rw-r----- 1 www-data adm     26776 Dec 22 23:55 /var/log/nginx/adminVentresMous.access.log.9.gz
    -rw-r----- 1 www-data adm    728061 Dec 31 14:00 /var/log/nginx/blog-du-grouik.access.log
    -rw-r----- 1 www-data adm   1809099 Dec 31 00:00 /var/log/nginx/blog-du-grouik.access.log.1
    -rw-r----- 1 www-data adm    166670 Dec 22 00:01 /var/log/nginx/blog-du-grouik.access.log.10.gz
    -rw-r----- 1 www-data adm    171281 Dec 21 00:26 /var/log/nginx/blog-du-grouik.access.log.11.gz
    -rw-r----- 1 www-data adm    200778 Dec 20 00:45 /var/log/nginx/blog-du-grouik.access.log.12.gz
    -rw-r----- 1 www-data adm    110066 Dec 19 00:48 /var/log/nginx/blog-du-grouik.access.log.13.gz
    -rw-r----- 1 www-data adm    163317 Dec 18 00:46 /var/log/nginx/blog-du-grouik.access.log.14.gz
    -rw-r----- 1 www-data adm     99185 Dec 30 00:18 /var/log/nginx/blog-du-grouik.access.log.2.gz
    -rw-r----- 1 www-data adm    164036 Dec 29 00:48 /var/log/nginx/blog-du-grouik.access.log.3.gz
    -rw-r----- 1 www-data adm    105477 Dec 28 00:36 /var/log/nginx/blog-du-grouik.access.log.4.gz
    -rw-r----- 1 www-data adm    165321 Dec 27 00:08 /var/log/nginx/blog-du-grouik.access.log.5.gz
    6:    server_name neumann-probe.net;
    10:    access_log /var/log/nginx/neumann-probe.access.log;
    11:    error_log /var/log/nginx/neumann-probe.error.log;
    17:        access_log off;
    26:        fastcgi_pass unix:/run/php/php8.4-neumann-probe-fpm.sock;
    41:    access_log /var/log/nginx/access.log;
    -rw------- 1 root root  61716106 Dec 31 14:01 /var/log/php8.4-fpm.log
    -rw------- 1 root root  11883809 Dec 27 00:08 /var/log/php8.4-fpm.log.1
    -rw------- 1 root root    338788 Oct 25 00:49 /var/log/php8.4-fpm.log.10.gz
    -rw------- 1 root root    184224 Oct 18 00:02 /var/log/php8.4-fpm.log.11.gz
    -rw------- 1 root root    420780 Dec 20 00:41 /var/log/php8.4-fpm.log.2.gz
    -rw------- 1 root root    310316 Dec 13 00:55 /var/log/php8.4-fpm.log.3.gz
    -rw------- 1 root root    359295 Dec  6 00:49 /var/log/php8.4-fpm.log.4.gz
    -rw------- 1 root root    382141 Nov 29 00:00 /var/log/php8.4-fpm.log.5.gz
    -rw------- 1 root root    334536 Nov 22 00:04 /var/log/php8.4-fpm.log.6.gz
    -rw------- 1 root root    339373 Nov 15 00:57 /var/log/php8.4-fpm.log.7.gz
    -rw------- 1 root root    365960 Nov  8 00:00 /var/log/php8.4-fpm.log.8.gz
    -rw------- 1 root root    345907 Nov  1 00:08 /var/log/php8.4-fpm.log.9.gz
    -rw------- 1 root root      2069 Nov 15 13:36 /var/log/php8.4-jdrtinad-fpm.slow.log
    -rw------- 1 root root 434553863 Dec 31 14:01 /var/log/php8.4-neumann-probe-fpm.slow.log
    USER     COMMAND         %CPU %MEM   RSS STAT     ELAPSED
    root     systemd         57.5  0.1 12176 Ss         00:00
    root     sshd-session     3.9  0.1 11068 Ss         00:00
    www-data php8.4           3.4  0.8 66960 Ss    1-02:41:50
    www-data php-fpm8.4       2.9  0.4 33528 S          00:05
    www-data php-fpm8.4       1.1  0.4 36244 S          00:05
    www-data php-fpm8.4       1.1  0.4 35604 S          00:55
    www-data php-fpm8.4       0.9  0.4 38152 S          00:54
    www-data php-fpm8.4       0.9  0.4 39332 S          00:21
    www-data php-fpm8.4       0.9  0.4 35784 S          01:05
    www-data php-fpm8.4       0.8  0.4 35104 S          00:22
    www-data php-fpm8.4       0.7  0.4 36116 S          01:05
    redis    redis-server     0.6  0.0  6616 Ssl   3-03:18:39
    www-data php-fpm8.4       0.5  0.4 37660 S          31:54
    www-data php-fpm8.4       0.5  0.4 38612 S          01:10
    www-data php-fpm8.4       0.5  0.4 35016 S          00:23
    www-data php-fpm8.4       0.5  0.4 35928 S          01:06
    www-data php-fpm8.4       0.4  0.4 37884 S          01:20
    procs -----------memory---------- ---swap-- -----io---- -system-- -------cpu-------
     r  b   swpd   free   buff  cache   si   so    bi    bo   in   cs us sy id wa st gu
     1  0  98660 2187648 935048 4496008   31   39  1040   109 4248    6  4  3 92  1  0  0
     0  0  98660 2188344 935048 4496356    0    0     0     0 4822 2748  4  2 93  0  0  0
     0  0  98660 2202496 935056 4496352    0    0     4    96 6618 4416  5  2 93  0  0  0
    ✓ • 2.39s

## Activity

    $ ssh -i /home/gnieark/id_tempkeylnmp -o BatchMode=yes -o ConnectTimeout=6 root@192.168.100.20 'date -Is; grep -E '\''^([;]?pm\.|request_slowlog_timeout|access.log|slowlog|request_terminate_timeout)'\'' /etc/php/8.4/fpm/pool.d/*neumann* | head -35; grep -F '\''GET /api/probe/700/sector '\'' /var/log/nginx/neumann-probe.access.log | tail -15 | awk '\''{print $4,$5,$6,$7,$9,$10}'\''; tail -25000 /var/log/php8.4-fpm.log | grep -E '\''max_children|seems busy|/api/probe/700/sector[ "[:punct:]]'\'' | tail -24 | cut -c1-240; tail -37 /var/log/php8.4-neumann-probe-fpm.slow.log; tail -4 /var/log/nginx/neumann-probe.error.log | cut -c1-105; cd /var/www/neumann-probe.tinad.fr && stat -c '\''%y'\'' var/reliquary-700-149-before.json'
    2026-12-31T14:01:14+01:00
    pm.max_children = 16
    pm.start_servers = 4
    pm.min_spare_servers = 2
    pm.max_spare_servers = 6
    pm.max_requests = 500
    pm.status_path = /fpm-status
    request_slowlog_timeout = 3s
    request_terminate_timeout = 75s
    slowlog = /var/log/php8.4-neumann-probe-fpm.slow.log
    [31/Dec/2026:13:58:34 +0100] "GET /api/probe/700/sector 200 6235
    [31/Dec/2026:13:58:39 +0100] "GET /api/probe/700/sector 200 6235
    [31/Dec/2026:13:58:49 +0100] "GET /api/probe/700/sector 200 6235
    [31/Dec/2026:13:58:59 +0100] "GET /api/probe/700/sector 200 6235
    [31/Dec/2026:13:59:12 +0100] "GET /api/probe/700/sector 200 6235
    [31/Dec/2026:13:59:26 +0100] "GET /api/probe/700/sector 200 6235
    [31/Dec/2026:13:59:33 +0100] "GET /api/probe/700/sector 200 6235
    [31/Dec/2026:13:59:33 +0100] "GET /api/probe/700/sector 200 6235
    [31/Dec/2026:13:59:44 +0100] "GET /api/probe/700/sector 200 6235
    [31/Dec/2026:13:59:58 +0100] "GET /api/probe/700/sector 200 6235
    [31/Dec/2026:14:00:15 +0100] "GET /api/probe/700/sector 200 6235
    [31/Dec/2026:14:00:31 +0100] "GET /api/probe/700/sector 200 6235
    [31/Dec/2026:14:00:46 +0100] "GET /api/probe/700/sector 200 6235
    [31/Dec/2026:14:01:02 +0100] "GET /api/probe/700/sector 200 6235
    [31/Dec/2026:14:01:12 +0100] "GET /api/probe/700/sector 200 6235
    [31-Dec-2026 13:47:15] WARNING: [pool neumann-probe] server reached pm.max_children setting (16), consider raising it
    [31-Dec-2026 13:47:53] WARNING: [pool neumann-probe] server reached pm.max_children setting (16), consider raising it
    [31-Dec-2026 13:49:24] WARNING: [pool neumann-probe] seems busy (you may need to increase pm.start_servers, or pm.min/max_spare_servers), spawning 8 children, there are 1 idle, and 14 total children
    [31-Dec-2026 13:49:25] WARNING: [pool neumann-probe] seems busy (you may need to increase pm.start_servers, or pm.min/max_spare_servers), spawning 16 children, there are 0 idle, and 15 total children
    [31-Dec-2026 13:49:26] WARNING: [pool neumann-probe] server reached pm.max_children setting (16), consider raising it
    [31-Dec-2026 13:50:02] WARNING: [pool neumann-probe] seems busy (you may need to increase pm.start_servers, or pm.min/max_spare_servers), spawning 8 children, there are 0 idle, and 12 total children
    [31-Dec-2026 13:50:40] WARNING: [pool neumann-probe] seems busy (you may need to increase pm.start_servers, or pm.min/max_spare_servers), spawning 8 children, there are 0 idle, and 11 total children
    [31-Dec-2026 13:51:48] WARNING: [pool neumann-probe] seems busy (you may need to increase pm.start_servers, or pm.min/max_spare_servers), spawning 8 children, there are 0 idle, and 10 total children
    [31-Dec-2026 13:51:49] WARNING: [pool neumann-probe] seems busy (you may need to increase pm.start_servers, or pm.min/max_spare_servers), spawning 16 children, there are 0 idle, and 12 total children
    [31-Dec-2026 13:51:50] WARNING: [pool neumann-probe] seems busy (you may need to increase pm.start_servers, or pm.min/max_spare_servers), spawning 32 children, there are 0 idle, and 14 total children
    [31-Dec-2026 13:52:12] WARNING: [pool neumann-probe] server reached pm.max_children setting (16), consider raising it
    [31-Dec-2026 13:52:56] WARNING: [pool neumann-probe] server reached pm.max_children setting (16), consider raising it
    [31-Dec-2026 13:53:22] WARNING: [pool neumann-probe] server reached pm.max_children setting (16), consider raising it
    [31-Dec-2026 13:54:02] WARNING: [pool neumann-probe] server reached pm.max_children setting (16), consider raising it
    [31-Dec-2026 13:54:44] WARNING: [pool neumann-probe] server reached pm.max_children setting (16), consider raising it
    [31-Dec-2026 13:55:10] WARNING: [pool neumann-probe] server reached pm.max_children setting (16), consider raising it
    [31-Dec-2026 13:56:46] WARNING: [pool neumann-probe] server reached pm.max_children setting (16), consider raising it
    [31-Dec-2026 13:57:43] WARNING: [pool neumann-probe] server reached pm.max_children setting (16), consider raising it
    [31-Dec-2026 13:57:58] WARNING: [pool neumann-probe] server reached pm.max_children setting (16), consider raising it
    [31-Dec-2026 13:59:07] WARNING: [pool neumann-probe] server reached pm.max_children setting (16), consider raising it
    [31-Dec-2026 13:59:26] WARNING: [pool neumann-probe] server reached pm.max_children setting (16), consider raising it
    [31-Dec-2026 14:00:09] WARNING: [pool neumann-probe] server reached pm.max_children setting (16), consider raising it
    [31-Dec-2026 14:00:42] WARNING: [pool neumann-probe] server reached pm.max_children setting (16), consider raising it
    [31-Dec-2026 14:01:00] WARNING: [pool neumann-probe] server reached pm.max_children setting (16), consider raising it
    [0x00007ffa66a13d70] execute() /var/www/neumann-probe.tinad.fr/src/Repository/NeumannProbeRepository.php:173
    [0x00007ffa66a13ce0] findObservableCandidatesBySector() /var/www/neumann-probe.tinad.fr/src/Http/ApiKernel.php:3215
    [0x00007ffa66a13be0] observedProbePresence() /var/www/neumann-probe.tinad.fr/src/Http/ApiKernel.php:3038
    [0x00007ffa66a13b40] withObservedProbePresence() /var/www/neumann-probe.tinad.fr/src/Http/ApiKernel.php:1696
    [0x00007ffa66a13a50] probeSectorResponse() /var/www/neumann-probe.tinad.fr/src/Http/ApiKernel.php:366
    [0x00007ffa66a139d0] {closure:{closure:VonNeumannGame\Http\ApiKernel::routes():366}:366}() /var/www/neumann-probe.tinad.fr/src/Http/ApiKernel.php:1245
    [0x00007ffa66a13930] {closure:VonNeumannGame\Http\ApiKernel::protectedProbeRoute():1239}() /var/www/neumann-probe.tinad.fr/src/Http/ApiKernel.php:498
    [0x00007ffa66a13880] handleAuthenticatedRequest() /var/www/neumann-probe.tinad.fr/src/Http/ApiKernel.php:491
    [0x00007ffa66a137f0] {closure:VonNeumannGame\Http\ApiKernel::protectedRoute():490}() /var/www/neumann-probe.tinad.fr/src/Http/ApiKernel.php:116
    [0x00007ffa66a13770] errorHandledResponse() /var/www/neumann-probe.tinad.fr/src/Http/ApiKernel.php:490
    [0x00007ffa66a13640] protectedRoute() /var/www/neumann-probe.tinad.fr/src/Http/ApiKernel.php:1235
    [0x00007ffa66a135a0] protectedProbeRoute() /var/www/neumann-probe.tinad.fr/src/Http/ApiKernel.php:366
    [0x00007ffa66a13510] {closure:VonNeumannGame\Http\ApiKernel::routes():366}() /var/www/neumann-probe.tinad.fr/src/Http/ApiRoute.php:60
    [0x00007ffa66a13470] dispatch() /var/www/neumann-probe.tinad.fr/src/Http/ApiRouter.php:26
    [0x00007ffa66a133d0] dispatch() /var/www/neumann-probe.tinad.fr/src/Http/ApiKernel.php:110
    [0x00007ffa66a13320] {closure:VonNeumannGame\Http\ApiKernel::handle():109}() /var/www/neumann-probe.tinad.fr/src/Http/ApiKernel.php:116
    [0x00007ffa66a132a0] errorHandledResponse() /var/www/neumann-probe.tinad.fr/src/Http/ApiKernel.php:109
    [0x00007ffa66a131c0] handle() /var/www/neumann-probe.tinad.fr/public/index.php:35
    
    [31-Dec-2026 14:01:13]  [pool neumann-probe] pid 71043
    script_filename = /var/www/neumann-probe.tinad.fr/public/index.php
    [0x00007ffa66a13c10] execute() /var/www/neumann-probe.tinad.fr/src/Repository/NeumannProbeRepository.php:173
    [0x00007ffa66a13b80] findObservableCandidatesBySector() /var/www/neumann-probe.tinad.fr/src/Http/ApiKernel.php:3215
    [0x00007ffa66a13a80] observedProbePresence() /var/www/neumann-probe.tinad.fr/src/Http/ApiKernel.php:3038
    [0x00007ffa66a139e0] withObservedProbePresence() /var/www/neumann-probe.tinad.fr/src/Http/ApiKernel.php:1696
    [0x00007ffa66a138f0] probeSectorResponse() /var/www/neumann-probe.tinad.fr/src/Http/ApiKernel.php:323
    [0x00007ffa66a13880] {closure:{closure:VonNeumannGame\Http\ApiKernel::routes():323}:323}() /var/www/neumann-probe.tinad.fr/src/Http/ApiKernel.php:498
    [0x00007ffa66a137d0] handleAuthenticatedRequest() /var/www/neumann-probe.tinad.fr/src/Http/ApiKernel.php:491
    [0x00007ffa66a13740] {closure:VonNeumannGame\Http\ApiKernel::protectedRoute():490}() /var/www/neumann-probe.tinad.fr/src/Http/ApiKernel.php:116
    [0x00007ffa66a136c0] errorHandledResponse() /var/www/neumann-probe.tinad.fr/src/Http/ApiKernel.php:490
    [0x00007ffa66a13590] protectedRoute() /var/www/neumann-probe.tinad.fr/src/Http/ApiKernel.php:323
    [0x00007ffa66a13510] {closure:VonNeumannGame\Http\ApiKernel::routes():323}() /var/www/neumann-probe.tinad.fr/src/Http/ApiRoute.php:60
    [0x00007ffa66a13470] dispatch() /var/www/neumann-probe.tinad.fr/src/Http/ApiRouter.php:26
    [0x00007ffa66a133d0] dispatch() /var/www/neumann-probe.tinad.fr/src/Http/ApiKernel.php:110
    [0x00007ffa66a13320] {closure:VonNeumannGame\Http\ApiKernel::handle():109}() /var/www/neumann-probe.tinad.fr/src/Http/ApiKernel.php:116
    [0x00007ffa66a132a0] errorHandledResponse() /var/www/neumann-probe.tinad.fr/src/Http/ApiKernel.php:109
    [0x00007ffa66a131c0] handle() /var/www/neumann-probe.tinad.fr/public/index.php:35
    2026-12-31 13:56:36.272000000 +0100
    ✓ • 221ms

## Activity

    $ sed -n '119,199p' src/Repository/NeumannProbeRepository.php; sed -n '3188,3260p' src/Http/ApiKernel.php; sed -n '412,445p' src/Database/SchemaInitializer.php; rg -n 'idx_.*movements' src/Database/SchemaInitializer.php; git log -4 --oneline -- src/Repository/NeumannProbeRepository.php
                return $callback();
            });
            // A causal movement may finalize its loss in an after-commit callback.
            if ($result instanceof NeumannProbe && $this->findById($result->id) === null) {
                $loss = (new ProbeReinstantiationRepository($this->pdo))->loss($result->id);
                if ($loss !== null && $loss['replacement_probe_id'] !== null) {
                    return $this->findById((int) $loss['replacement_probe_id']) ?? $result;
                }
            }
            return $result;
        }
    
        /**
         * @return array<NeumannProbe>
         */
        public function findBySector(SectorCoordinates $sector, ?int $excludeId = null): array
        {
            $sql = 'SELECT * FROM neumann_probes WHERE sector_x = :x AND sector_y = :y AND sector_z = :z';
            $params = [
                'x' => $sector->getX(),
                'y' => $sector->getY(),
                'z' => $sector->getZ(),
            ];
            if ($excludeId !== null) {
                $sql .= ' AND id != :exclude_id';
                $params['exclude_id'] = $excludeId;
            }
            $sql .= ' ORDER BY id ASC';
    
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
    
            return array_map(fn(array $row): NeumannProbe => $this->hydrate($row), $stmt->fetchAll());
        }
    
        /**
         * Returns probes whose persisted sector or active movement destination may
         * make them observable in the requested sector. The movement service must
         * still resolve the live phase and final observable sector.
         *
         * @return array<NeumannProbe>
         */
        public function findObservableCandidatesBySector(SectorCoordinates $sector): array
        {
            $stmt = $this->pdo->prepare(
                "SELECT DISTINCT p.*
                 FROM neumann_probes p
                 LEFT JOIN probe_movements m
                   ON m.probe_id = p.id
                  AND m.status IN ('preparing', 'accelerating', 'cruising', 'decelerating')
                 WHERE (p.sector_x = :current_x AND p.sector_y = :current_y AND p.sector_z = :current_z)
                    OR (m.target_x = :target_x AND m.target_y = :target_y AND m.target_z = :target_z)
                 ORDER BY p.id ASC"
            );
            $stmt->execute([
                'current_x' => $sector->getX(),
                'current_y' => $sector->getY(),
                'current_z' => $sector->getZ(),
                'target_x' => $sector->getX(),
                'target_y' => $sector->getY(),
                'target_z' => $sector->getZ(),
            ]);
    
            return array_map(fn(array $row): NeumannProbe => $this->hydrate($row), $stmt->fetchAll());
        }
    
        /**
         * @return array<NeumannProbe>
         */
        public function findWithinRange(SectorCoordinates $sector, int $radius, ?int $excludeId = null): array
        {
            $radius = max(0, $radius);
            $sql = 'SELECT * FROM neumann_probes
                    WHERE sector_x BETWEEN :min_x AND :max_x
                      AND sector_y BETWEEN :min_y AND :max_y
                      AND sector_z BETWEEN :min_z AND :max_z';
            $params = [
                'min_x' => $sector->getX() - $radius,
                'max_x' => $sector->getX() + $radius,
                'min_y' => $sector->getY() - $radius,
                'max_y' => $sector->getY() + $radius,
            }
    
            return $this->probes->findById($relay->createdByProbeId)?->name ?? 'death probe';
        }
    
        private function scutNetworkReferenceArray(ScutNetwork $network): array
        {
            return [
                'id' => $network->id,
                'name' => $network->name,
            ];
        }
    
        private function scutNetworkArray(ScutNetwork $network): array
        {
            return $this->scutNetworkReferenceArray($network) + [
                'createdAt' => $network->createdAt,
                'updatedAt' => $network->updatedAt,
            ];
        }
    
        /**
         * @return array<array{id:int, name:string, status:string, moving:bool, owned:bool}>
         */
        private function observedProbePresence(NeumannProbe $probe, SectorCoordinates $sector): array
        {
            $observed = [];
            foreach ($this->probes->findObservableCandidatesBySector($sector) as $otherProbe) {
                if ($otherProbe->id === $probe->id) {
                    continue;
                }
                $otherProbe = $this->movements->refreshProbeMovementState($otherProbe);
                $movement = $this->movements->activeMovementForProbe($otherProbe);
                $observableSector = $this->movements->observableSectorFor($otherProbe, $movement);
                if ($observableSector === null || !$observableSector->equals($sector)) {
                    continue;
                }
    
                $observed[] = [
                    'id' => $otherProbe->id,
                    'name' => $otherProbe->name,
                    'status' => $otherProbe->status->value,
                    'moving' => $movement !== null,
                    'owned' => $otherProbe->playerId === $probe->playerId,
                ];
            }
    
            return $observed;
        }
    
        private function probeArray(Player $player, NeumannProbe $probe, array $relative): array
        {
            $movement = $this->movements->activeMovementForProbe($probe);
            $latest = $movement ?? $this->movements->latestMovementForProbe($probe);
            $sensorMode = $this->movements->sensorModeFor($movement, $probe->status);
    
            return [
                'id' => $probe->id,
                'name' => $probe->name,
                'model' => $probe->model,
                'status' => $probe->status->value,
                'fuel' => [
                    'deuterium' => $probe->deuteriumStock,
                    'maxDeuterium' => $this->mannies->maxDeuteriumPercentForProbe($probe),
                ],
                'sensorMode' => $sensorMode,
                'sector' => $movement === null ? ['relative' => $relative] : null,
                'navigation' => [
                    'velocityC' => $probe->velocityC,
                    'accelerationCPerDay' => $probe->accelerationCPerDay,
                    'direction' => $probe->direction->toArray(),
                ],
                'movement' => $latest !== null ? $this->movementArray($player, $latest, $movement !== null) : null,
                    player_name $text NOT NULL,
                    created_at $text NOT NULL,
                    PRIMARY KEY(container_object_id, player_id, name),
                    FOREIGN KEY(container_object_id) REFERENCES detached_storage_containers(object_id) ON DELETE CASCADE
                )",
                "CREATE TABLE IF NOT EXISTS probe_movements (
                    id $id,
                    probe_id INTEGER NOT NULL,
                    origin_x INTEGER NOT NULL,
                    origin_y INTEGER NOT NULL,
                    origin_z INTEGER NOT NULL,
                    target_x INTEGER NOT NULL,
                    target_y INTEGER NOT NULL,
                    target_z INTEGER NOT NULL,
                    distance INTEGER NOT NULL,
                    status $text NOT NULL,
                    started_at $text NOT NULL,
                    preparation_ends_at $text NOT NULL,
                    acceleration_ends_at $text NOT NULL,
                    cruise_ends_at $text NOT NULL,
                    deceleration_ends_at $text NOT NULL,
                    arrival_at $text NOT NULL,
                    fuel_cost_deuterium $decimal NOT NULL,
                    destruction_checked_at $nullableText,
                    destroyed_at $nullableText,
                    destruction_reason $nullableText,
                    created_at $text NOT NULL,
                    updated_at $text NOT NULL$activeMovementColumn,
                    FOREIGN KEY(probe_id) REFERENCES neumann_probes(id)
                )",
                "CREATE INDEX IF NOT EXISTS idx_probe_movements_probe_status ON probe_movements(probe_id, status)",
                $this->driver === 'sqlite'
                    ? "CREATE UNIQUE INDEX IF NOT EXISTS idx_probe_movements_one_active_per_probe ON probe_movements(probe_id) WHERE status IN ('preparing','accelerating','cruising','decelerating')"
                    : "CREATE UNIQUE INDEX IF NOT EXISTS idx_probe_movements_one_active_per_probe ON probe_movements(active_probe_id)",
    442:            "CREATE INDEX IF NOT EXISTS idx_probe_movements_probe_status ON probe_movements(probe_id, status)",
    444:                ? "CREATE UNIQUE INDEX IF NOT EXISTS idx_probe_movements_one_active_per_probe ON probe_movements(probe_id) WHERE status IN ('preparing','accelerating','cruising','decelerating')"
    445:                : "CREATE UNIQUE INDEX IF NOT EXISTS idx_probe_movements_one_active_per_probe ON probe_movements(active_probe_id)",
    931:            "CREATE INDEX IF NOT EXISTS idx_others_movements_ship_phase ON others_movements(ship_id, phase)",
    542ac04 scut merge alert
    431981e 4 bis
    5c5cc8e lot 4
    29d91b2 Removesqlonmetier (#64)
    ✓ • 0ms

## Activity

    $ ssh -i /home/gnieark/id_tempkeylnmp -o BatchMode=yes -o ConnectTimeout=6 root@192.168.100.20 'cd /var/www/neumann-probe.tinad.fr && runuser -u www-data -- php <<'\''VNGPHP'\''
        <?php
        require '\''vendor/autoload.php'\'';$pdo=(new VonNeumannGame\AppFactory(getcwd()))->pdo();function out($sql){global $pdo;foreach($pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $r)echo json_encode($r),PHP_EOL;}
        out("SELECT NOW(),VERSION(),@@performance_schema,@@slow_query_log,@@innodb_buffer_pool_size,@@max_connections");
        out("SHOW GLOBAL STATUS WHERE Variable_name IN ('\''Threads_running'\'','\''Threads_connected'\'','\''Innodb_row_lock_current_waits'\'','\''Innodb_buffer_pool_reads'\'','\''Innodb_buffer_pool_read_requests'\'','\''Innodb_buffer_pool_pages_free'\'','\''Innodb_data_pending_reads'\'','\''Innodb_data_reads'\'','\''Uptime'\'')");
        out("SELECT COUNT(*) AS n,MAX(TIME) AS seconds,STATE, CASE WHEN INFO LIKE '\''SELECT DISTINCT p.%'\'' THEN '\''presence'\'' ELSE '\''other'\'' END AS req FROM information_schema.processlist WHERE command != '\''Sleep'\'' GROUP BY STATE,req");out("SELECT TABLE_NAME,TABLE_ROWS,round(DATA_LENGTH/1048576) AS mb,round(INDEX_LENGTH/1048576) AS idx_mb FROM information_schema.tables WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('\''neumann_probes'\'','\''probe_movements'\'','\''visited_sectors'\'')");
        out("SELECT COLUMN_NAME,GENERATION_EXPRESSION FROM information_schema.columns WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='\''probe_movements'\'' AND COLUMN_NAME='\''active_probe_id'\''");$coords=$pdo->query('\''SELECT sector_x,sector_y,sector_z FROM neumann_probes WHERE id=700'\'')->fetch(PDO::FETCH_NUM);
        $xyz=array_map('\''intval'\'',$coords);
        $orig="SELECT DISTINCT p.* FROM neumann_probes p LEFT JOIN probe_movements m ON m.probe_id=p.id AND m.status IN ('\''preparing'\'','\''accelerating'\'','\''cruising'\'','\''decelerating'\'') WHERE (p.sector_x=? AND p.sector_y=? AND p.sector_z=?) OR (m.target_x=? AND m.target_y=? AND m.target_z=?) ORDER BY p.id ASC";
        $fast="SELECT p.* FROM neumann_probes p JOIN (SELECT id FROM neumann_probes WHERE sector_x=? AND sector_y=? AND sector_z=? UNION SELECT active_probe_id FROM probe_movements WHERE active_probe_id IS NOT NULL AND target_x=? AND target_y=? AND target_z=?) x ON x.id=p.id ORDER BY p.id ASC";
        foreach ([$orig,$fast] as $q) {$s=$pdo->prepare('\''EXPLAIN '\''.$q);$s->execute([...$xyz,...$xyz]);foreach($s->fetchAll(PDO::FETCH_ASSOC) as $r){unset($r['\''ref'\'']);echo json_encode($r),PHP_EOL;}}
        VNGPHP'
    {"NOW()":"2026-12-31 14:01:37","VERSION()":"10.11.19-MariaDB-0+deb12u1-log","@@performance_schema":0,"@@slow_query_log":1,"@@innodb_buffer_pool_size":134217728,"@@max_connections":151}
    {"Variable_name":"Innodb_buffer_pool_pages_free","Value":"930"}
    {"Variable_name":"Innodb_buffer_pool_read_requests","Value":"227646186096"}
    {"Variable_name":"Innodb_buffer_pool_reads","Value":"570729431"}
    {"Variable_name":"Innodb_data_pending_reads","Value":"6"}
    {"Variable_name":"Innodb_data_reads","Value":"571623268"}
    {"Variable_name":"Innodb_row_lock_current_waits","Value":"0"}
    {"Variable_name":"Threads_connected","Value":"16"}
    {"Variable_name":"Threads_running","Value":"14"}
    {"Variable_name":"Uptime","Value":"270425"}
    {"n":1,"seconds":0,"STATE":"Filling schema table","req":"other"}
    {"n":2,"seconds":3,"STATE":"Sending data","req":"other"}
    {"n":11,"seconds":8,"STATE":"Sending data","req":"presence"}
    {"TABLE_NAME":"neumann_probes","TABLE_ROWS":2328,"mb":"1","idx_mb":"0"}
    {"TABLE_NAME":"visited_sectors","TABLE_ROWS":228191,"mb":"23","idx_mb":"28"}
    {"TABLE_NAME":"probe_movements","TABLE_ROWS":273689,"mb":"98","idx_mb":"14"}
    {"COLUMN_NAME":"active_probe_id","GENERATION_EXPRESSION":"case when `status` in ('preparing','accelerating','cruising','decelerating') then `probe_id` else NULL end"}
    {"id":1,"select_type":"SIMPLE","table":"p","type":"index","possible_keys":"idx_neumann_probes_sector","key":"PRIMARY","key_len":"4","rows":"2328","Extra":"Using temporary"}
    {"id":1,"select_type":"SIMPLE","table":"m","type":"ref","possible_keys":"idx_probe_movements_probe_status","key":"idx_probe_movements_probe_status","key_len":"4","rows":"53","Extra":"Using where; Distinct"}
    {"id":1,"select_type":"PRIMARY","table":"<derived2>","type":"ALL","possible_keys":null,"key":null,"key_len":null,"rows":"603","Extra":"Using where; Using filesort"}
    {"id":1,"select_type":"PRIMARY","table":"p","type":"eq_ref","possible_keys":"PRIMARY","key":"PRIMARY","key_len":"4","rows":"1","Extra":""}
    {"id":2,"select_type":"DERIVED","table":"neumann_probes","type":"ref","possible_keys":"idx_neumann_probes_sector","key":"idx_neumann_probes_sector","key_len":"12","rows":"1","Extra":"Using index"}
    {"id":3,"select_type":"UNION","table":"probe_movements","type":"range","possible_keys":"idx_probe_movements_one_active_per_probe","key":"idx_probe_movements_one_active_per_probe","key_len":"5","rows":"602","Extra":"Using index condition; Using where"}
    {"id":null,"select_type":"UNION RESULT","table":"<union2,3>","type":"ALL","possible_keys":null,"key":null,"key_len":null,"rows":null,"Extra":""}
    ✓ • 363ms

## Activity

    $ ssh -i /home/gnieark/id_tempkeylnmp -o BatchMode=yes -o ConnectTimeout=6 root@192.168.100.20 'date -Is; tail -n 8 /var/log/php8.4-fpm.log | sed -E '\''s#(GET|POST|DELETE|PUT|PATCH) [^"]+#\1 [path]#g'\'' | cut -c1-230; tail -c 26000000 /var/log/php8.4-neumann-probe-fpm.slow.log | awk '\''/^\[31-Dec-2026 (13:[345]|14:0)/ {b=substr($2,1,4)"0";n[b]++;next} /findObservableCandidatesBySector\(\)/ && b {a[b]++} /probeSectorResponse\(\)/ && b {c[b]++} END {for(i in n) print i,n[i],a[i],c[i]}'\'' | sort; tail -c 20000000 /var/log/php8.4-fpm.log | awk '\''/^\[31-Dec-2026 (13:[345]|14:0)/ && /pool neumann-probe/ {b=substr($2,1,4)"0"; if(/max_children/)m[b]++;if(/executing too slow/){n[b]++};if(/execution timed out/)t[b]++} END{for(i in n)print i,n[i],m[i]+0,t[i]+0}'\'' | sort; tail -c 26000000 /var/log/nginx/neumann-probe.access.log | awk '\''$4~/31\/Dec\/2026:(13:[345]|14:0)/ {b=substr($4,14,4)"0"; n[b]++; if($9>=500)e[b]++;if($9==499)k[b]++; if($7~/^\/api\/probe\/[0-9]+\/sector$/)s[b]++} END{for(i in n)print i,n[i],s[i],e[i]+0,k[i]+0}'\'' | sort; command -v cgi-fcgi; ss -xln | grep '\''neumann-probe'\'''
    2026-12-31T14:01:50+01:00
    [31-Dec-2026 14:01:45] NOTICE: finished trace of 71045
    [31-Dec-2026 14:01:45] NOTICE: child 71155 stopped for tracing
    [31-Dec-2026 14:01:45] NOTICE: about to trace 71155
    [31-Dec-2026 14:01:45] NOTICE: finished trace of 71155
    [31-Dec-2026 14:01:50] WARNING: [pool neumann-probe] child 71114, script '/var/www/neumann-probe.tinad.fr/public/index.php' (request: "GET [path]") executing too slow (3.074697 sec), logging
    [31-Dec-2026 14:01:50] NOTICE: child 71114 stopped for tracing
    [31-Dec-2026 14:01:50] NOTICE: about to trace 71114
    [31-Dec-2026 14:01:50] NOTICE: finished trace of 71114
    13:30 345 304 315
    13:40 398 351 356
    13:50 479 425 429
    14:00 123 116 116
    13:30 345 7 0
    13:40 398 8 0
    13:50 479 11 0
    14:00 123 4 0
    13:30 4610 588 0 16
    13:40 4354 608 0 13
    13:50 3516 498 1 25
    14:00 712 120 0 0
    u_str LISTEN 0      4096       /run/php/php8.4-neumann-probe-fpm.sock 11191992            * 0
    ✓ • 903ms

## Assistant

Le problème persiste et les journaux le montrent déjà avant le placement du Reliquaire. PHP-FPM atteint régulièrement ses 16 processus occupés. Entre 13 h 50 et 14 h, 425 des 479 traces lentes pointent vers la recherche des sondes visibles. Je vais vérifier le plan SQL et chronométrer une variante en lecture seule.

## Activity

    $ ssh -i /home/gnieark/id_tempkeylnmp -o BatchMode=yes -o ConnectTimeout=6 root@192.168.100.20 'cd /var/www/neumann-probe.tinad.fr && runuser -u www-data -- php <<'\''VNGPHP'\''
        <?php
        require '\''vendor/autoload.php'\'';$pdo=(new VonNeumannGame\AppFactory(getcwd()))->pdo();function out($sql){global $pdo;foreach($pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $r)echo json_encode($r),PHP_EOL;}
        out("SELECT NOW(),VERSION(),@@performance_schema,@@slow_query_log,@@innodb_buffer_pool_size,@@max_connections");
        out("SHOW GLOBAL STATUS WHERE Variable_name IN ('\''Threads_running'\'','\''Threads_connected'\'','\''Innodb_row_lock_current_waits'\'','\''Innodb_buffer_pool_reads'\'','\''Innodb_buffer_pool_read_requests'\'','\''Innodb_buffer_pool_pages_free'\'','\''Innodb_data_pending_reads'\'','\''Innodb_data_reads'\'','\''Uptime'\'')");
        out("SELECT COUNT(*) AS n,MAX(TIME) AS seconds,STATE, CASE WHEN INFO LIKE '\''SELECT DISTINCT p.%'\'' THEN '\''presence'\'' ELSE '\''other'\'' END AS req FROM information_schema.processlist WHERE command != '\''Sleep'\'' GROUP BY STATE,req");$coords=$pdo->query('\''SELECT sector_x,sector_y,sector_z FROM neumann_probes WHERE id=700'\'')->fetch(PDO::FETCH_NUM);
        $xyz=array_map('\''intval'\'',$coords);
        $orig="SELECT DISTINCT p.* FROM neumann_probes p LEFT JOIN probe_movements m ON m.probe_id=p.id AND m.status IN ('\''preparing'\'','\''accelerating'\'','\''cruising'\'','\''decelerating'\'') WHERE (p.sector_x=? AND p.sector_y=? AND p.sector_z=?) OR (m.target_x=? AND m.target_y=? AND m.target_z=?) ORDER BY p.id ASC";
        $fast="SELECT p.* FROM neumann_probes p JOIN (SELECT id FROM neumann_probes WHERE sector_x=? AND sector_y=? AND sector_z=? UNION SELECT active_probe_id FROM probe_movements WHERE active_probe_id IS NOT NULL AND target_x=? AND target_y=? AND target_z=?) x ON x.id=p.id ORDER BY p.id ASC";
        out("SELECT @@log_output AS logs,@@long_query_time AS threshold");
        $pdo->exec('\''SET SESSION max_statement_time=1'\'');
        $s=$pdo->prepare($fast);
        for($i=0;$i<3;$i++) { $start=hrtime(true);$s->execute([...$xyz,...$xyz]);$rows=$s->fetchAll(PDO::FETCH_ASSOC);echo '\''candidates='\'',count($rows),'\'' time_ms='\'',round((hrtime(true)-$start)/1000000,2),PHP_EOL;usleep(250000);}
        out("SELECT count(*) AS active FROM probe_movements WHERE active_probe_id IS NOT NULL");
        VNGPHP'
    {"NOW()":"2026-12-31 14:02:03","VERSION()":"10.11.19-MariaDB-0+deb12u1-log","@@performance_schema":0,"@@slow_query_log":1,"@@innodb_buffer_pool_size":134217728,"@@max_connections":151}
    {"Variable_name":"Innodb_buffer_pool_pages_free","Value":"1362"}
    {"Variable_name":"Innodb_buffer_pool_read_requests","Value":"227668586921"}
    {"Variable_name":"Innodb_buffer_pool_reads","Value":"570793771"}
    {"Variable_name":"Innodb_data_pending_reads","Value":"4"}
    {"Variable_name":"Innodb_data_reads","Value":"571687608"}
    {"Variable_name":"Innodb_row_lock_current_waits","Value":"0"}
    {"Variable_name":"Threads_connected","Value":"13"}
    {"Variable_name":"Threads_running","Value":"10"}
    {"Variable_name":"Uptime","Value":"270451"}
    {"n":1,"seconds":0,"STATE":"Filling schema table","req":"other"}
    {"n":2,"seconds":2,"STATE":"Sending data","req":"other"}
    {"n":7,"seconds":5,"STATE":"Sending data","req":"presence"}
    {"logs":"FILE","threshold":1}
    candidates=1 time_ms=23.16
    candidates=1 time_ms=0.52
    candidates=1 time_ms=0.68
    {"active":595}
    ✓ • 1.09s

## Activity

    $ ssh -i /home/gnieark/id_tempkeylnmp -o BatchMode=yes -o ConnectTimeout=6 root@192.168.100.20 'date -Is; tail -c 52000000 /var/log/php8.4-fpm.log | awk '\''/^\[31-Dec-2026/ && /pool neumann-probe/ {b=substr($2,1,2); if(/max_children/)m[b]++;if(/executing too slow/){n[b]++};if(/execution timed out/)t[b]++} END{for(i in n)print i,n[i],m[i]+0,t[i]+0}'\'' | sort; tail -c 26000000 /var/log/nginx/neumann-probe.access.log | awk '\''$4~/31\/Dec\/2026:(13:[345]|14:0)/ && $7=="/api/probe/700/sector" {n[$9]++; if($9!=200)print $4,$9;} END {for(i in n)print i,n[i]}'\''; tail -c 14000000 /var/log/php8.4-fpm.log | grep '\''pool neumann-probe.*executing too slow'\'' | tail -2 | sed -E '\''s#\?[^"]+#?[redacted]#g'\''; tail -c 7000000 /var/log/php8.4-neumann-probe-fpm.slow.log | awk '\''/^\[31-Dec-2026 14:0/ {getline;getline;print $3}'\'' | sort | uniq -c | sort -rn | head -8; stat -c '\''%y'\'' /var/www/neumann-probe.tinad.fr/src/Repository/NeumannProbeRepository.php'
    2026-12-31T14:02:15+01:00
    00 2504 45 1
    01 2355 51 1
    02 2017 36 1
    03 2814 63 2
    04 1762 26 0
    05 2923 67 0
    06 2331 48 2
    07 2932 67 0
    08 2665 53 0
    09 2342 54 2
    10 2337 47 0
    11 2206 48 0
    12 2447 48 2
    13 2506 48 0
    14 145 4 0
    [31/Dec/2026:13:57:34 499
    [31/Dec/2026:13:57:43 499
    [31/Dec/2026:13:57:50 499
    [31/Dec/2026:13:57:52 499
    200 93
    499 4
    [31-Dec-2026 14:02:14] WARNING: [pool neumann-probe] child 71123, script '/var/www/neumann-probe.tinad.fr/public/index.php' (request: "GET /index.php") executing too slow (3.958468 sec), logging
    [31-Dec-2026 14:02:15] WARNING: [pool neumann-probe] child 71152, script '/var/www/neumann-probe.tinad.fr/public/index.php' (request: "GET /index.php") executing too slow (3.461378 sec), logging
        135 /var/www/neumann-probe.tinad.fr/src/Repository/NeumannProbeRepository.php:173
          6 /var/www/neumann-probe.tinad.fr/src/Repository/VisitedSectorRepository.php:98
          2 /var/www/neumann-probe.tinad.fr/src/Repository/DetachedStorageContainerRepository.php:619
          1 /var/www/neumann-probe.tinad.fr/src/Repository/VisitedSectorRepository.php:120
          1 /var/www/neumann-probe.tinad.fr/src/Repository/Storage/SectorEffectRepository.php:55
          1 /var/www/neumann-probe.tinad.fr/src/Repository/MannyRepository.php:214
    2026-12-29 10:27:26.108000000 +0100
    ✓ • 751ms

## Activity

    $ ssh -i /home/gnieark/id_tempkeylnmp -o BatchMode=yes -o ConnectTimeout=6 root@192.168.100.20 'tail -c 10000000 /var/log/php8.4-neumann-probe-fpm.slow.log | awk '\''/^\[31-Dec-2026 (13:5[4-9]|14:0)/ {b=substr($2,1,5);n[b]++;next} /findObservableCandidatesBySector\(\)/ && b {a[b]++} END {for(i in n) print i,n[i],a[i]}'\'' | sort; tail -c 9000000 /var/log/nginx/neumann-probe.access.log | awk '\''$4~/31\/Dec\/2026:(13:5[4-9]|14:0)/ && $7=="/api/probe/700/sector" {print $4,$9}'\'' | head -32'
    13:54 51 46
    13:55 57 51
    13:56 46 42
    13:57 50 46
    13:58 59 49
    13:59 64 62
    14:00 73 68
    14:01 55 53
    14:02 38 30
    [31/Dec/2026:13:54:08 200
    [31/Dec/2026:13:54:20 200
    [31/Dec/2026:13:54:44 200
    [31/Dec/2026:13:55:03 200
    [31/Dec/2026:13:55:16 200
    [31/Dec/2026:13:55:32 200
    [31/Dec/2026:13:55:47 200
    [31/Dec/2026:13:56:18 200
    [31/Dec/2026:13:56:24 200
    [31/Dec/2026:13:56:39 200
    [31/Dec/2026:13:56:55 200
    [31/Dec/2026:13:56:55 200
    [31/Dec/2026:13:57:02 200
    [31/Dec/2026:13:57:10 200
    [31/Dec/2026:13:57:22 200
    [31/Dec/2026:13:57:34 200
    [31/Dec/2026:13:57:34 499
    [31/Dec/2026:13:57:43 499
    [31/Dec/2026:13:57:50 499
    [31/Dec/2026:13:57:52 499
    [31/Dec/2026:13:58:23 200
    [31/Dec/2026:13:58:23 200
    [31/Dec/2026:13:58:23 200
    [31/Dec/2026:13:58:23 200
    [31/Dec/2026:13:58:23 200
    [31/Dec/2026:13:58:24 200
    [31/Dec/2026:13:58:27 200
    [31/Dec/2026:13:58:27 200
    [31/Dec/2026:13:58:33 200
    [31/Dec/2026:13:58:33 200
    [31/Dec/2026:13:58:33 200
    [31/Dec/2026:13:58:34 200
    ✓ • 105ms

## Activity

    $ ssh -i /home/gnieark/id_tempkeylnmp -o BatchMode=yes -o ConnectTimeout=6 root@192.168.100.20 'cd /var/www/neumann-probe.tinad.fr && runuser -u www-data -- php <<'\''VNGPHP'\''
        <?php
        require '\''vendor/autoload.php'\'';$pdo=(new VonNeumannGame\AppFactory(getcwd()))->pdo();function out($sql){global $pdo;foreach($pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $r)echo json_encode($r),PHP_EOL;}
        $xyz=$pdo->query('\''SELECT sector_x,sector_y,sector_z FROM neumann_probes WHERE id=700'\'')->fetch(PDO::FETCH_NUM);
        $max=$all=0;$seen=0;
        for($i=0;$i<18;$i++){
          $rows=$pdo->query("SELECT TIME_MS,INFO FROM information_schema.processlist WHERE DB=DATABASE() AND INFO LIKE '\''SELECT DISTINCT p.%'\'' AND INFO LIKE '\''%LEFT JOIN probe_movements%'\''")->fetchAll(PDO::FETCH_ASSOC);
          $specific=0;
          foreach($rows as $r){
            $all=max($all,$r['\''TIME_MS'\'']);
            if(preg_match("/p\.sector_x\s*=\s*'\''?(-?\d+)'\''?\s+AND p\.sector_y\s*=\s*'\''?(-?\d+)'\''?\s+AND p\.sector_z\s*=\s*'\''?(-?\d+)/i",$r['\''INFO'\''],$m)){
              $seen++;
              if(array_map('\''intval'\'',array_slice($m,1))===array_map('\''intval'\'',$xyz)) $specific=max($specific,$r['\''TIME_MS'\'']);
            }
          }
          $max=max($max,$specific);
          echo date('\''H:i:s'\''),'\'' presence='\'',count($rows),'\'' sector_ms='\'',$specific,'\'' peak_ms='\'',$all,PHP_EOL;
          if($i<17)usleep(1000000);
        }
        echo '\''parsed='\'',$seen,'\'' sector_max_ms='\'',$max,PHP_EOL;
        VNGPHP'
    13:02:27 presence=12 sector_ms=6023.036 peak_ms=12645.228
    13:02:28 presence=13 sector_ms=7024.622 peak_ms=13646.814
    13:02:29 presence=13 sector_ms=8025.822 peak_ms=14648.014
    13:02:30 presence=13 sector_ms=9027.343 peak_ms=15649.535
    13:02:31 presence=3 sector_ms=0 peak_ms=15649.535
    13:02:32 presence=4 sector_ms=0 peak_ms=15649.535
    13:02:33 presence=5 sector_ms=0 peak_ms=15649.535
    13:02:34 presence=5 sector_ms=0 peak_ms=15649.535
    13:02:35 presence=6 sector_ms=104.542 peak_ms=15649.535
    13:02:36 presence=7 sector_ms=1107.207 peak_ms=15649.535
    13:02:37 presence=8 sector_ms=2108.351 peak_ms=15649.535
    13:02:38 presence=8 sector_ms=3109.795 peak_ms=15649.535
    13:02:39 presence=10 sector_ms=4111.029 peak_ms=15649.535
    13:02:40 presence=10 sector_ms=5112.102 peak_ms=15649.535
    13:02:41 presence=11 sector_ms=6113.519 peak_ms=15649.535
    13:02:42 presence=11 sector_ms=7114.631 peak_ms=15649.535
    13:02:43 presence=7 sector_ms=8115.745 peak_ms=15649.535
    13:02:44 presence=3 sector_ms=0 peak_ms=15649.535
    parsed=149 sector_max_ms=9027.343
    ✓ • 17.34s

## Assistant

Oui, **il y a un problème de performances important et récurrent en production**. J’ai identifié la requête SQL responsable.

### Diagnostic

| Indicateur | Constat |
|---|---|
| CPU de la VM web | 93 % disponible |
| RAM disponible | 6,9 Go |
| PHP-FPM | Saturations régulières des 16 processus |
| Requêtes SQL simultanées identiques | Jusqu’à 13 |
| Durée SQL observée | Jusqu’à 15,6 secondes |
| Cache InnoDB | Seulement 128 Mo |

### Le coupable

Dans [NeumannProbeRepository.php:163](src/Repository/NeumannProbeRepository.php#L163), la méthode `findObservableCandidatesBySector()` recherche les sondes visibles dans un secteur.

Son `LEFT JOIN` associé à un `OR` oblige MariaDB à parcourir les quelque 2 300 sondes et à consulter leur historique parmi 274 000 déplacements.

**89 % des traces PHP lentes** entre 13 h 50 et 14 h proviennent de cette méthode.

### Correction possible

J’ai testé en lecture seule une réécriture utilisant `UNION` et l’index existant `active_probe_id`.

| Requête | Durée observée |
|---|---:|
| Actuelle, secteur de la sonde 700 | Plus de 9 secondes |
| Optimisée, premier essai | 23 ms |
| Optimisée, essais suivants | 0,5 à 0,7 ms |

Le problème existait déjà avant le placement du Reliquaire. Mon opération a toutefois pu accentuer temporairement la charge SQL.

**Je recommande de corriger cette méthode en priorité.** L'optimisation est réalisable sans migration de base de données ni modification du contrat API.

Je n’ai encore modifié ni le code ni la configuration de production pour ce diagnostic.

## User

Donc tu as la solution pour optimiser la requete coupable?

## Assistant

Oui, et je l’ai déjà chronométrée sur la base de production.

La solution consiste à remplacer le `LEFT JOIN` avec son `OR` par un `UNION` de deux recherches indexées :

- Les sondes présentes dans le secteur.
- Les sondes dont le déplacement actif cible ce secteur.

On exploite ainsi les index existants et on évite de parcourir tout l’historique des déplacements.

**Gain observé sur la requête SQL : de 9 secondes à moins de 1 ms à chaud.**

Aucune migration SQL nécessaire, aucun changement du contrat API. Il faudra simplement adapter la requête pour SQLite et vérifier les cas fonctionnels avec les tests existants avant déploiement.

## User

Modifie le code. je déploierai

## Assistant

Je vais modifier la requête dans le dépôt, ajouter des tests pour les déplacements actifs et terminés, puis vérifier le résultat sur MariaDB et SQLite. Je vous laisse le déploiement.

## Activity

    $ git status --short --branch; head -110 src/Repository/NeumannProbeRepository.php; rg -n 'findObservableCandidatesBySector|observable sector|observable.*[Pp]robe|observedProbes|observed.*[Pp]robe|[Pp]robePresence|active_probe_id' tests src/Repository src/Database/SchemaInitializer.php | head -105; head -45 CHANGELOG.md; head -125 tests/ApiTests.php; head -88 tests/SectorTests.php; find src tests -name AGENTS.md; php -v; php -m | grep -Ei 'sqlite|mysql'
    ## main...origin/main
     M .gitignore
    <?php
    
    declare(strict_types=1);
    
    namespace VonNeumannGame\Repository;
    
    use PDO;
    use VonNeumannGame\Config\Config;
    use VonNeumannGame\Domain\NeumannProbe;
    use VonNeumannGame\Domain\ProbeDirection;
    use VonNeumannGame\Domain\ProbeModel;
    use VonNeumannGame\Domain\ProbeStatus;
    use VonNeumannGame\Sector\SectorCoordinates;
    
    final class NeumannProbeRepository
    {
        public function __construct(
            private readonly PDO $pdo,
            private readonly array $config = [],
        ) {}
    
        public function createForPlayer(int $playerId, string $name, ?SectorCoordinates $sector = null, string $model = ProbeModel::GENERIC): NeumannProbe
        {
            return (new \VonNeumannGame\Database\StorageTransaction($this->pdo, maxAttempts: 1))->run(function () use ($playerId, $name, $sector, $model): NeumannProbe {
                if (!ProbeModel::isValid($model)) {
                    throw new \InvalidArgumentException('Unknown probe model.');
                }
                $sector ??= SectorCoordinates::origin();
                $now = gmdate('c');
                $stmt = $this->pdo->prepare(
                    'INSERT INTO neumann_probes
                     (player_id, name, model, sector_x, sector_y, sector_z, velocity_c, acceleration_c_per_day, direction_x, direction_y, direction_z, status, integrity_percent, energy_stored, deuterium_stock, internal_clock_rate, current_task, entered_current_sector_at, created_at, updated_at)
                     VALUES (:player_id, :name, :model, :x, :y, :z, 0, 0, 0, 0, 0, :status, :integrity_percent, 0, :deuterium_stock, 1, NULL, :entered_current_sector_at, :created_at, :updated_at)'
                );
                $stmt->execute([
                    'player_id' => $playerId,
                    'name' => $name,
                    'model' => $model,
                    'x' => $sector->getX(),
                    'y' => $sector->getY(),
                    'z' => $sector->getZ(),
                    'status' => ProbeStatus::Idle->value,
                    'integrity_percent' => $this->initialIntegrityPercent(),
                    'deuterium_stock' => $this->initialDeuteriumPercent(),
                    'entered_current_sector_at' => $now,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
    
                $probe = $this->findById((int) $this->pdo->lastInsertId()) ?? throw new \RuntimeException('Probe creation failed.');
                (new ProbeOperationRepository($this->pdo))->create($probe->id);
                $this->assignDefaultProbeIfMissing($playerId, $probe->id);
    
                return $probe;
            });
        }
    
        public function findByPlayerId(int $playerId): ?NeumannProbe
        {
            $stmt = $this->pdo->prepare(
                'SELECT neumann_probes.*
                 FROM neumann_probes
                 LEFT JOIN players ON players.id = neumann_probes.player_id
                 WHERE neumann_probes.player_id = :player_id
                 ORDER BY CASE WHEN neumann_probes.id = players.default_probe_id THEN 0 ELSE 1 END, neumann_probes.id ASC
                 LIMIT 1'
            );
            $stmt->execute(['player_id' => $playerId]);
            $row = $stmt->fetch();
    
            return $row ? $this->hydrate($row) : null;
        }
    
        /**
         * @return array<NeumannProbe>
         */
        public function findAllByPlayerId(int $playerId): array
        {
            $stmt = $this->pdo->prepare('SELECT * FROM neumann_probes WHERE player_id = :player_id ORDER BY id ASC');
            $stmt->execute(['player_id' => $playerId]);
    
            return array_map(fn(array $row): NeumannProbe => $this->hydrate($row), $stmt->fetchAll());
        }
    
        public function findById(int $id): ?NeumannProbe
        {
            $stmt = $this->pdo->prepare('SELECT * FROM neumann_probes WHERE id = :id');
            $stmt->execute(['id' => $id]);
            $row = $stmt->fetch();
    
            return $row ? $this->hydrate($row) : null;
        }
    
        /**
         * @template T
         * @param callable(): T $callback
         * @return T
         */
        public function withProbeGuards(array $probeIds, callable $operation): mixed
        {
            return (new \VonNeumannGame\Database\StorageTransaction($this->pdo, maxAttempts: 1))->run(function () use ($probeIds, $operation): mixed {
                (new ProbeOperationRepository($this->pdo))->protect($probeIds);
                return $operation();
            });
        }
    
        public function withAdmittedOperation(array $probeIds, callable $operation): mixed
        {
            return (new ProbeOperationRepository($this->pdo))->run($probeIds, $operation);
        }
    src/Repository/NeumannProbeRepository.php:157:     * still resolve the live phase and final observable sector.
    src/Repository/NeumannProbeRepository.php:161:    public function findObservableCandidatesBySector(SectorCoordinates $sector): array
    src/Database/SchemaInitializer.php:158:                active_probe_id INTEGER GENERATED ALWAYS AS (CASE WHEN status IN ('preparing','accelerating','cruising','decelerating') THEN probe_id ELSE NULL END) STORED"
    src/Database/SchemaInitializer.php:445:                : "CREATE UNIQUE INDEX IF NOT EXISTS idx_probe_movements_one_active_per_probe ON probe_movements(active_probe_id)",
    tests/ApiTests.php:1628:$test->assert(is_string($schemaInitializer) && str_contains($schemaInitializer, 'active_probe_id INTEGER GENERATED ALWAYS'), 'MySQL active movement uniqueness uses a generated indexed column');
    tests/ApiTests.php:1629:$test->assert(is_string($schemaInitializer) && str_contains($schemaInitializer, 'CREATE UNIQUE INDEX IF NOT EXISTS idx_probe_movements_one_active_per_probe ON probe_movements(active_probe_id)'), 'MySQL active movement uniqueness is part of the canonical schema');
    tests/ApiTests.php:3424:foreach (($localOthersSectorScan->body['sector']['probes'] ?? []) as $observedProbe) {
    tests/ApiTests.php:3425:    $localObservedProbesById[$observedProbe['id'] ?? 0] = $observedProbe;
    tests/ApiTests.php:9689:    $sectorWithProbePresence = $kernel->handle('GET', '/api/probe/sector', $headers);
    tests/ApiTests.php:9691:    foreach ($sectorWithProbePresence->body['sector']['probes'] ?? [] as $detectedProbe) {
    tests/ApiTests.php:10499:    $observedForeignProbe = null;
    tests/ApiTests.php:10500:    foreach ($sectorWithForeignProbe->body['sector']['probes'] ?? [] as $observedProbe) {
    tests/ApiTests.php:10501:        if (($observedProbe['id'] ?? null) === $foreignTransferProbe->id) {
    tests/ApiTests.php:10502:            $observedForeignProbe = $observedProbe;
    tests/ApiTests.php:10506:    $test->assert($observedForeignProbe !== null, 'current sector exposes foreign probes as public probe presence');
    tests/ApiTests.php:10507:    $test->assert(!array_key_exists('fuel', $observedForeignProbe ?? []), 'public foreign probe presence does not expose target fuel');
    # Changelog
    
    Toutes les modifications notables de Von Neumann Game seront documentées ici, avec une attention particulière aux changements qui peuvent impacter les frontends et les intégrations API.
    
    ## 2026-12-30
    
    ### Changed
    
    - `scripts/purge-scheduled-events.php` conserve les événements terminés ou annulés pendant 5 jours (`--retention-days`), les échecs pendant 30 jours (`--failed-retention-days`) et les effets de secteur appliqués pendant 30 jours à compter de leur application (`--sector-effects-retention-days`). Les tâches encore référencées par un Manny et les publications en attente restent protégées.
    - Après ce délai, la purge supprime les effets de secteur expirés par lots. Elle vide uniquement le JSON des créations de secteurs pour conserver la preuve de publication, et garde les descriptions de création des objets miniers nécessaires en cas de rejeu. Les instantanés ainsi purgés ne sont plus disponibles pour une restauration. Utilisez `--dry-run` pour prévisualiser séparément les suppressions et les compactages.
    
    ## 2026-12-29
    
    ### Added
    
    - API **v161** — Lorsqu’un relais fusionne plusieurs réseaux SCUT, chaque sonde par défaut déjà couverte reçoit une alerte persistante `scut_network_merged` (phase `scut_merge`). Elle indique les réseaux absorbés et le réseau conservé. La liste des nouveaux contacts se limite aux noms publics des joueurs qui ne partageaient encore aucun réseau SCUT avec vous. L’alerte ne révèle ni la position, ni l’identifiant de sonde, ni l’activité de ces contacts. Aucune migration nécessaire.
    
    ### Fixed
    
    - Les captures d’astéroïdes dans les systèmes très peuplés pouvaient échouer dès que la description du système avant et après capture dépassait 65 535 octets. Sur MySQL et MariaDB, `sector_effects.payload_json` passe en `LONGTEXT`. Pour les bases existantes, exécuter `php scripts/one-shot-scripts/migrate-sector-effect-payload.php --apply`. L’option `--requeue-events=ID,ID,...` permet de reprendre les traversées bloquées par cette erreur en conservant leurs échéances. Sans `--apply`, le script simule les opérations.
    
    ## 2026-12-28
    
    ### Added
    
    - API **v160** et Others Control **0.6.0** — [Transport du Reliquaire ancestral](docs/reliquary-transport.md). Les arrêts en soute peuvent attirer les Others aux paliers de 6, 12 et 18 heures. Le danger et la génération aléatoire du scénario restent désactivés par défaut.
    - Le jeu équipe une flotte temporaire du compte système et confie la stratégie `attaque_brutale_avec_desengagement` au gestionnaire. `GET /v1/fleets/{fleetId}/directive` confirme la prise en charge, file comprise. `GET /health/ready` indique aussi `apiVersion`.
    - `DELETE /api/others/fleets/{fleetId}` engage le retrait définitif des flottes temporaires. La lecture de flotte expose `temporary`, le statut `withdrawing` et le code `404 others_fleet_gone` pour une disparition confirmée au propriétaire. Les erreurs de transport conservent la directive.
    - Appliquer `scripts/one-shot-scripts/migrate-reliquary-transport.php` avec `--apply --init-owner` avant mise à jour des processus PHP. Configurer le worker `scripts/others-intervention-worker.php` séparément du scheduler. La reprise des Reliquaires déjà embarqués se fait explicitement avec `--apply --activate`.
    
    ## 2026-12-17
    
    ### Added
    
    - API **v159** — Premier lot de la livraison du Reliquaire ancestral. Le premier volontaire et les porteurs successifs partagent une livraison. Chaque joueur voit la destination dans son référentiel et peut abandonner individuellement. Une manny récupère l’objet unique en un trajet. Don, pillage et destruction de la sonde préservent son identité. Un trou noir engloutit l’objet et fait échouer la livraison. Le largage atmosphérique reste possible et ne résout pas encore la mission.
    - Dans la messagerie, chaque livraison active indique le secteur de destination et propose un abandon individuel. Si une manny est détruite en cours de transfert entre deux stockages, le Reliquaire reste à la source.
    - Le poids de création reste à zéro. Appliquer la migration explicite `scripts/one-shot-scripts/migrate-reliquary-missions.php` avant la mise à jour des serveurs et des workers. Le placement manuel est indépendant via `scripts/one-shot-scripts/create-reliquary-mission.php`. Les deux scripts proposent une simulation par défaut et une aide avec `--help`.
    
    ## 2026-12-15
    
    ### Added
    
    - API **v158** : directive `attaque_brutale` dans le gestionnaire Others. `GET /api/others/fleets/{fleetId}` expose `missileEngagements` (`actionId`, `shipId`, `targetId`) pour retrouver les missiles de la flotte en attente de lancement ou en vol, y compris après destruction de leur tireur. Les trois contrats OpenAPI, la version publique et les tests associés sont synchronisés ; aucun changement de structure SQL.
    - Others control **0.5.0** : attaque d'un secteur unique par les escorteurs, sondes avant Mannies, quota partagé de trois missiles acceptés par cible et suivi jusqu'à résolution confirmée. Le porteur intercepte les menaces visant d'abord lui-même puis les escorteurs (un missile par missile hostile, trois par astéroïde), ravitaille les escorteurs à trois missiles et réserve trois missiles défensifs. Pas de production, de moisson, de poursuite ni de délai d'expiration pendant l'assaut. Livraisons échouées réaffectables à un autre auxiliaire.
    - Retraite définitive de l'assaut à 15 % d'intégrité du porteur, perte de tous les escorteurs ou pénurie offensive : destination aléatoire persistée à quinze secteurs, porteur prioritaire sans attente des escorteurs immobilisés, saut voisin en cas de trou noir. À l'arrivée, défense étoile et régénération sans nouvel assaut automatique ; destruction du porteur terminale. Une nouvelle attaque exige l'arrêt de la directive puis une nouvelle soumission.
    <?php
    
    declare(strict_types=1);
    
    use League\OAuth2\Client\Token\AccessToken;
    use VonNeumannGame\Auth\AccountDeletionService;
    use VonNeumannGame\Auth\AuthService;
    use VonNeumannGame\Auth\OAuthConfig;
    use VonNeumannGame\Auth\OAuthService;
    use VonNeumannGame\Config\JsonConfigLoader;
    use VonNeumannGame\Database\DatabaseConfig;
    use VonNeumannGame\Database\DatabaseConnectionFactory;
    use VonNeumannGame\Domain\CraftingRecipeCatalog;
    use VonNeumannGame\Domain\AsteroidTrajectory;
    use VonNeumannGame\Domain\Manny;
    use VonNeumannGame\Domain\Mission;
    use VonNeumannGame\Domain\NeumannProbe;
    use VonNeumannGame\Domain\Player;
    use VonNeumannGame\Domain\ProbeDirection;
    use VonNeumannGame\Domain\ProbeDamageWarning;
    use VonNeumannGame\Domain\ProbeImprovementCatalog;
    use VonNeumannGame\Domain\ProbeInventory;
    use VonNeumannGame\Domain\ProbeItem;
    use VonNeumannGame\Domain\ProbeMessage;
    use VonNeumannGame\Domain\ProbeModel;
    use VonNeumannGame\Domain\ProbeMovement;
    use VonNeumannGame\Domain\ProbeStatus;
    use VonNeumannGame\Domain\ResourceComposition;
    use VonNeumannGame\Domain\ScutRelay;
    use VonNeumannGame\Domain\StorageContainer;
    use VonNeumannGame\Forum\ForumRepository;
    use VonNeumannGame\FrontRoute\FrontRoute;
    use VonNeumannGame\FrontRoute\FrontRouteAlerts;
    use VonNeumannGame\FrontRoute\FrontRouteApiDocs;
    use VonNeumannGame\FrontRoute\FrontRouteAuthByPwd;
    use VonNeumannGame\FrontRoute\FrontRouteFactory;
    use VonNeumannGame\FrontRoute\FrontRouteHome;
    use VonNeumannGame\FrontRoute\FrontRouteInventories;
    use VonNeumannGame\FrontRoute\FrontRouteMovement;
    use VonNeumannGame\FrontRoute\FrontRouteSectorStorage;
    use VonNeumannGame\FrontRoute\MenuLinkItem;
    use VonNeumannGame\Http\ApiKernel;
    use VonNeumannGame\Http\ApiResponse;
    use VonNeumannGame\Http\ApiRoute;
    use VonNeumannGame\Http\ApiRouteContext;
    use VonNeumannGame\Http\ApiRouter;
    use VonNeumannGame\RateLimit\RateLimitDecision;
    use VonNeumannGame\RateLimit\RedisScriptExecutor;
    use VonNeumannGame\RateLimit\RedisTokenRateLimiter;
    use VonNeumannGame\RateLimit\TokenRateLimiter;
    use VonNeumannGame\Repository\MannyRepository;
    use VonNeumannGame\Repository\AsteroidTrajectoryRepository;
    use VonNeumannGame\Repository\MissionRepository;
    use VonNeumannGame\Repository\NeumannProbeRepository;
    use VonNeumannGame\Repository\OthersRepository;
    use VonNeumannGame\Repository\ApiKeyRepository;
    use VonNeumannGame\Repository\DetachedStorageContainerRepository;
    use VonNeumannGame\Repository\PlayerAuthRepository;
    use VonNeumannGame\Repository\PlayerRepository;
    use VonNeumannGame\Repository\ProbeDamageWarningRepository;
    use VonNeumannGame\Repository\ProbeImprovementRepository;
    use VonNeumannGame\Repository\ProbeItemRepository;
    use VonNeumannGame\Repository\ProbeLogbookRepository;
    use VonNeumannGame\Repository\ProbeMessageRepository;
    use VonNeumannGame\Repository\ProbeMovementRepository;
    use VonNeumannGame\Repository\ScutNetworkRepository;
    use VonNeumannGame\Repository\ScutRelayRepository;
    use VonNeumannGame\Repository\ScheduledEventRepository;
    use VonNeumannGame\Repository\SessionRepository;
    use VonNeumannGame\Repository\StorageContainerRepository;
    use VonNeumannGame\Repository\VisitedSectorRepository;
    use VonNeumannGame\Service\MovementDurationCalculator;
    use VonNeumannGame\Service\OthersService;
    use VonNeumannGame\Service\DetachedContainerJsonMigrationService;
    use VonNeumannGame\Service\MannyService;
    use VonNeumannGame\Service\MissionService;
    use VonNeumannGame\Service\ProbeMovementService;
    use VonNeumannGame\Service\ProbeReinstantiationService;
    use VonNeumannGame\Service\ProbeStorageService;
    use VonNeumannGame\Service\SchedulerService;
    use VonNeumannGame\Service\ScutNetworkService;
    use VonNeumannGame\Service\SectorObservationService;
    use VonNeumannGame\Service\UniverseStatsService;
    use VonNeumannGame\Service\WaypointBookmarkService;
    use VonNeumannGame\Service\AsteroidTrajectory\AsteroidTrajectoryService;
    use VonNeumannGame\Service\AsteroidTrajectory\AccelerationPhaseHandler;
    use VonNeumannGame\Service\AsteroidTrajectory\AsteroidTrajectoryPhaseProcessor;
    use VonNeumannGame\Service\AsteroidTrajectory\BlackHoleOrbitPhaseHandler;
    use VonNeumannGame\Service\AsteroidTrajectory\CaptureCalculator;
    use VonNeumannGame\Service\AsteroidTrajectory\ImpactDamageResolver;
    use VonNeumannGame\Service\AsteroidTrajectory\PhaseHandlerRegistry;
    use VonNeumannGame\Service\AsteroidTrajectory\SectorTransferPhaseHandler;
    use VonNeumannGame\Service\AsteroidTrajectory\SystemImpactPhaseHandler;
    use VonNeumannGame\Sector\Asteroid;
    use VonNeumannGame\Sector\BlackHole;
    use VonNeumannGame\Sector\DeuteriumRefuelStation;
    use VonNeumannGame\Sector\DormantConstruct;
    use VonNeumannGame\Sector\OrbitDescriptor;
    use VonNeumannGame\Sector\OrbitingBody;
    use VonNeumannGame\Sector\Planet;
    use VonNeumannGame\Sector\PlayerReferenceFrame;
    use VonNeumannGame\Sector\SectorContent;
    use VonNeumannGame\Sector\SectorCoordinates;
    use VonNeumannGame\Sector\SectorContentGenerator;
    use VonNeumannGame\Sector\SectorDetachedContainer;
    use VonNeumannGame\Sector\SectorDriftingItem;
    use VonNeumannGame\Sector\SectorFileRepository;
    use VonNeumannGame\Sector\SectorGrid;
    use VonNeumannGame\Sector\SectorManny;
    use VonNeumannGame\Sector\SectorService;
    use VonNeumannGame\Sector\SolarSystem;
    use VonNeumannGame\Sector\Star;
    
    require_once __DIR__ . '/../vendor/autoload.php';
    
    final class TestRunner
    {
        private int $passed = 0;
        private int $failed = 0;
        private array $failures = [];
    
        public function assert(bool $condition, string $message): void
        {
            if ($condition) {
                $this->passed++;
    <?php
    
    declare(strict_types=1);
    
    namespace VonNeumannGame\Sector\Tests;
    
    require_once __DIR__ . '/../vendor/autoload.php';
    require_once __DIR__ . '/../scripts/one-shot-scripts/cleanup-legacy-detached-container-json.php';
    
    use VonNeumannGame\Sector\SectorCoordinates;
    use VonNeumannGame\Sector\InvalidSectorCoordinatesException;
    use VonNeumannGame\Sector\SectorGrid;
    use VonNeumannGame\Sector\PlayerReferenceFrame;
    use VonNeumannGame\Sector\SectorSeedGenerator;
    use VonNeumannGame\Sector\SectorContent;
    use VonNeumannGame\Sector\SectorContentGenerator;
    use VonNeumannGame\Sector\SectorDetachedContainer;
    use VonNeumannGame\Sector\SectorDriftingItem;
    use VonNeumannGame\Sector\SectorFileRepository;
    use VonNeumannGame\Sector\SectorService;
    use VonNeumannGame\Sector\SectorManny;
    use VonNeumannGame\Sector\SectorStorageException;
    use VonNeumannGame\Sector\SolarSystem;
    use VonNeumannGame\Sector\Star;
    use VonNeumannGame\Sector\Planet;
    use VonNeumannGame\Sector\Asteroid;
    use VonNeumannGame\Sector\DormantConstruct;
    use VonNeumannGame\Service\DetachedContainerJsonAuditService;
    use VonNeumannGame\Service\DeuteriumEngineContainerSpaceMigration;
    use VonNeumannGame\Sector\DeterministicRandom;
    use VonNeumannGame\Service\AsteroidTrajectory\CaptureCalculator;
    use VonNeumannGame\Service\AsteroidTrajectory\ImpactDamageResolver;
    use VonNeumannGame\Service\AsteroidTrajectory\MaterialDistributionCalculator;
    use VonNeumannGame\Service\AsteroidTrajectory\RelativisticEnergyCalculator;
    use VonNeumannGame\Service\AsteroidTrajectory\RevolutionCalculator;
    use VonNeumannGame\Service\AsteroidTrajectory\SectorAsteroidFormatMigration;
    use VonNeumannGame\Service\AsteroidTrajectory\TrajectoryKinematicsCalculator;
    use VonNeumannGame\Domain\PlanetResourceStockCalculator;
    
    /**
     * Simple test runner with assertions.
     */
    class TestRunner
    {
        private int $passed = 0;
        private int $failed = 0;
        private array $failureMessages = [];
    
        public function assert(bool $condition, string $message): void
        {
            if ($condition) {
                $this->passed++;
                echo "✓ $message\n";
            } else {
                $this->failed++;
                $this->failureMessages[] = $message;
                echo "✗ $message\n";
            }
        }
    
        public function assertEquals($expected, $actual, string $message): void
        {
            $this->assert($expected === $actual, "$message (expected: " . var_export($expected, true) . ", got: " . var_export($actual, true) . ')');
        }
    
        public function assertCount(int $expected, array $array, string $message): void
        {
            $this->assertEquals($expected, count($array), "$message (array count)");
        }
    
        public function assertThrows(callable $fn, string $exceptionClass, string $message): void
        {
            try {
                $fn();
                $this->assert(false, "$message (expected $exceptionClass but nothing was thrown)");
            } catch (\Throwable $e) {
                $this->assert($e instanceof $exceptionClass, "$message (expected " . get_class($e) . " to be instanceof $exceptionClass)");
            }
        }
    
        public function printSummary(): void
        {
            echo "\n" . str_repeat('=', 60) . "\n";
            echo "Tests passed: {$this->passed}\n";
            echo "Tests failed: {$this->failed}\n";
            if ($this->failed > 0) {
                echo "\nFailures:\n";
                foreach ($this->failureMessages as $msg) {
    PHP 8.4.29 (cli) (built: Dec 17 2026 07:02:15) (NTS)
    Copyright (c) The PHP Group
    Built by Debian
    Zend Engine v4.4.29, Copyright (c) Zend Technologies
        with Zend OPcache v8.4.29, Copyright (c), by Zend Technologies
    mysqli
    mysqlnd
    pdo_mysql
    pdo_sqlite
    sqlite3
    ✓ • 14ms

## Activity

    $ sed -n '1580,1665p;9685,9739p' tests/ApiTests.php; rg -n 'sqlite::memory|sqlite|mysql|movement.*[Oo]bserv|[Vv]isible.*(movement|cruis|deceler)|function .*Movement' tests/ApiTests.php | head -76; head -158 src/Repository/ProbeMovementRepository.php; cat src/Database/DatabaseConnectionFactory.php | head -112; ls -l config/database*; command -v mariadbd || true; rg 'PDO::ATTR_DRIVER_NAME' src/Repository/NeumannProbeRepository.php
    $othersShipMovementSchema = is_array($openApiOthersDocument) ? ($openApiOthersDocument['components']['schemas']['OthersShipMovement'] ?? null) : null;
    $test->assert(
        is_array($othersShipMovementSchema)
            && isset($othersShipMovementSchema['properties']['target'], $othersShipMovementSchema['properties']['arrivalAt']),
        'Others OpenAPI documents owned ship movement destination and arrival time',
    );
    $observedOthersMovementSchema = is_array($openApiDocument) ? ($openApiDocument['components']['schemas']['SectorObject']['properties']['movement']['properties'] ?? null) : null;
    $test->assertEquals(
        ['direction'],
        is_array($observedOthersMovementSchema) ? array_keys($observedOthersMovementSchema) : [],
        'probe OpenAPI limits observed Others movement telemetry to direction',
    );
    $test->assert(is_string($databaseMigrationScript) && str_contains($databaseMigrationScript, 'BEGIN IMMEDIATE'), 'SQLite to MySQL migration script locks the source database');
    $test->assert(is_string($databaseMigrationScript) && str_contains($databaseMigrationScript, 'SET FOREIGN_KEY_CHECKS=0'), 'SQLite to MySQL migration script can copy relational data into MySQL');
    $test->assert(is_string($databaseMigrationScript) && str_contains($databaseMigrationScript, 'config/database-futur-local.json'), 'SQLite to MySQL migration script targets the future database config by default');
    $test->assert(is_string($databaseMigrationScript) && str_contains($databaseMigrationScript, 'config/database.json.old'), 'SQLite to MySQL migration script backs up the active database config');
    $schemaInitializer = file_get_contents($root . '/src/Database/SchemaInitializer.php');
    $appFactorySource = file_get_contents($root . '/src/AppFactory.php');
    $runtimeDatabaseSources = [
        $frontIndex,
        $appFactorySource,
        file_get_contents($root . '/src/FrontRoute/FrontRoute.php'),
        file_get_contents($root . '/src/FrontRoute/FrontRouteAuth.php'),
        file_get_contents($root . '/src/FrontRoute/FrontRouteAuthByPwd.php'),
        file_get_contents($root . '/src/FrontRoute/FrontRouteLogout.php'),
    ];
    $test->assert(
        array_reduce(
            $runtimeDatabaseSources,
            static fn(bool $clean, string|false $source): bool => $clean
                && is_string($source)
                && !str_contains($source, 'initializeSchema: true'),
            true,
        ),
        'HTTP routes and runtime service factories do not initialize the database schema',
    );
    $test->assert(is_string($schemaInitializer) && !str_contains($schemaInitializer, 'applyLightweightMigrations'), 'schema initializer no longer runs historical schema migrations');
    $test->assert(is_string($schemaInitializer) && !str_contains($schemaInitializer, 'UPDATE '), 'compiled schema initializer never transforms existing data');
    $test->assert(is_string($schemaInitializer) && str_contains($schemaInitializer, 'recipient_type(32), recipient_id(191), status(32), created_at(32)'), 'MySQL probe message endpoint index stays within utf8mb4 key length limits');
    $test->assert(is_string($schemaInitializer) && str_contains($schemaInitializer, 'username $caseSensitiveText NOT NULL UNIQUE'), 'MySQL usernames are created with case-sensitive uniqueness like SQLite');
    $test->assert(is_string($schemaInitializer) && str_contains($schemaInitializer, "VARCHAR(255) COLLATE utf8mb4_bin"), 'MySQL usernames use the canonical case-sensitive collation');
    $test->assert(is_string($schemaInitializer) && str_contains($schemaInitializer, 'default_probe_id INTEGER NULL'), 'Player table stores a default probe id for future multi-probe ownership');
    $test->assert(is_string($schemaInitializer) && !str_contains($schemaInitializer, 'player_id INTEGER NOT NULL UNIQUE'), 'Probe table allows several probes for the same player');
    $test->assert(is_string($schemaInitializer) && str_contains($schemaInitializer, 'CREATE TABLE IF NOT EXISTS scut_covered_sectors'), 'SCUT coverage sectors are stored in a relational table');
    $test->assert(is_string($schemaInitializer) && !str_contains($schemaInitializer, 'covered_sectors_json'), 'SCUT coverage is no longer stored in JSON columns');
    $test->assert(is_string($schemaInitializer) && !str_contains($schemaInitializer, 'FOREIGN KEY(created_by_probe_id)'), 'SCUT relay creator ids are stored without a probe foreign key');
    $test->assert(is_string($schemaInitializer) && str_contains($schemaInitializer, 'ENGINE=InnoDB'), 'MySQL schema creation declares InnoDB explicitly');
    $test->assert(is_string($schemaInitializer) && str_contains($schemaInitializer, 'idx_probe_movements_one_active_per_probe'), 'schema enforces one active movement per probe');
    $test->assert(is_string($schemaInitializer) && str_contains($schemaInitializer, 'active_probe_id INTEGER GENERATED ALWAYS'), 'MySQL active movement uniqueness uses a generated indexed column');
    $test->assert(is_string($schemaInitializer) && str_contains($schemaInitializer, 'CREATE UNIQUE INDEX IF NOT EXISTS idx_probe_movements_one_active_per_probe ON probe_movements(active_probe_id)'), 'MySQL active movement uniqueness is part of the canonical schema');
    $test->assert(is_string($schemaInitializer) && str_contains($schemaInitializer, 'idx_players_default_probe_id'), 'canonical schema indexes the selected default probe');
    $test->assert(is_string($schemaInitializer) && str_contains($schemaInitializer, 'idx_mannies_task_scheduled_event_id'), 'canonical schema indexes Manny scheduled events');
    $test->assert(is_string($schemaInitializer) && str_contains($schemaInitializer, 'idx_manny_tasks_target_container'), 'canonical schema indexes Manny target-container tasks');
    $test->assert(is_string($schemaInitializer) && str_contains($schemaInitializer, 'idx_probe_items_storage_container_id'), 'canonical schema indexes item storage containers');
    $test->assert(is_string($schemaInitializer) && str_contains($schemaInitializer, 'idx_probe_missions_player_status'), 'schema indexes missions by player and status');
    $test->assert(is_string($schemaInitializer) && str_contains($schemaInitializer, 'CREATE TABLE IF NOT EXISTS probe_improvement_blueprints'), 'schema stores probe improvement blueprints by player');
    $test->assert(is_string($schemaInitializer) && str_contains($schemaInitializer, 'CREATE TABLE IF NOT EXISTS probe_improvement_installations'), 'schema stores completed probe improvements by probe');
    $test->assert(is_string($schemaInitializer) && !str_contains($schemaInitializer, 'CREATE TABLE IF NOT EXISTS probe_improvements ('), 'schema no longer creates the legacy mixed probe_improvements table');
    $test->assert(is_string($mannyServiceSource) && !str_contains($mannyServiceSource, 'flock('), 'Manny mining refresh no longer uses a file lock');
    $test->assert(is_string($mannyTaskRefresherSource) && str_contains($mannyTaskRefresherSource, 'return ($this->withTaskLock)($manny, $probe,'), 'Manny task completions delegate to the task-specific lock');
    $test->assert(is_string($mannyServiceSource) && str_contains($mannyServiceSource, '$this->mannies->withMannyLock($manny->id'), 'craft completion locks only its reservation-owning Manny');
    $test->assert(is_string($probeMovementServiceSource) && str_contains($probeMovementServiceSource, 'return $this->probes->withProbeLock($probe->id, function () use ($probe, $target, $player): ProbeMovement'), 'probe movement start runs under the probe lock');
    $test->assert(is_string($probeStorageServiceSource) && str_contains($probeStorageServiceSource, 'private function moveResourceLocked'), 'resource storage moves run through a locked implementation');
    $test->assert(is_string($othersServiceSource) && !str_contains($othersServiceSource, 'MAX(0,'), 'Others service avoids the SQLite-only scalar MAX form in portable SQL');
    $test->assert(is_string($othersServiceSource) && !str_contains($othersServiceSource, 'CAST(:amount AS REAL)'), 'Others resource mutations avoid the SQLite-only REAL cast');
    $test->assert(is_string($othersServiceSource) && str_contains($othersServiceSource, 'CAST(:amount AS DECIMAL(20,4))'), 'Others resource mutations use a numeric cast shared by SQLite and MariaDB');
    $wrongAudience = fakeIdToken(['sub' => 'google-openid-subject', 'aud' => 'another-client', 'exp' => time() + 3600]);
    $test->assertThrows(
        fn() => $oauthService->subjectFromAccessToken('google', new AccessToken(['access_token' => 'unused', 'id_token' => $wrongAudience])),
        'OAuth service rejects an OpenID token for another client'
    );
    
    $movementConstraintDbPath = $tmp . DIRECTORY_SEPARATOR . 'movement-constraint.sqlite';
    $movementConstraintFactory = new DatabaseConnectionFactory(new DatabaseConfig('sqlite', $movementConstraintDbPath), $root);
    $movementConstraintPdo = $movementConstraintFactory->create();
    $movementConstraintFactory->initializeSchema($movementConstraintPdo);
    $movementConstraintFactory->initializeSchema($movementConstraintPdo);
    $test->assert(true, 'canonical SQLite schema initialization is idempotent');
    $canonicalIndexNames = $movementConstraintPdo
        ->query("SELECT name FROM sqlite_master WHERE type = 'index' AND name NOT LIKE 'sqlite_%'")
        ->fetchAll(PDO::FETCH_COLUMN);
    foreach ([
        'idx_players_default_probe_id',
        'idx_mannies_storage_container_id',
        'idx_mannies_task_scheduled_event_id',
        'idx_manny_tasks_target_container',
            (new MovementDurationCalculator())->timeline(new DateTimeImmutable('-31 minutes', new DateTimeZone('UTC')), 1),
            2.0,
        );
    
        $sectorWithProbePresence = $kernel->handle('GET', '/api/probe/sector', $headers);
        $detectedProbesById = [];
        foreach ($sectorWithProbePresence->body['sector']['probes'] ?? [] as $detectedProbe) {
            $detectedProbesById[(int) ($detectedProbe['id'] ?? 0)] = $detectedProbe;
        }
        $test->assert(!isset($detectedProbesById[$createdProbe->id]), 'current probe is not listed as another sector probe');
        $test->assertEquals('Owned sector drone', $detectedProbesById[$ownedNeighborProbe->id]['name'] ?? null, 'current-sector scan still exposes owned sibling probes for action targets');
        $test->assertEquals(true, $detectedProbesById[$ownedNeighborProbe->id]['owned'] ?? null, 'current-sector scan marks owned sibling probes for WebUI alert filtering');
        $test->assertEquals(false, $detectedProbesById[$stationaryNeighborProbe->id]['owned'] ?? null, 'current-sector scan marks foreign probes as not owned');
        $test->assertEquals('Stationary neighbor probe', $detectedProbesById[$stationaryNeighborProbe->id]['name'] ?? null, 'current-sector scan exposes another probe name');
        $test->assertEquals('idle', $detectedProbesById[$stationaryNeighborProbe->id]['status'] ?? null, 'current-sector scan exposes an idle neighbor probe status');
        $test->assertEquals(false, $detectedProbesById[$stationaryNeighborProbe->id]['moving'] ?? null, 'current-sector scan marks idle neighbor probe as not moving');
        $test->assertEquals('Moving neighbor probe', $detectedProbesById[$movingNeighborProbe->id]['name'] ?? null, 'current-sector scan exposes moving probe name');
        $test->assertEquals('accelerating', $detectedProbesById[$movingNeighborProbe->id]['status'] ?? null, 'current-sector scan computes an accelerating neighbor probe status');
        $test->assertEquals(true, $detectedProbesById[$movingNeighborProbe->id]['moving'] ?? null, 'current-sector scan marks active neighbor probe as moving');
        $test->assertEquals('decelerating', $detectedProbesById[$deceleratingNeighborProbe->id]['status'] ?? null, 'current-sector scan detects a decelerating neighbor probe in its destination sector');
    
        $stationarySession = $auth->createSessionForPlayer($stationaryNeighbor);
        $stationaryHeaders = ['Authorization' => 'Bearer ' . $stationarySession['token']];
        $badMessage = $kernel->handle('POST', '/api/probe/messages', $headers, json_encode(['body' => 'ping'], JSON_THROW_ON_ERROR));
        $test->assertEquals(400, $badMessage->status, 'POST /api/probe/messages requires recipientProbeId');
        $selfMessage = $kernel->handle('POST', '/api/probe/messages', $headers, json_encode([
            'recipientProbeId' => $createdProbe->id,
            'body' => 'self ping',
        ], JSON_THROW_ON_ERROR));
        $test->assertEquals(422, $selfMessage->status, 'POST /api/probe/messages rejects self messages');
        $test->assertEquals('invalid_message_recipient', $selfMessage->body['error']['code'] ?? null, 'self message returns an explicit recipient error');
    
        $distantMessagePlayer = $auth->registerPlayerWithPassword('distant-message', 'secret', 'Distant Message', 'Distant message probe');
        $distantMessageProbe = $probes->findByPlayerId($distantMessagePlayer->id);
        if ($distantMessageProbe !== null) {
            $distantMessageProbe->currentSector = $neighborTarget;
            $probes->save($distantMessageProbe);
            $outOfSectorMessage = $kernel->handle('POST', '/api/probe/messages', $headers, json_encode([
                'recipientProbeId' => $distantMessageProbe->id,
                'body' => 'too far',
            ], JSON_THROW_ON_ERROR));
            $test->assertEquals(422, $outOfSectorMessage->status, 'POST /api/probe/messages requires the recipient probe to share the sector');
            $test->assertEquals('probe_not_in_same_sector', $outOfSectorMessage->body['error']['code'] ?? null, 'out-of-sector message returns an explicit error');
        }
    
        $sentMessage = $kernel->handle('POST', '/api/probe/messages', $headers, json_encode([
            'recipientProbeId' => $stationaryNeighborProbe->id,
            'body' => '  Signal de bienvenue  ',
        ], JSON_THROW_ON_ERROR));
        $test->assertEquals(201, $sentMessage->status, 'POST /api/probe/messages sends a message to a probe in the same sector');
        $test->assertEquals('Signal de bienvenue', $sentMessage->body['message']['body'] ?? null, 'sent probe message body is trimmed');
        $test->assertEquals($createdProbe->id, $sentMessage->body['message']['sender']['probeId'] ?? null, 'sent probe message exposes sender probe id');
        $test->assertEquals('probe', $sentMessage->body['message']['sender']['type'] ?? null, 'sent probe message exposes sender type');
        $test->assertEquals($stationaryNeighborProbe->id, $sentMessage->body['message']['recipient']['probeId'] ?? null, 'sent probe message exposes recipient probe id');
        $test->assertEquals('probe', $sentMessage->body['message']['recipient']['type'] ?? null, 'sent probe message exposes recipient type');
    340:$dbPath = $tmp . DIRECTORY_SEPARATOR . 'database.sqlite';
    529:$databaseMigrationScript = file_get_contents($root . '/scripts/migrate-sqlite-to-mysql.php');
    1641:$test->assert(is_string($probeMovementServiceSource) && str_contains($probeMovementServiceSource, 'return $this->probes->withProbeLock($probe->id, function () use ($probe, $target, $player): ProbeMovement'), 'probe movement start runs under the probe lock');
    1652:$movementConstraintDbPath = $tmp . DIRECTORY_SEPARATOR . 'movement-constraint.sqlite';
    1653:$movementConstraintFactory = new DatabaseConnectionFactory(new DatabaseConfig('sqlite', $movementConstraintDbPath), $root);
    1659:    ->query("SELECT name FROM sqlite_master WHERE type = 'index' AND name NOT LIKE 'sqlite_%'")
    1694:$statsRankingDbPath = $tmp . DIRECTORY_SEPARATOR . 'stats-ranking.sqlite';
    1695:$statsRankingFactory = new DatabaseConnectionFactory(new DatabaseConfig('sqlite', $statsRankingDbPath), $root);
    1855:$statsDistanceDbPath = $tmp . DIRECTORY_SEPARATOR . 'stats-distance.sqlite';
    1856:$statsDistanceFactory = new DatabaseConnectionFactory(new DatabaseConfig('sqlite', $statsDistanceDbPath), $root);
    1879:$dbFactory = new DatabaseConnectionFactory(new DatabaseConfig('sqlite', $dbPath), $root);
    1907:$othersVisitedMigrationDbPath = $tmp . DIRECTORY_SEPARATOR . 'others-visited-migration.sqlite';
    1908:$othersVisitedMigrationPdo = new PDO('sqlite:' . $othersVisitedMigrationDbPath);
    1926:file_put_contents($othersVisitedMigrationConfig, json_encode(['driver' => 'sqlite', 'path' => $othersVisitedMigrationDbPath], JSON_THROW_ON_ERROR));
    1960:$legacyStorageMigrationPdo = new PDO('sqlite::memory:');
    2041:$legacyOtherPdo = new PDO('sqlite::memory:');
    2281:file_put_contents($othersCliConfigPath, json_encode(['driver' => 'sqlite', 'path' => $dbPath], JSON_THROW_ON_ERROR));
    2497:$othersAlertsMigrationDbPath = $tmp . DIRECTORY_SEPARATOR . 'others-alerts-migration.sqlite';
    2499:file_put_contents($othersAlertsMigrationConfig, json_encode(['driver' => 'sqlite', 'path' => $othersAlertsMigrationDbPath], JSON_THROW_ON_ERROR));
    2505:$othersAlertsMigrationPdo = new PDO('sqlite:' . $othersAlertsMigrationDbPath);
    2506:$othersAlertsMigrationTables = $othersAlertsMigrationPdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name='others_alerts'")->fetchAll(PDO::FETCH_COLUMN);
    2514:$alertIllustrationMigrationDbPath = $tmp . DIRECTORY_SEPARATOR . 'alert-illustration-migration.sqlite';
    2515:$alertIllustrationMigrationPdo = new PDO('sqlite:' . $alertIllustrationMigrationDbPath);
    2520:file_put_contents($alertIllustrationMigrationConfig, json_encode(['driver' => 'sqlite', 'path' => $alertIllustrationMigrationDbPath], JSON_THROW_ON_ERROR));
    2537:$activityMigrationPath = $tmp . DIRECTORY_SEPARATOR . 'player-activity-migration.sqlite';
    2538:$activityMigrationPdo = new PDO('sqlite:' . $activityMigrationPath, options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    2542:file_put_contents($activityMigrationConfig, json_encode(['driver' => 'sqlite', 'path' => $activityMigrationPath], JSON_THROW_ON_ERROR));
    2556:$itemMigrationDbPath = $tmp . DIRECTORY_SEPARATOR . 'item-metadata-migration.sqlite';
    2557:$itemMigrationPdo = new PDO('sqlite:' . $itemMigrationDbPath);
    2567:file_put_contents($itemMigrationConfig, json_encode(['driver'=>'sqlite','path'=>$itemMigrationDbPath], JSON_THROW_ON_ERROR));
    2587:$asteroidMigrationDbPath = $tmp . DIRECTORY_SEPARATOR . 'asteroid-trajectory-migration.sqlite';
    2589:file_put_contents($asteroidMigrationConfig, json_encode(['driver' => 'sqlite', 'path' => $asteroidMigrationDbPath], JSON_THROW_ON_ERROR));
    2598:$asteroidMigrationPdo = new PDO('sqlite:' . $asteroidMigrationDbPath);
    2599:$asteroidMigrationTables = $asteroidMigrationPdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name='asteroid_trajectories'")->fetchAll(PDO::FETCH_COLUMN);
    2607:$asteroidImpactAlertMigrationDbPath = $tmp . DIRECTORY_SEPARATOR . 'asteroid-impact-alert-migration.sqlite';
    2608:$asteroidImpactAlertMigrationPdo = new PDO('sqlite:' . $asteroidImpactAlertMigrationDbPath);
    2613:file_put_contents($asteroidImpactAlertMigrationConfig, json_encode(['driver' => 'sqlite', 'path' => $asteroidImpactAlertMigrationDbPath], JSON_THROW_ON_ERROR));
    4845:$multiScanDbPath = $tmp . DIRECTORY_SEPARATOR . 'multi-scan.sqlite';
    4846:$multiScanFactory = new DatabaseConnectionFactory(new DatabaseConfig('sqlite', $multiScanDbPath), $root);
    5183:        'driver' => 'sqlite',
    5251:    $detachedMigrationDb = $tmp . DIRECTORY_SEPARATOR . 'detached-migration.sqlite';
    5252:    $detachedMigrationFactory = new DatabaseConnectionFactory(new DatabaseConfig('sqlite', $detachedMigrationDb), $root);
    12604:$reservationRepairDbPath = $tmp . DIRECTORY_SEPARATOR . 'reservation-repair.sqlite';
    12606:file_put_contents($reservationRepairConfigPath, json_encode(['driver' => 'sqlite', 'path' => $reservationRepairDbPath], JSON_THROW_ON_ERROR));
    12607:$reservationRepairFactory = new DatabaseConnectionFactory(new DatabaseConfig('sqlite', $reservationRepairDbPath), $root);
    12677:$lootingTestDb = new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    <?php
    
    declare(strict_types=1);
    
    namespace VonNeumannGame\Repository;
    
    use PDO;
    use VonNeumannGame\Domain\ProbeMovement;
    use VonNeumannGame\Sector\SectorCoordinates;
    
    final class ProbeMovementRepository
    {
        public function __construct(private readonly PDO $pdo) {}
    
        public function create(
            int $probeId,
            SectorCoordinates $origin,
            SectorCoordinates $target,
            int $distance,
            array $timeline,
            float $fuelCostDeuterium,
        ): ProbeMovement {
            $now = gmdate('c');
            $stmt = $this->pdo->prepare(
                'INSERT INTO probe_movements
                 (probe_id, origin_x, origin_y, origin_z, target_x, target_y, target_z, distance, status, started_at, preparation_ends_at, acceleration_ends_at, cruise_ends_at, deceleration_ends_at, arrival_at, fuel_cost_deuterium, destruction_checked_at, destroyed_at, destruction_reason, created_at, updated_at)
                 VALUES (:probe_id, :origin_x, :origin_y, :origin_z, :target_x, :target_y, :target_z, :distance, :status, :started_at, :preparation_ends_at, :acceleration_ends_at, :cruise_ends_at, :deceleration_ends_at, :arrival_at, :fuel_cost_deuterium, NULL, NULL, NULL, :created_at, :updated_at)'
            );
            $stmt->execute([
                'probe_id' => $probeId,
                'origin_x' => $origin->getX(),
                'origin_y' => $origin->getY(),
                'origin_z' => $origin->getZ(),
                'target_x' => $target->getX(),
                'target_y' => $target->getY(),
                'target_z' => $target->getZ(),
                'distance' => $distance,
                'status' => 'preparing',
                'started_at' => $timeline['startedAt']->format('c'),
                'preparation_ends_at' => $timeline['preparationEndsAt']->format('c'),
                'acceleration_ends_at' => $timeline['accelerationEndsAt']->format('c'),
                'cruise_ends_at' => $timeline['cruiseEndsAt']->format('c'),
                'deceleration_ends_at' => $timeline['decelerationEndsAt']->format('c'),
                'arrival_at' => $timeline['arrivalAt']->format('c'),
                'fuel_cost_deuterium' => $fuelCostDeuterium,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
    
            return $this->findById((int) $this->pdo->lastInsertId()) ?? throw new \RuntimeException('Movement creation failed.');
        }
    
        public function findById(int $id): ?ProbeMovement
        {
            $stmt = $this->pdo->prepare('SELECT * FROM probe_movements WHERE id = :id');
            $stmt->execute(['id' => $id]);
            $row = $stmt->fetch();
    
            return $row ? $this->hydrate($row) : null;
        }
    
        public function findActiveByProbeId(int $probeId): ?ProbeMovement
        {
            $stmt = $this->pdo->prepare(
                "SELECT * FROM probe_movements
                 WHERE probe_id = :probe_id AND status IN ('preparing', 'accelerating', 'cruising', 'decelerating')
                 ORDER BY id DESC LIMIT 1"
            );
            $stmt->execute(['probe_id' => $probeId]);
            $row = $stmt->fetch();
    
            return $row ? $this->hydrate($row) : null;
        }
    
        public function findLatestByProbeId(int $probeId): ?ProbeMovement
        {
            $stmt = $this->pdo->prepare('SELECT * FROM probe_movements WHERE probe_id = :probe_id ORDER BY id DESC LIMIT 1');
            $stmt->execute(['probe_id' => $probeId]);
            $row = $stmt->fetch();
    
            return $row ? $this->hydrate($row) : null;
        }
    
        public function transportTransition(ProbeMovement $movement, bool $arrival): void
        {
            (new TransportRepository($this->pdo))->movement($movement->probeId,
                strtotime($arrival ? $movement->arrivalAt : $movement->preparationEndsAt), $arrival);
        }
    
        public function save(ProbeMovement $movement): void
        {
            $movement->updatedAt = gmdate('c');
            $stmt = $this->pdo->prepare(
                'UPDATE probe_movements SET status = :status, destruction_checked_at = :destruction_checked_at, destroyed_at = :destroyed_at, destruction_reason = :destruction_reason, updated_at = :updated_at WHERE id = :id'
            );
            $stmt->execute([
                'id' => $movement->id,
                'status' => $movement->status,
                'destruction_checked_at' => $movement->destructionCheckedAt,
                'destroyed_at' => $movement->destroyedAt,
                'destruction_reason' => $movement->destructionReason,
                'updated_at' => $movement->updatedAt,
            ]);
        }
    
        private function hydrate(array $row): ProbeMovement
        {
            return new ProbeMovement(
                (int) $row['id'],
                (int) $row['probe_id'],
                new SectorCoordinates((int) $row['origin_x'], (int) $row['origin_y'], (int) $row['origin_z']),
                new SectorCoordinates((int) $row['target_x'], (int) $row['target_y'], (int) $row['target_z']),
                (int) $row['distance'],
                (string) $row['status'],
                (string) $row['started_at'],
                (string) $row['preparation_ends_at'],
                (string) $row['acceleration_ends_at'],
                (string) $row['cruise_ends_at'],
                (string) $row['deceleration_ends_at'],
                (string) $row['arrival_at'],
                (float) $row['fuel_cost_deuterium'],
                $row['destruction_checked_at'] !== null ? (string) $row['destruction_checked_at'] : null,
                $row['destroyed_at'] !== null ? (string) $row['destroyed_at'] : null,
                $row['destruction_reason'] !== null ? (string) $row['destruction_reason'] : null,
                (string) $row['created_at'],
                (string) $row['updated_at'],
            );
        }
    }
    <?php
    
    declare(strict_types=1);
    
    namespace VonNeumannGame\Database;
    
    use PDO;
    
    final class DatabaseConnectionFactory
    {
        public function __construct(
            private readonly DatabaseConfig $config,
            private readonly string $projectRoot,
        ) {}
    
        public function create(): PDO
        {
            $pdo = match ($this->config->driver) {
                'sqlite' => $this->createSqliteConnection(),
                'mysql' => $this->createMysqlConnection(),
                default => throw new \InvalidArgumentException("Unsupported DB driver '{$this->config->driver}'"),
            };
    
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    
            return $pdo;
        }
    
        public function initializeSchema(PDO $pdo): void
        {
            (new SchemaInitializer($this->config->driver))->initialize($pdo);
        }
    
        private function createSqliteConnection(): PDO
        {
            if ($this->config->path === null) {
                throw new \InvalidArgumentException('SQLite database path is required.');
            }
    
            $path = $this->absolutePath($this->config->path);
            $directory = dirname($path);
            if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
                throw new \RuntimeException("Unable to create database directory '$directory'");
            }
    
            return new PDO('sqlite:' . $path);
        }
    
        private function createMysqlConnection(): PDO
        {
            $dsn = sprintf(
                'mysql:host=%s;port=%d;dbname=%s;charset=%s',
                $this->config->host ?? 'localhost',
                $this->config->port,
                $this->config->database ?? '',
                $this->config->charset,
            );
    
            return new PDO($dsn, $this->config->username, $this->config->password);
        }
    
        private function absolutePath(string $path): string
        {
            if (str_starts_with($path, DIRECTORY_SEPARATOR)) {
                return $path;
            }
    
            return rtrim($this->projectRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $path;
        }
    }
    -rw-rw-r-- 1 gnieark gnieark  58 Jun 23  2026 config/database-sample.json
    -rw-rw-r-- 1 gnieark gnieark 176 Jul  2 10:38 config/database.json
                if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
    ✓ • 0ms

## Activity

    $ sed -n '1665,1698p' tests/ApiTests.php; rg -n 'status = .(arrived|cancelled|completed|destroyed)' src/Service/ProbeMovementService.php; rg -n 'function hydrate|function save\(' src/Repository/NeumannProbeRepository.php; cat src/Domain/ProbeMovement.php | head -82; cat tests/StorageConcurrencyTests.php | head -90; ls tests | head -55; cat AGENTS.md
        'idx_manny_tasks_target_container',
        'idx_probe_items_storage_container_id',
        'idx_probe_messages_recipient_endpoint',
        'idx_probe_messages_sender_endpoint',
    ] as $canonicalIndexName) {
        $test->assert(in_array($canonicalIndexName, $canonicalIndexNames, true), "canonical SQLite schema creates {$canonicalIndexName}");
    }
    $movementConstraintIndexes = $movementConstraintPdo->query('PRAGMA index_list(probe_movements)')->fetchAll(PDO::FETCH_ASSOC);
    $movementConstraintIndex = null;
    foreach ($movementConstraintIndexes as $index) {
        if (($index['name'] ?? null) === 'idx_probe_movements_one_active_per_probe') {
            $movementConstraintIndex = $index;
            break;
        }
    }
    $test->assert(is_array($movementConstraintIndex) && (int) ($movementConstraintIndex['unique'] ?? 0) === 1, 'SQLite schema creates a unique active movement index');
    $movementConstraintPlayers = new PlayerRepository($movementConstraintPdo);
    $movementConstraintProbes = new NeumannProbeRepository($movementConstraintPdo);
    $movementConstraintMovements = new ProbeMovementRepository($movementConstraintPdo);
    $movementConstraintPlayer = $movementConstraintPlayers->createPlayer('movement-constraint', 'Movement Constraint', null, new SectorCoordinates(0, 0, 0));
    $movementConstraintProbe = $movementConstraintProbes->createForPlayer($movementConstraintPlayer->id, 'Constraint Probe', $movementConstraintPlayer->homeSector);
    $movementConstraintTimeline = (new MovementDurationCalculator())->timeline(new DateTimeImmutable('now', new DateTimeZone('UTC')), 1);
    $movementConstraintMovements->create($movementConstraintProbe->id, new SectorCoordinates(0, 0, 0), new SectorCoordinates(2, 0, 0), 1, $movementConstraintTimeline, 1.0);
    $test->assertThrows(
        fn() => $movementConstraintMovements->create($movementConstraintProbe->id, new SectorCoordinates(0, 0, 0), new SectorCoordinates(0, 2, 0), 1, $movementConstraintTimeline, 1.0),
        'database rejects a second active movement for the same probe'
    );
    
    
    $statsRankingDbPath = $tmp . DIRECTORY_SEPARATOR . 'stats-ranking.sqlite';
    $statsRankingFactory = new DatabaseConnectionFactory(new DatabaseConfig('sqlite', $statsRankingDbPath), $root);
    $statsRankingPdo = $statsRankingFactory->create();
    $statsRankingFactory->initializeSchema($statsRankingPdo);
    $statsRankingPlayers = new PlayerRepository($statsRankingPdo);
    153:            $movement->status = 'cancelled';
    214:            $movement->status = 'arrived';
    227:                $movement->status = 'destroyed';
    447:            $movement->status = 'destroyed';
    283:    public function save(NeumannProbe $probe): void
    480:    private function hydrate(array $row): NeumannProbe
    <?php
    
    declare(strict_types=1);
    
    namespace VonNeumannGame\Domain;
    
    use VonNeumannGame\Sector\SectorCoordinates;
    
    final class ProbeMovement
    {
        public function __construct(
            public readonly int $id,
            public readonly int $probeId,
            public SectorCoordinates $origin,
            public SectorCoordinates $target,
            public int $distance,
            public string $status,
            public string $startedAt,
            public string $preparationEndsAt,
            public string $accelerationEndsAt,
            public string $cruiseEndsAt,
            public string $decelerationEndsAt,
            public string $arrivalAt,
            public float $fuelCostDeuterium,
            public ?string $destructionCheckedAt,
            public ?string $destroyedAt,
            public ?string $destructionReason,
            public readonly string $createdAt,
            public string $updatedAt,
        ) {}
    }
    <?php
    
    declare(strict_types=1);
    
    require_once __DIR__.'/../vendor/autoload.php';
    
    use VonNeumannGame\Database\DatabaseConfig;
    use VonNeumannGame\Database\DatabaseConnectionFactory;
    use VonNeumannGame\Database\SchemaInitializer;
    use VonNeumannGame\Repository\OthersRepository;
    use VonNeumannGame\Repository\ScheduledEventRepository;
    use VonNeumannGame\Repository\GerminationDepotRepository;
    use VonNeumannGame\Sector\SectorCoordinates;
    use VonNeumannGame\Sector\SectorFileRepository;
    use VonNeumannGame\Sector\SectorService;
    use VonNeumannGame\Sector\SectorContent;
    use VonNeumannGame\Sector\SectorContentGenerator;
    use VonNeumannGame\Service\GerminationDepotService;
    use VonNeumannGame\Service\SectorStorageTransferService;
    use VonNeumannGame\Service\SectorEffectService;
    use VonNeumannGame\Service\AnomalyBroadcastService;
    
    require_once __DIR__.'/Support/StorageTestPdo.php';
    
    if (!function_exists('pcntl_fork')) { throw new RuntimeException('pcntl is required for actual multiprocess races.'); }
    $mysqlConfig=null;
    foreach(array_slice($argv,1) as $arg){
        if(str_starts_with($arg,'--mysql-config=')){$mysqlConfig=substr($arg,15);}
        else{throw new InvalidArgumentException('Usage: php tests/StorageConcurrencyTests.php [--mysql-config=PATH]');}
    }
    $directory=sys_get_temp_dir().'/vng-storage-race-'.bin2hex(random_bytes(6));mkdir($directory,0700);
    $tables=[];
    if($mysqlConfig!==null){
        $config=DatabaseConfig::fromFile($mysqlConfig);
        if($config->driver!=='mysql'){throw new RuntimeException('The configured database must use MySQL/MariaDB.');}
        $statements=(new ReflectionMethod(SchemaInitializer::class,'statements'))->invoke(new SchemaInitializer('mysql'));
        $prefix='storage_test_'.bin2hex(random_bytes(5)).'_';
        foreach($statements as $sql){if(preg_match('/CREATE TABLE IF NOT EXISTS (\\w+)/',$sql,$match)){$tables[$match[1]]=$prefix.count($tables);}}
    }else{$config=new DatabaseConfig('sqlite',path:$directory.'/race.sqlite');}
    $factory=new DatabaseConnectionFactory($config,dirname(__DIR__));
    $connect=static function()use($factory,$tables):PDO{
        $db=$factory->create();
        if($db->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'){$db->exec('PRAGMA busy_timeout=5000');return $db;}
        return new StorageTestPdo($db,$tables);
    };
    $services=static function(PDO $db)use($directory):array{
        $others=new OthersRepository($db);$events=new ScheduledEventRepository($db);$depots=new GerminationDepotRepository($db);
        $detached=new \VonNeumannGame\Repository\DetachedStorageContainerRepository($db);$sectors=new SectorService(new SectorFileRepository($directory),new SectorContentGenerator(),'concurrency-fixture',pdo:$db,detachedContainers:$detached,germinationDepots:$depots);
        $transaction=new \VonNeumannGame\Database\StorageTransaction($db);$locks=new \VonNeumannGame\Repository\Storage\StorageLockRepository($db);$transfers=new \VonNeumannGame\Repository\Storage\SectorStorageTransferRepository($db);$inventories=new \VonNeumannGame\Repository\Storage\InventoryTransferRepositoryFactory($db);
        $effects=new SectorEffectService(new \VonNeumannGame\Repository\Storage\SectorEffectRepository($db),$events,$sectors);$waves=new AnomalyBroadcastService(new \VonNeumannGame\Repository\Storage\AnomalyBroadcastRepository($db),$transaction,$locks,$events,new \VonNeumannGame\Repository\OthersAuditRepository($db));
        $construction=new GerminationDepotService($others,$events,$sectors,$effects,$waves,$transaction,$locks,new \VonNeumannGame\Repository\Storage\StorageActorRepository($db),$depots,$detached);
        return [$others,$construction,new SectorStorageTransferService($transaction,$locks,$transfers,$inventories,$depots,$construction)];
    };
    $assert=static function(bool $condition,string $message):void{if(!$condition){throw new RuntimeException($message);}echo 'PASS '.$message.PHP_EOL;};
    // Each child owns a distinct connection and waits on a pipe barrier after connecting.
    $race=static function(array $operations)use($connect):array{
        $children=[];
        foreach($operations as $operation){
            $pair=stream_socket_pair(STREAM_PF_UNIX,STREAM_SOCK_STREAM,0);
            if($pair===false){throw new RuntimeException('Unable to create race barrier.');}
            $pid=pcntl_fork();
            if($pid===-1){throw new RuntimeException('Unable to fork worker.');}
            if($pid===0){
                fclose($pair[0]);stream_set_timeout($pair[1],20);
                try{
                    $db=$connect();fwrite($pair[1],"ready\n");fgets($pair[1]);
                    try{$result=['ok'=>true,'result'=>$operation($db)];}
                    catch(Throwable $error){$result=['ok'=>false,'class'=>get_class($error),'message'=>$error->getMessage(),'cause'=>$error->getPrevious()?->getMessage(),'code'=>$error->errorCode??null];}
                    fwrite($pair[1],json_encode($result,JSON_THROW_ON_ERROR)."\n");fclose($pair[1]);exit(0);
                }catch(Throwable $error){fwrite($pair[1],json_encode(['ok'=>false,'message'=>$error->getMessage()])."\n");exit(1);}
            }
            fclose($pair[1]);stream_set_timeout($pair[0],20);$children[]=[$pid,$pair[0]];
        }
        foreach($children as [$pid,$pipe]){if(trim((string)fgets($pipe))!=='ready'){throw new RuntimeException('Worker did not reach the race barrier.');}}
        foreach($children as [$pid,$pipe]){fwrite($pipe,"go\n");}
        $results=[];
        foreach($children as [$pid,$pipe]){$results[]=json_decode((string)fgets($pipe),true,512,JSON_THROW_ON_ERROR);fclose($pipe);pcntl_waitpid($pid,$status);}
        return $results;
    };
    try{
        $db=$connect();(new SchemaInitializer($config->driver))->initialize($db);
        if ($mysqlConfig !== null) {
            // Exercise the maintenance upgrade against the actual MariaDB DDL, on
            // this suite's isolated tables, while no worker is running.
            $db->exec('ALTER TABLE sector_effects MODIFY COLUMN effect_type VARCHAR(255) NOT NULL');
            $db->exec("ALTER TABLE sector_effects ADD CONSTRAINT old_effect_type CHECK(effect_type IN ('add_object','consume_object','patch_objects'))");
            $migration = new \VonNeumannGame\Database\Migration\SectorCreationSchemaMigration($db);
            $assert($migration->run(false)['changeRequired'], 'MariaDB schema dry run detects the old sector effect constraint');
            $migration->run(true);
            $assert(!$migration->run(true)['changeRequired'], 'MariaDB sector creation schema upgrade is resumable');
    AlertsUiTests.cjs
    ApiTests.php
    ArchiveProvenanceMigrationTests.php
    BenchmarkCraftingBatches.php
    DeprecatedEndpointLogAuditTests.py
    DetachedContainerMannyUiTests.cjs
    DormantContainerUiTests.cjs
    InventoryJettisonUiTests.cjs
    MessageFormsStorageTests.php
    MessageFormsUiTests.cjs
    MineableCutoverMysqlTests.php
    OthersControlSchemaTests.php
    PersistenceArchitectureTests.php
    ProbeLootingLaunchRehearsalTests.php
    ProbeLootingMysqlTests.php
    ProbeLootingUiTests.cjs
    SectorTests.php
    StorageConcurrencyTests.php
    Support
    normalusetest.php
    # Instructions projet
    
    - Le serveur PHP-FPM de dev tourne sur `127.0.0.1:8000`.
    - C’est une base de développement : Codex peut écrire dedans pour tester, et même laisser des sondes dans la base de données.
    - Préférer `php tests/ApiTests.php` pour les tests API, `php tests/SectorTests.php` pour les tests internes au moteur et `python3 -B -m unittest discover -s scripts/others_control/tests -v` pour les tests des scripts de contrôle Others. Exécuter ces commandes depuis la racine du projet et mettre les tests concernés à jour.
    - Tenir à jour docs/openapi.yaml (docs/openapi-others.yaml pour l’API des Others) et CHANGELOG.md (pour les changements significatifs et/ou contrat API)
    - Toute modification du contrat API, y compris un ajout d’endpoint, de schéma, de champ ou de valeur d’énumération, doit incrémenter la version publique commune : `ApiKernel::API_VERSION`, `info.version` des deux documents OpenAPI et l’exemple de `GET /api/version`. Documenter cette version dans `CHANGELOG.md` et mettre à jour les tests API associés.
    - Les coordonnées absolues ne sont jamais exposées (ni API ni WEBUI).
    - Ne mettre en place aucun patch, chemin d'exécution ou fallback de rétrocompatibilité : le code courant ne prend en charge que le format canonique.
    - Toute modification de structure de la base de données doit être déclarée dans `src/Database/SchemaInitializer.php`.
    - Toute migration ou transformation de données existantes doit être fournie sous forme de script de migration explicite, qu'elle concerne les données SQL ou les fichiers JSON des secteurs.
    - Pour les textes en français, le vouvoiement des utilisateurs est d'usage. Mais ça n'empêche pas de distiller de l'humour.
    ✓ • 0ms

## Activity

    file changes: Completed · 2 changes
    Update { move_path: None }: /home/gnieark/Von-Neumann-Game/CHANGELOG.md
    @@ -4,2 +4,8 @@
     
    +## 2026-12-31
    +
    +### Fixed
    +
    +- L’observation d’un secteur recherche séparément les sondes présentes et celles en route vers ce secteur. La requête utilise les index existants pour éviter de parcourir l’historique des déplacements à chaque observation. Aucune migration nécessaire.
    +
     ## 2026-12-30
    Update { move_path: None }: /home/gnieark/Von-Neumann-Game/src/Repository/NeumannProbeRepository.php
    @@ -162,10 +162,18 @@
         {
    +        // Match the generated column on MySQL and the partial index predicate on SQLite.
    +        $activeMovement = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
    +            ? 'active_probe_id IS NOT NULL'
    +            : "status IN ('preparing', 'accelerating', 'cruising', 'decelerating')";
    +
             $stmt = $this->pdo->prepare(
    -            "SELECT DISTINCT p.*
    +            "SELECT p.*
                  FROM neumann_probes p
    -             LEFT JOIN probe_movements m
    -               ON m.probe_id = p.id
    -              AND m.status IN ('preparing', 'accelerating', 'cruising', 'decelerating')
    -             WHERE (p.sector_x = :current_x AND p.sector_y = :current_y AND p.sector_z = :current_z)
    -                OR (m.target_x = :target_x AND m.target_y = :target_y AND m.target_z = :target_z)
    +             JOIN (
    +                 SELECT id FROM neumann_probes
    +                 WHERE sector_x = :current_x AND sector_y = :current_y AND sector_z = :current_z
    +                 UNION
    +                 SELECT probe_id FROM probe_movements
    +                 WHERE $activeMovement
    +                   AND target_x = :target_x AND target_y = :target_y AND target_z = :target_z
    +             ) candidates ON candidates.id = p.id
                  ORDER BY p.id ASC"

## Activity

    file changes: Completed · 1 changes
    Update { move_path: None }: /home/gnieark/Von-Neumann-Game/tests/ApiTests.php
    @@ -1686,3 +1686,3 @@
     $movementConstraintTimeline = (new MovementDurationCalculator())->timeline(new DateTimeImmutable('now', new DateTimeZone('UTC')), 1);
    -$movementConstraintMovements->create($movementConstraintProbe->id, new SectorCoordinates(0, 0, 0), new SectorCoordinates(2, 0, 0), 1, $movementConstraintTimeline, 1.0);
    +$candidateMovement = $movementConstraintMovements->create($movementConstraintProbe->id, new SectorCoordinates(0, 0, 0), new SectorCoordinates(2, 0, 0), 1, $movementConstraintTimeline, 1.0);
     $test->assertThrows(
    @@ -1692,2 +1692,24 @@
     
    +$residentProbe = $movementConstraintProbes->createForPlayer($movementConstraintPlayer->id, 'Resident probe', $candidateMovement->target);
    +$candidateIds = static fn(SectorCoordinates $sector): array =>
    +    array_column($movementConstraintProbes->findObservableCandidatesBySector($sector), 'id');
    +$test->assertEquals([$movementConstraintProbe->id], $candidateIds($candidateMovement->origin), 'departing probe remains a candidate at its persisted location');
    +foreach (['preparing', 'accelerating', 'cruising', 'decelerating'] as $phase) {
    +    $candidateMovement->status = $phase;
    +    $movementConstraintMovements->save($candidateMovement);
    +    $test->assertEquals(
    +        [$movementConstraintProbe->id, $residentProbe->id],
    +        $candidateIds($candidateMovement->target),
    +        "destination candidates include the $phase probe and resident in id order",
    +    );
    +}
    +$test->assertEquals([], $candidateIds(new SectorCoordinates(2, 1, 1)), 'unrelated sectors have no candidates');
    +$movementConstraintProbe->currentSector = $candidateMovement->target;
    +$movementConstraintProbes->save($movementConstraintProbe);
    +$test->assertEquals([$movementConstraintProbe->id, $residentProbe->id], $candidateIds($candidateMovement->target), 'a probe matching both locations appears only once');
    +$candidateMovement->status = 'arrived';
    +$movementConstraintMovements->save($candidateMovement);
    +$movementConstraintProbe->currentSector = $candidateMovement->origin;
    +$movementConstraintProbes->save($movementConstraintProbe);
    +$test->assertEquals([$residentProbe->id], $candidateIds($candidateMovement->target), 'past arrivals do not make a probe observable after it leaves');
     

## Activity

    $ php -l src/Repository/NeumannProbeRepository.php && php -l tests/ApiTests.php && git diff --check; rg -n '\$(candidateIds|candidateMovement|residentProbe)\b' tests/ApiTests.php; sed -n '283,334p' src/Repository/NeumannProbeRepository.php; cat tests/Support/StorageTestPdo.php | head -92; php -r 'require "vendor/autoload.php"; $pdo=(new VonNeumannGame\AppFactory(getcwd()))->pdo();echo $pdo->query("select version()")->fetchColumn(),PHP_EOL;'
    No syntax errors detected in src/Repository/NeumannProbeRepository.php
    No syntax errors detected in tests/ApiTests.php
    1687:$candidateMovement = $movementConstraintMovements->create($movementConstraintProbe->id, new SectorCoordinates(0, 0, 0), new SectorCoordinates(2, 0, 0), 1, $movementConstraintTimeline, 1.0);
    1693:$residentProbe = $movementConstraintProbes->createForPlayer($movementConstraintPlayer->id, 'Resident probe', $candidateMovement->target);
    1694:$candidateIds = static fn(SectorCoordinates $sector): array =>
    1696:$test->assertEquals([$movementConstraintProbe->id], $candidateIds($candidateMovement->origin), 'departing probe remains a candidate at its persisted location');
    1698:    $candidateMovement->status = $phase;
    1699:    $movementConstraintMovements->save($candidateMovement);
    1701:        [$movementConstraintProbe->id, $residentProbe->id],
    1702:        $candidateIds($candidateMovement->target),
    1706:$test->assertEquals([], $candidateIds(new SectorCoordinates(2, 1, 1)), 'unrelated sectors have no candidates');
    1707:$movementConstraintProbe->currentSector = $candidateMovement->target;
    1709:$test->assertEquals([$movementConstraintProbe->id, $residentProbe->id], $candidateIds($candidateMovement->target), 'a probe matching both locations appears only once');
    1710:$candidateMovement->status = 'arrived';
    1711:$movementConstraintMovements->save($candidateMovement);
    1712:$movementConstraintProbe->currentSector = $candidateMovement->origin;
    1714:$test->assertEquals([$residentProbe->id], $candidateIds($candidateMovement->target), 'past arrivals do not make a probe observable after it leaves');
                    'networks' => [],
                ];
                $participants[$id]['networks'][(int) $row['scut_network_id']] = true;
            }
    
            return $participants;
        }
    
        public function save(NeumannProbe $probe): void
        {
            $probe->updatedAt = gmdate('c');
            $stmt = $this->pdo->prepare(
                'UPDATE neumann_probes SET
                    name = :name,
                    sector_x = :x,
                    sector_y = :y,
                    sector_z = :z,
                    velocity_c = :velocity_c,
                    acceleration_c_per_day = :acceleration_c_per_day,
                    direction_x = :direction_x,
                    direction_y = :direction_y,
                    direction_z = :direction_z,
                    status = :status,
                    integrity_percent = :integrity_percent,
                    energy_stored = :energy_stored,
                    deuterium_stock = :deuterium_stock,
                    internal_clock_rate = :internal_clock_rate,
                    current_task = :current_task,
                    entered_current_sector_at = :entered_current_sector_at,
                    updated_at = :updated_at,
                    exclude_from_stats = :exclude_from_stats
                 WHERE id = :id'
            );
            $stmt->execute([
                'id' => $probe->id,
                'name' => $probe->name,
                'x' => $probe->currentSector->getX(),
                'y' => $probe->currentSector->getY(),
                'z' => $probe->currentSector->getZ(),
                'velocity_c' => $probe->velocityC,
                'acceleration_c_per_day' => $probe->accelerationCPerDay,
                'direction_x' => $probe->direction->x,
                'direction_y' => $probe->direction->y,
                'direction_z' => $probe->direction->z,
                'status' => $probe->status->value,
                'integrity_percent' => $probe->integrityPercent,
                'energy_stored' => $probe->energyStored,
                'deuterium_stock' => $probe->deuteriumStock,
                'internal_clock_rate' => $probe->internalClockRate,
                'current_task' => $probe->currentTask,
                'entered_current_sector_at' => $probe->enteredCurrentSectorAt,
                'updated_at' => $probe->updatedAt,
    <?php
    
    declare(strict_types=1);
    
    final class StorageSqlMetrics
    {
        public int $queries=0;
        public int $rows=0;
        public int $maxParameters=0;
        public function reset():void{$this->queries=0;$this->rows=0;$this->maxParameters=0;}
        public function snapshot():array{return ['queries'=>$this->queries,'rows'=>$this->rows,'maxParameters'=>$this->maxParameters];}
    }
    
    final class StorageCountingStatement extends PDOStatement
    {
        protected function __construct(private StorageSqlMetrics $metrics) {}
        public function execute(?array $params=null):bool {
            $this->metrics->queries++;$this->metrics->maxParameters=max($this->metrics->maxParameters,count($params??[]));
            return parent::execute($params);
        }
        public function fetchAll(int $mode=PDO::FETCH_DEFAULT,mixed ...$args):array {
            $rows=parent::fetchAll($mode,...$args);$this->metrics->rows+=count($rows);return $rows;
        }
        public function fetch(int $mode=PDO::FETCH_DEFAULT,int $cursorOrientation=PDO::FETCH_ORI_NEXT,int $cursorOffset=0):mixed {
            $row=parent::fetch($mode,$cursorOrientation,$cursorOffset);$this->metrics->rows+=(int)($row!==false);return $row;
        }
    }
    
    /** Isolates every SQL table while preserving real, independent MariaDB connections. */
    final class StorageTestPdo extends PDO
    {
        public function __construct(private PDO $connection, private array $tables = []) {
            $this->metrics = new StorageSqlMetrics();
            $connection->setAttribute(PDO::ATTR_STATEMENT_CLASS,[StorageCountingStatement::class,[$this->metrics]]);
        }
        public readonly StorageSqlMetrics $metrics;
        public ?\Closure $beforeCommit = null;
        private function sql(string $sql): string
        {
            if ($this->tables === []) { return $sql; }
            return preg_replace_callback('/\\b(' . implode('|', array_keys($this->tables)) . ')\\b/', fn(array $m): string => $this->tables[$m[1]], $sql);
        }
        public function exec(string $statement): int|false { $this->metrics->queries++; return $this->connection->exec($this->sql($statement)); }
        public function prepare(string $query, array $options = []): PDOStatement|false { return $this->connection->prepare($this->sql($query), $options); }
        public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
        { $this->metrics->queries++; return $fetchMode === null ? $this->connection->query($this->sql($query)) : $this->connection->query($this->sql($query), $fetchMode, ...$fetchModeArgs); }
        public function beginTransaction(): bool { return $this->connection->beginTransaction(); }
        public function commit(): bool { if ($this->beforeCommit !== null) { ($this->beforeCommit)($this); } return $this->connection->commit(); }
        public function rollBack(): bool { return $this->connection->rollBack(); }
        public function inTransaction(): bool { return $this->connection->inTransaction(); }
        public function lastInsertId(?string $name = null): string|false { return $this->connection->lastInsertId($name); }
        public function getAttribute(int $attribute): mixed { return $this->connection->getAttribute($attribute); }
        public function setAttribute(int $attribute, mixed $value): bool { return $this->connection->setAttribute($attribute, $value); }
        public function quote(string $string, int $type = PDO::PARAM_STR): string|false { return $this->connection->quote($string, $type); }
    }
    
    PHP Fatal error:  Uncaught PDOException: SQLSTATE[HY000] [2002] Unknown error while connecting in /home/gnieark/Von-Neumann-Game/src/Database/DatabaseConnectionFactory.php:60
    Stack trace:
    #0 /home/gnieark/Von-Neumann-Game/src/Database/DatabaseConnectionFactory.php(60): PDO->__construct()
    #1 /home/gnieark/Von-Neumann-Game/src/Database/DatabaseConnectionFactory.php(20): VonNeumannGame\Database\DatabaseConnectionFactory->createMysqlConnection()
    #2 /home/gnieark/Von-Neumann-Game/src/AppFactory.php(143): VonNeumannGame\Database\DatabaseConnectionFactory->create()
    #3 Command line code(1): VonNeumannGame\AppFactory->pdo()
    #4 {main}
      thrown in /home/gnieark/Von-Neumann-Game/src/Database/DatabaseConnectionFactory.php on line 60
    ✗ (255) • 113ms

## Activity

    $ php -r 'require "vendor/autoload.php"; $pdo=(new VonNeumannGame\AppFactory(getcwd()))->pdo();echo $pdo->query("select version()")->fetchColumn(),PHP_EOL;'
    10.11.19-MariaDB-0+deb12u1-log
    ✓ • 0ms

## Assistant

La requête rassemble maintenant les identifiants des sondes présentes et de celles qui arrivent, puis charge chaque sonde une seule fois. Les suites API et moteur sont lancées. Je vais aussi contrôler les index réellement choisis par les deux bases.

## Activity

    $ tail -8 /tmp/vng-candidates-Api-yeetAM; tail -6 /tmp/vng-candidates-Sector-wqW4KQ; git diff --stat; sed -n '145,163p' src/Database/SchemaInitializer.php; sed -n '1,75p' src/Repository/PlayerRepository.php; rg -n 'Tests failed|✗|Fatal|Warning' /tmp/vng-candidates-Api-yeetAM | head -10
    OK account deletion detaches outside Mannys from the deleted probe (expected: NULL, got: NULL)
    OK account deletion clears outside Manny tasks (expected: NULL, got: NULL)
    OK account deletion preserves detached containers owned by destroyed probes
    OK detached containers preserve the historical destroyed-probe id (expected: 40, got: 40)
    OK account deletion marks outside sector Mannys as abandoned (expected: 'abandoned', got: 'abandoned')
    OK explicitly migrated orphan Mannys remain abandoned on observation (expected: 'abandoned', got: 'abandoned')
    OK explicitly migrated orphan Mannys remain salvageable (expected: true, got: true)
    OK observation preserves the migrated abandoned Manny descriptor (expected: 'abandoned', got: 'abandoned')
    ))
    ✓ batch rollback restores fuel after commit (expected: 10000.0, got: 10000.0)
    ✓ batch rollback restores consumed components after commit (expected: 2, got: 2)
    ✓ batch rollback removes scheduler events after commit (expected: 0, got: 0)
    ✓ batch rollback removes tasks and reservations after commit (expected: 0, got: 0)
    ✓ fresh batch succeeds after discarded context: commit (expected: 2, got: 2)
     .gitignore                                |  7 +++++++
     CHANGELOG.md                              |  6 ++++++
     src/Repository/NeumannProbeRepository.php | 20 ++++++++++++++------
     tests/ApiTests.php                        | 24 +++++++++++++++++++++++-
     4 files changed, 50 insertions(+), 7 deletions(-)
        }
    
        private function statements(): array
        {
            $id = $this->driver === 'mysql' ? 'INT AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
            $text = $this->driver === 'mysql' ? 'VARCHAR(255)' : 'TEXT';
            $nullableText = $this->driver === 'mysql' ? 'VARCHAR(255) NULL' : 'TEXT NULL';
            $nullableUrl = $this->driver === 'mysql' ? 'VARCHAR(2048) NULL' : 'TEXT NULL';
            $caseSensitiveText = $this->driver === 'mysql' ? 'VARCHAR(255) COLLATE utf8mb4_bin' : 'TEXT';
            $decimal = $this->driver === 'mysql' ? 'DOUBLE' : 'REAL';
            $boolean = $this->driver === 'mysql' ? 'BOOLEAN NOT NULL DEFAULT FALSE' : 'INTEGER NOT NULL DEFAULT 0';
            $activeMovementColumn = $this->driver === 'mysql'
                ? ",
                    active_probe_id INTEGER GENERATED ALWAYS AS (CASE WHEN status IN ('preparing','accelerating','cruising','decelerating') THEN probe_id ELSE NULL END) STORED"
                : '';
            $activeAsteroidTrajectoryColumn = $this->driver === 'mysql'
                ? ",
                    active_asteroid_id VARCHAR(255) GENERATED ALWAYS AS (CASE WHEN status IN ('accelerating','coasting','crossing_sector','orbiting_black_hole') THEN asteroid_id ELSE NULL END) STORED"
                : '';
    <?php
    
    declare(strict_types=1);
    
    namespace VonNeumannGame\Repository;
    
    use PDO;
    use VonNeumannGame\Domain\Player;
    use VonNeumannGame\Sector\SectorCoordinates;
    
    final class PlayerRepository
    {
        public function __construct(private readonly PDO $pdo) {}
    
        public function isSystem(int $id): bool
        {
            $stmt = $this->pdo->prepare('SELECT 1 FROM system_accounts WHERE player_id=?');
            $stmt->execute([$id]);
            return (bool)$stmt->fetchColumn();
        }
    
        public function createPlayer(string $username, ?string $displayName, ?string $passwordHash = null, ?SectorCoordinates $homeSector = null): Player
        {
            $homeSector ??= SectorCoordinates::origin();
            $now = gmdate('c');
            $stmt = $this->pdo->prepare(
                'INSERT INTO players (username, display_name, password_hash, default_probe_id, home_sector_x, home_sector_y, home_sector_z, last_game_action_at, created_at, updated_at)
                 VALUES (:username, :display_name, :password_hash, NULL, :x, :y, :z, :activity_at, :created_at, :updated_at)'
            );
            $stmt->execute([
                'username' => $username,
                'display_name' => $displayName,
                'password_hash' => $passwordHash,
                'x' => $homeSector->getX(),
                'y' => $homeSector->getY(),
                'z' => $homeSector->getZ(),
                'activity_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
    
            return $this->findById((int) $this->pdo->lastInsertId()) ?? throw new \RuntimeException('Player creation failed.');
        }
    
        public function findById(int $id): ?Player
        {
            $stmt = $this->pdo->prepare('SELECT * FROM players WHERE id = :id');
            $stmt->execute(['id' => $id]);
            $row = $stmt->fetch();
    
            return $row ? $this->hydrate($row) : null;
        }
    
        public function findByUsername(string $username): ?Player
        {
            $stmt = $this->pdo->prepare('SELECT * FROM players WHERE username = :username');
            $stmt->execute(['username' => $username]);
            $row = $stmt->fetch();
    
            return $row ? $this->hydrate($row) : null;
        }
    
        public function existsByUsername(string $username): bool
        {
            $stmt = $this->pdo->prepare('SELECT 1 FROM players WHERE username = :username');
            $stmt->execute(['username' => $username]);
    
            return (bool) $stmt->fetchColumn();
        }
    
        public function setDefaultProbe(int $playerId, int $probeId): void
        {
            $stmt = $this->pdo->prepare('UPDATE players SET default_probe_id=?,updated_at=? WHERE id=?');
            $stmt->execute([$probeId, gmdate('c'), $playerId]);
        }
    4553:OK PATCH /api/probe/{probeId}/damage-warnings/{damageWarningId} marks same-SCUT owned probe damage warnings read (expected: 200, got: 200)
    4554:OK DELETE /api/probe/damage-warnings/{damageWarningId} cannot delete a warning belonging to another selected probe (expected: 404, got: 404)
    4556:OK DELETE /api/probe/{probeId}/damage-warnings/{damageWarningId} deletes an owned warning (expected: 204, got: 204)
    ✓ • 0ms

## Activity

    $ log=$(mktemp /tmp/vng-candidates-Sector-XXXXXX); echo "$log"; php tests/SectorTests.php > "$log" 2>&1; result=$?; tail -12 "$log"; exit "$result"
    /tmp/vng-candidates-Sector-wqW4KQ
    ✓ V6 expired uncertain execution only cleans up
    ✓ V6 stale worker cannot overwrite recall
    ✓ V6 recall after uncertain execution cannot complete delivery
    ✓ V6 stale intent rejected
    ✓ V6 replaced intent fences old reporter
    ✓ V6 crashed worker recovery never debits
    ✓ V6 all completed recovery obligations removed atomically
    
    ============================================================
    Tests passed: 1548
    Tests failed: 0
    ============================================================
    ✓ • 17.54s

## Activity

    $ cat > /tmp/vng-observable-queries-20261231.php <<'PHP'
        <?php
        require 'vendor/autoload.php';
        use VonNeumannGame\AppFactory;
        use VonNeumannGame\Database\SchemaInitializer;
        use VonNeumannGame\Repository\{NeumannProbeRepository,PlayerRepository,ProbeMovementRepository};
        use VonNeumannGame\Sector\SectorCoordinates;
        use VonNeumannGame\Service\MovementDurationCalculator;
        class CaptureCandidateStatement extends PDOStatement {
            public static array $candidate=[];
            public function execute(?array $params=null):bool {
                if(str_contains($this->queryString, 'candidates ON') && !str_starts_with($this->queryString,'EXPLAIN'))self::$candidate=[$this->queryString,$params];
                return parent::execute($params);
            }
        }
        foreach (['sqlite','mysql'] as $driver) {
            $db=$driver==='sqlite'?new PDO('sqlite::memory:'):(new AppFactory(getcwd()))->pdo();
            if($driver==='sqlite')(new SchemaInitializer('sqlite'))->initialize($db);
            $db->setAttribute(PDO::ATTR_STATEMENT_CLASS,[CaptureCandidateStatement::class,[]]);
            $db->beginTransaction();
            try {
                $origin = new SectorCoordinates(805122,0,0);
                $target = $origin->add(1,1,0);
                $player=(new PlayerRepository($db))->createPlayer('obs-test-'.bin2hex(random_bytes(5)),null,null,$origin);
                $repo=new NeumannProbeRepository($db);
                $moves=new ProbeMovementRepository($db);
                $traveller=$repo->createForPlayer($player->id,'Incoming',$origin);
                $resident=$repo->createForPlayer($player->id,'Resident',$target);
                $journey=$moves->create($traveller->id,$origin,$target,1,(new MovementDurationCalculator())->timeline(new DateTimeImmutable(),1),1.0);
                $check=function ($sector,$ids) use ($repo) {
                    if(array_column($repo->findObservableCandidatesBySector($sector),'id')!==$ids)throw new RuntimeException("Unexpected candidate list");
                };
                $check($origin,[$traveller->id]);
                foreach(['preparing','accelerating','cruising','decelerating'] as $phase){
                    $journey->status=$phase;
                    $moves->save($journey);
                    $check($target,[$traveller->id,$resident->id]);
                }
                [$sql,$params]=CaptureCandidateStatement::$candidate;
                $stmt=$db->prepare(($driver==='sqlite'?'EXPLAIN QUERY PLAN ':'EXPLAIN ').$sql);
                $stmt->execute($params);
                foreach($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) echo $driver,' ',$row['detail']??implode(' ',[$row['table'],$row['type'],$row['key'],$row['rows']]),PHP_EOL;
                $traveller->currentSector=$target;
                $repo->save($traveller);
                $check($target,[$traveller->id,$resident->id]);
                $traveller->currentSector=$origin;
                $repo->save($traveller);
                foreach(['cancelled','arrived','destroyed'] as $phase) {
                    $journey->status=$phase;
                    $moves->save($journey);
                    $check($target,[$resident->id]);
                }
                echo "$driver checks passed\n";
            } finally { $db->rollBack(); }
        }
        PHP
        php -l /tmp/vng-observable-queries-20261231.php
    No syntax errors detected in /tmp/vng-observable-queries-20261231.php
    ✓ • 0ms

## Activity

    $ php /tmp/vng-observable-queries-20261231.php
    PHP Fatal error:  Uncaught Error: User-supplied statement does not accept constructor arguments in /home/gnieark/Von-Neumann-Game/src/Repository/PlayerRepository.php:26
    Stack trace:
    #0 /home/gnieark/Von-Neumann-Game/src/Repository/PlayerRepository.php(26): PDO->prepare()
    #1 /tmp/vng-observable-queries-20261231.php(23): VonNeumannGame\Repository\PlayerRepository->createPlayer()
    #2 {main}
      thrown in /home/gnieark/Von-Neumann-Game/src/Repository/PlayerRepository.php on line 26
    ✗ (255) • 0ms

## Activity

    $ log=$(mktemp /tmp/vng-candidates-Api-XXXXXX); echo "$log"; php tests/ApiTests.php > "$log" 2>&1; result=$?; tail -12 "$log"; exit "$result"
    /tmp/vng-candidates-Api-yeetAM
    OK V7 API journey accepts another withdrawal after fresh inspection (expected: 202, got: 202)
    OK V7 API journey reports successful settlement (expected: 'succeeded', got: 'succeeded')
    OK V7 GET reports only delivered cargo (expected: 0.01, got: 0.01)
    OK V7 API rejects cargo removed after inventory display (expected: 422, got: 422)
    OK V7 API reports removed stock without revealing inaccessible inventory (expected: 'insufficient_resources', got: 'insufficient_resources')
    OK V7 API explains protected content exclusion (expected: 'protected_cargo', got: 'protected_cargo')
    OK V7 success and refusal expose no private activity
    
    ============================================================
    Tests passed: 5061
    Tests failed: 0
    ============================================================
    ✓ • 41.15s

## Activity

    $ sed -i 's/\[CaptureCandidateStatement::class,\[\]\]/[CaptureCandidateStatement::class]/' /tmp/vng-observable-queries-20261231.php; tail -4 /tmp/vng-candidates-Api-yeetAM; grep '^FAIL' /tmp/vng-candidates-Api-yeetAM | head; git diff --check
    ============================================================
    Tests passed: 5061
    Tests failed: 0
    ============================================================
    ✓ • 0ms

## Activity

    $ php /tmp/vng-observable-queries-20261231.php
    sqlite CO-ROUTINE candidates
    sqlite COMPOUND QUERY
    sqlite LEFT-MOST SUBQUERY
    sqlite SEARCH neumann_probes USING COVERING INDEX idx_neumann_probes_sector (sector_x=? AND sector_y=? AND sector_z=?)
    sqlite UNION USING TEMP B-TREE
    sqlite SCAN probe_movements USING INDEX idx_probe_movements_one_active_per_probe
    sqlite SCAN candidates
    sqlite SEARCH p USING INTEGER PRIMARY KEY (rowid=?)
    sqlite USE TEMP B-TREE FOR ORDER BY
    sqlite checks passed
    mysql <derived2> ALL  2
    mysql p eq_ref PRIMARY 1
    mysql neumann_probes ref idx_neumann_probes_sector 1
    mysql probe_movements range idx_probe_movements_one_active_per_probe 1
    mysql <union2,3> ALL
    mysql checks passed
    ✓ • 7ms

## Activity

    $ git status --short; git diff -- src/Repository/NeumannProbeRepository.php tests/ApiTests.php CHANGELOG.md; rg 'FAIL|^PHP (Warning|Notice|Deprecated|Fatal)' /tmp/vng-candidates-Api-yeetAM /tmp/vng-candidates-Sector-wqW4KQ | head
     M .gitignore
     M CHANGELOG.md
     M src/Repository/NeumannProbeRepository.php
     M tests/ApiTests.php
    diff --git a/CHANGELOG.md b/CHANGELOG.md
    index 2045eb6..a1de6f9 100644
    --- a/CHANGELOG.md
    +++ b/CHANGELOG.md
    @@ -2,6 +2,12 @@
    
     Toutes les modifications notables de Von Neumann Game seront documentées ici, avec une attention particulière aux changements qui peuvent impacter les frontends et les intégrations API.
    
    +## 2026-12-31
    +
    +### Fixed
    +
    +- L’observation d’un secteur recherche séparément les sondes présentes et celles en route vers ce secteur. La requête utilise les index existants pour éviter de parcourir l’historique des déplacements à chaque observation. Aucune migration nécessaire.
    +
     ## 2026-12-30
    
     ### Changed
    diff --git a/src/Repository/NeumannProbeRepository.php b/src/Repository/NeumannProbeRepository.php
    index a83212e..8895673 100644
    --- a/src/Repository/NeumannProbeRepository.php
    +++ b/src/Repository/NeumannProbeRepository.php
    @@ -160,14 +160,22 @@ final class NeumannProbeRepository
          */
         public function findObservableCandidatesBySector(SectorCoordinates $sector): array
         {
    +        // Match the generated column on MySQL and the partial index predicate on SQLite.
    +        $activeMovement = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
    +            ? 'active_probe_id IS NOT NULL'
    +            : "status IN ('preparing', 'accelerating', 'cruising', 'decelerating')";
    +
             $stmt = $this->pdo->prepare(
    -            "SELECT DISTINCT p.*
    +            "SELECT p.*
                  FROM neumann_probes p
    -             LEFT JOIN probe_movements m
    -               ON m.probe_id = p.id
    -              AND m.status IN ('preparing', 'accelerating', 'cruising', 'decelerating')
    -             WHERE (p.sector_x = :current_x AND p.sector_y = :current_y AND p.sector_z = :current_z)
    -                OR (m.target_x = :target_x AND m.target_y = :target_y AND m.target_z = :target_z)
    +             JOIN (
    +                 SELECT id FROM neumann_probes
    +                 WHERE sector_x = :current_x AND sector_y = :current_y AND sector_z = :current_z
    +                 UNION
    +                 SELECT probe_id FROM probe_movements
    +                 WHERE $activeMovement
    +                   AND target_x = :target_x AND target_y = :target_y AND target_z = :target_z
    +             ) candidates ON candidates.id = p.id
                  ORDER BY p.id ASC"
             );
             $stmt->execute([
    diff --git a/tests/ApiTests.php b/tests/ApiTests.php
    index 142384a..fa9aed7 100644
    --- a/tests/ApiTests.php
    +++ b/tests/ApiTests.php
    @@ -1684,12 +1684,34 @@ $movementConstraintMovements = new ProbeMovementRepository($movementConstraintPd
     $movementConstraintPlayer = $movementConstraintPlayers->createPlayer('movement-constraint', 'Movement Constraint', null, new SectorCoordinates(0, 0, 0));
     $movementConstraintProbe = $movementConstraintProbes->createForPlayer($movementConstraintPlayer->id, 'Constraint Probe', $movementConstraintPlayer->homeSector);
     $movementConstraintTimeline = (new MovementDurationCalculator())->timeline(new DateTimeImmutable('now', new DateTimeZone('UTC')), 1);
    -$movementConstraintMovements->create($movementConstraintProbe->id, new SectorCoordinates(0, 0, 0), new SectorCoordinates(2, 0, 0), 1, $movementConstraintTimeline, 1.0);
    +$candidateMovement = $movementConstraintMovements->create($movementConstraintProbe->id, new SectorCoordinates(0, 0, 0), new SectorCoordinates(2, 0, 0), 1, $movementConstraintTimeline, 1.0);
     $test->assertThrows(
         fn() => $movementConstraintMovements->create($movementConstraintProbe->id, new SectorCoordinates(0, 0, 0), new SectorCoordinates(0, 2, 0), 1, $movementConstraintTimeline, 1.0),
         'database rejects a second active movement for the same probe'
     );
    
    +$residentProbe = $movementConstraintProbes->createForPlayer($movementConstraintPlayer->id, 'Resident probe', $candidateMovement->target);
    +$candidateIds = static fn(SectorCoordinates $sector): array =>
    +    array_column($movementConstraintProbes->findObservableCandidatesBySector($sector), 'id');
    +$test->assertEquals([$movementConstraintProbe->id], $candidateIds($candidateMovement->origin), 'departing probe remains a candidate at its persisted location');
    +foreach (['preparing', 'accelerating', 'cruising', 'decelerating'] as $phase) {
    +    $candidateMovement->status = $phase;
    +    $movementConstraintMovements->save($candidateMovement);
    +    $test->assertEquals(
    +        [$movementConstraintProbe->id, $residentProbe->id],
    +        $candidateIds($candidateMovement->target),
    +        "destination candidates include the $phase probe and resident in id order",
    +    );
    +}
    +$test->assertEquals([], $candidateIds(new SectorCoordinates(2, 1, 1)), 'unrelated sectors have no candidates');
    +$movementConstraintProbe->currentSector = $candidateMovement->target;
    +$movementConstraintProbes->save($movementConstraintProbe);
    +$test->assertEquals([$movementConstraintProbe->id, $residentProbe->id], $candidateIds($candidateMovement->target), 'a probe matching both locations appears only once');
    +$candidateMovement->status = 'arrived';
    +$movementConstraintMovements->save($candidateMovement);
    +$movementConstraintProbe->currentSector = $candidateMovement->origin;
    +$movementConstraintProbes->save($movementConstraintProbe);
    +$test->assertEquals([$residentProbe->id], $candidateIds($candidateMovement->target), 'past arrivals do not make a probe observable after it leaves');
    
     $statsRankingDbPath = $tmp . DIRECTORY_SEPARATOR . 'stats-ranking.sqlite';
     $statsRankingFactory = new DatabaseConnectionFactory(new DatabaseConfig('sqlite', $statsRankingDbPath), $root);
    ✓ • 0ms

## Assistant

Optimisation appliquée dans `NeumannProbeRepository.php`.

- Remplacement du `LEFT JOIN` par un `UNION` utilisant les index existants.
- Plans d’exécution vérifiés sur MariaDB et SQLite.
- Tests de non-régression ajoutés et changelog mis à jour.

**Tests réussis :** 5 061 tests API et 1 548 tests moteur, aucun échec.

Aucune migration SQL ni modification du contrat API nécessaire.

**Prêt à déployer.** Je n’ai pas touché à la production.

## User

J'ai le message d'ASteria, click sur yes, "Endpoint not found" dans la webui

## Assistant

Je vais suivre le clic sur « Yes » depuis la WebUI jusqu’au routeur et vérifier dans les journaux quelle URL a renvoyé l’erreur. Je laisse votre réponse à Asteria en attente pendant le diagnostic.

## Activity

    $ git status --short --branch; rg -n 'answer|reply|expectedAnswers|messages/' public/assets/messaging.js src/Http/ApiKernel.php tests/MessageFormsUiTests.cjs tests/Support/ReliquaryApiTests.php | head -135; rg -n -i 'endpoint not found' src public | head
    ## main...origin/main
     M .gitignore
    src/Http/ApiKernel.php:226:            ApiRoute::regex('#^/api/probe/(\d+)/messages/(\d+)/reply-to-expected-answers$#', ['POST'], fn(ApiRouteContext $ctx): ApiResponse => $this->protectedProbeRoute($ctx, fn(Player $player, NeumannProbe $probe): ApiResponse => $this->probeMessageExpectedReplyResponse($player, $probe, $ctx->intParam(1), $ctx->body), $ctx->intParam(0), ['POST'])),
    src/Http/ApiKernel.php:227:            ApiRoute::regex('#^/api/probe/(\d+)/messages/(\d+)/read$#', ['PATCH'], fn(ApiRouteContext $ctx): ApiResponse => $this->protectedProbeRoute($ctx, fn(Player $player, NeumannProbe $probe): ApiResponse => $this->probeMessageReadResponse($player, $ctx->intParam(1), $probe), $ctx->intParam(0), ['PATCH'])),
    src/Http/ApiKernel.php:228:            ApiRoute::regex('#^/api/probe/messages/(\d+)/read$#', ['PATCH'], fn(ApiRouteContext $ctx): ApiResponse => $this->protectedRoute($ctx->method, ['PATCH'], $ctx->headers, fn(Player $player): ApiResponse => $this->probeMessageReadResponse($player, $ctx->intParam(0)))),
    src/Http/ApiKernel.php:294:            ApiRoute::regex('#^/api/forum/messages/(\d+)$#', ['PATCH', 'DELETE'], fn(ApiRouteContext $ctx): ApiResponse => $this->protectedRoute($ctx->method, ['PATCH', 'DELETE'], $ctx->headers, fn(Player $player): ApiResponse => $ctx->method === 'PATCH'
    src/Http/ApiKernel.php:310:            ApiRoute::path('/api/probe/messages/sent', ['GET'], fn(ApiRouteContext $ctx): ApiResponse => $this->protectedRoute($ctx->method, ['GET'], $ctx->headers, fn(Player $player): ApiResponse => $this->probeSentMessagesResponse($player, $ctx->query))),
    src/Http/ApiKernel.php:1806:    private function messageExpectedAnswers(mixed $answers, bool $explicitNull = false): array|ApiResponse
    src/Http/ApiKernel.php:1808:        $invalid = static fn(): ApiResponse => ApiResponse::error(400, 'bad_request', 'expectedAnswers must be a list of at most 10 choices with unique values (1–64 characters) and labels (1–200 characters).');
    src/Http/ApiKernel.php:1809:        if ($explicitNull || !is_array($answers) || !array_is_list($answers) || count($answers) > 10) {
    src/Http/ApiKernel.php:1813:        foreach ($answers as $answer) {
    src/Http/ApiKernel.php:1814:            if (!is_array($answer) || count($answer) !== 2 || !isset($answer['value'], $answer['label'])) {
    src/Http/ApiKernel.php:1818:                if (!is_string($answer[$key]) || trim($answer[$key]) === '' || preg_match_all('/./us', $answer[$key]) > $limit) {
    src/Http/ApiKernel.php:1822:            if (in_array($answer['value'], $values, true)) {
    src/Http/ApiKernel.php:1825:            $values[] = $answer['value'];
    src/Http/ApiKernel.php:1827:        return $answers;
    src/Http/ApiKernel.php:1838:        if ($source->expectedAnswers === []) {
    src/Http/ApiKernel.php:1839:            return ApiResponse::error(409, 'message_not_awaiting_answer', 'This message no longer expects an answer.');
    src/Http/ApiKernel.php:1842:        if (!is_array($data) || !isset($data['answer']) || !is_string($data['answer'])) {
    src/Http/ApiKernel.php:1843:            return ApiResponse::error(400, 'bad_request', 'An answer value is required.');
    src/Http/ApiKernel.php:1846:        foreach ($this->publicMessageAnswers($source) as $answer) {
    src/Http/ApiKernel.php:1847:            if ($answer['value'] === $data['answer']) { $label = $answer['label']; break; }
    src/Http/ApiKernel.php:1850:            return ApiResponse::error(422, 'invalid_message_answer', 'The answer must match an expected value.');
    src/Http/ApiKernel.php:1862:            // Planet IDs are local to a sector: never reply to a namesake elsewhere.
    src/Http/ApiKernel.php:1869:        $claim = fn() => $this->messages->replyToExpectedAnswers($source, fn(): ProbeMessage => $this->messages->createForEndpoints(
    src/Http/ApiKernel.php:1872:            $probe->currentSector, "inreplyTomessageId {$source->id}:\n{$label}",
    src/Http/ApiKernel.php:1875:            ? $this->missions->replyToReliquaryOffer($player, $source, $data['answer'], $claim)
    src/Http/ApiKernel.php:1878:            return ApiResponse::error(409, 'message_not_awaiting_answer', 'This message no longer expects an answer.');
    src/Http/ApiKernel.php:1900:        $expectedAnswers = $this->messageExpectedAnswers($data['expectedAnswers'] ?? [], array_key_exists('expectedAnswers', $data) && $data['expectedAnswers'] === null);
    src/Http/ApiKernel.php:1901:        if ($expectedAnswers instanceof ApiResponse) {
    src/Http/ApiKernel.php:1902:            return $expectedAnswers;
    src/Http/ApiKernel.php:1939:                $expectedAnswers,
    src/Http/ApiKernel.php:1961:            $expectedAnswers,
    src/Http/ApiKernel.php:3456:        $answers = $message->expectedAnswers;
    src/Http/ApiKernel.php:3457:        if ($answers !== [] && $this->language === 'fr' && $this->isReliquaryMessage($message)) {
    src/Http/ApiKernel.php:3458:            $labels = array_column(\VonNeumannGame\I18n\ReliquaryText::answers('fr'), 'label', 'value');
    src/Http/ApiKernel.php:3459:            foreach ($answers as $index => $answer) {
    src/Http/ApiKernel.php:3460:                $answers[$index]['label'] = $labels[$answer['value']] ?? $answer['label'];
    src/Http/ApiKernel.php:3463:        return $answers;
    src/Http/ApiKernel.php:3476:            'expectedAnswers' => $this->publicMessageAnswers($message),
    tests/Support/ReliquaryApiTests.php:80:    $reply = fn(int $i, int $id, string $answer) => $api->handle('POST', "/api/probe/{$ships[$i]->id}/messages/$id/reply-to-expected-answers",
    tests/Support/ReliquaryApiTests.php:81:        $headers[$i], json_encode(compact('answer')))->status;
    tests/Support/ReliquaryApiTests.php:91:    $test->assertEquals(['Oui', 'Non', 'Plus tard'], array_column($offer['expectedAnswers'], 'label'), 'localized choices');
    tests/Support/ReliquaryApiTests.php:92:    $test->assertEquals(201, $reply(0, $offer['id'], 'later'), 'report decision');
    tests/Support/ReliquaryApiTests.php:104:    $test->assertEquals(201, $reply(1, $incoming(1)[0]->id, 'decline'), 'decline delivery');
    tests/Support/ReliquaryApiTests.php:110:        $status = $reply(0, $winner, 'accept');
    tests/Support/ReliquaryApiTests.php:117:    $test->assertEquals(3, count($messages->findById($winner)->expectedAnswers), 'failed acceptance keeps the original form open');
    tests/Support/ReliquaryApiTests.php:121:    $test->assertEquals(201, $reply(0, $winner, 'accept'), 'accept delivery');
    tests/Support/ReliquaryApiTests.php:127:    $test->assertEquals(409, $reply(0, $winner, 'accept'), 'cannot launch twice');
    tests/Support/ReliquaryApiTests.php:129:    $test->assert(str_contains($other[0]->body, 'Alice') && $other[1]->expectedAnswers === [], 'concurrent offer closed and volunteer announced');
    tests/Support/ReliquaryApiTests.php:130:    $test->assertEquals(409, $reply(2, $other[1]->id, 'accept'), 'other volunteer cannot claim a closed delivery');
    tests/Support/ReliquaryApiTests.php:132:    $test->assert(str_contains($incoming(3)[0]->body, 'Alice') && $incoming(3)[0]->expectedAnswers === [], 'late visitor receives context');
    tests/MessageFormsUiTests.cjs:25:    runInNewContext(source.slice(0, end) + '\nwindow.page = {state, renderMessages, replyToExpectedAnswers, loadDeliveries, abandonDelivery};' + source.slice(end), {window, document, URLSearchParams});
    tests/MessageFormsUiTests.cjs:26:    const form = {id: 7, body: 'Question', expectedAnswers: [
    tests/MessageFormsUiTests.cjs:38:    assert.equal((p.nodes.get('messages-list').innerHTML.match(/data-message-answer-id/g) || []).length, 2);
    tests/MessageFormsUiTests.cjs:42:    assert.doesNotMatch(p.nodes.get('messages-list').innerHTML, /data-message-answer-id/);
    tests/MessageFormsUiTests.cjs:52:    const pending = p.replyToExpectedAnswers('7', 'later');
    tests/MessageFormsUiTests.cjs:54:    await p.replyToExpectedAnswers('7', 'accept');
    tests/MessageFormsUiTests.cjs:56:    assert.equal(p.calls[0].path, '/api/probe/42/messages/7/reply-to-expected-answers');
    tests/MessageFormsUiTests.cjs:57:    assert.deepEqual(JSON.parse(p.calls[0].body), {answer: 'later'});
    tests/MessageFormsUiTests.cjs:58:    complete({sourceMessage: {...p.form, expectedAnswers: []}, message: {id: 8}});
    tests/MessageFormsUiTests.cjs:60:    assert.doesNotMatch(p.nodes.get('messages-list').innerHTML, /data-message-answer-id/);
    tests/MessageFormsUiTests.cjs:68:            if (options.method === 'POST') throw Error(closed ? 'Already answered' : 'Out of range');
    tests/MessageFormsUiTests.cjs:69:            return {messages: [{...p.form, expectedAnswers: closed ? [] : p.form.expectedAnswers}]};
    tests/MessageFormsUiTests.cjs:71:        await p.replyToExpectedAnswers('7', 'accept');
    tests/MessageFormsUiTests.cjs:73:        assert.equal(html.includes('data-message-answer-id'), !closed);
    tests/MessageFormsUiTests.cjs:75:        assert.equal(p.nodes.get('message-status').textContent, closed ? 'Already answered' : 'Out of range');
    public/assets/messaging.js:56:        return normalizeMessageFolder(folder) === "sent" ? window.VNG.probeApiPath("/messages/sent") : window.VNG.probeApiPath("/messages");
    public/assets/messaging.js:293:                    + (activeFolder === "received" && Array.isArray(message.expectedAnswers)
    public/assets/messaging.js:294:                        ? message.expectedAnswers.map((answer) => (
    public/assets/messaging.js:295:                            "<button type=\"button\" data-message-answer-id=\"" + window.VNG.escapeHtml(message.id)
    public/assets/messaging.js:296:                            + "\" data-message-answer-value=\"" + window.VNG.escapeHtml(answer.value) + "\""
    public/assets/messaging.js:298:                            + window.VNG.escapeHtml(answer.label) + "</button>"
    public/assets/messaging.js:356:    async function replyToExpectedAnswers(messageId, answer) {
    public/assets/messaging.js:361:        const path = window.VNG.probeApiPath("/messages/" + encodeURIComponent(messageId) + "/reply-to-expected-answers");
    public/assets/messaging.js:368:                "body": JSON.stringify({answer}),
    public/assets/messaging.js:379:            if (response.sourceMessage.sender?.type === "planet" && answer === "accept") {
    public/assets/messaging.js:386:            // Refresh stale forms (including another tab's successful reply), then retain the error.
    public/assets/messaging.js:402:            const response = await window.VNG.apiJson(window.VNG.probeApiPath("/messages/" + encodeURIComponent(messageId) + "/read"), {
    public/assets/messaging.js:565:            const answerButton = event.target.closest("[data-message-answer-id]");
    public/assets/messaging.js:566:            if (answerButton) {
    public/assets/messaging.js:567:                replyToExpectedAnswers(answerButton.dataset.messageAnswerId, answerButton.dataset.messageAnswerValue);
    src/Http/ApiRouter.php:31:            : ApiResponse::error(404, 'not_found', 'Endpoint not found');
    src/Http/ApiRoute.php:52:            return ApiResponse::error(404, 'not_found', 'Endpoint not found');
    ✓ • 0ms

## Activity

    $ ssh -i /home/gnieark/id_tempkeylnmp -o BatchMode=yes -o ConnectTimeout=6 root@192.168.100.20 'date -Is; tail -c 9000000 /var/log/nginx/neumann-probe.access.log | awk '\''$7 ~ /reply-to-expected-answers/ {split($7,a,"?"); print $4,$6,a[1],$9}'\'' | tail -15; cd /var/www/neumann-probe.tinad.fr; sha256sum public/assets/messaging.js src/Http/ApiKernel.php'
    2026-12-31T14:47:14+01:00
    [31/Dec/2026:14:45:09 "POST /api/probe/messages/3617/reply-to-expected-answers 404
    [31/Dec/2026:14:45:33 "POST /api/probe/messages/3617/reply-to-expected-answers 404
    c6264bd55eb5983f9d68848c68907c5a9d257fc3ee9673d0dccac99477630b4d  public/assets/messaging.js
    50e0baf2d8519a19081c888e2db1d251cb8b4493001f4adcac53b2b93c6f03fe  src/Http/ApiKernel.php
    ✓ • 85ms

## Activity

    $ rg -n 'function probeApiPath|probeApiPath:|function .*ProbeId|[eE]xplicitProbe|[sS]electedProbeId' public/assets | head -118; sed -n '1,150p;265,418p;510,628p' public/assets/messaging.js; cat tests/MessageFormsUiTests.cjs; sha256sum public/assets/messaging.js src/Http/ApiKernel.php
    public/assets/sensors.js:333:        const probeId = document.body.dataset.selectedProbeId || "";
    public/assets/sensors.js:350:        const selectedProbeId = Number(document.body.dataset.selectedProbeId || "");
    public/assets/sensors.js:351:        const selected = Number.isFinite(selectedProbeId)
    public/assets/sensors.js:352:            ? distances.find((entry) => entry && Number(entry.probeId) === selectedProbeId)
    public/assets/probe.js:148:    function resolveLogbookProbeId() {
    public/assets/probe.js:149:        const selected = typeof window.VNG.selectedProbeId === "function" ? window.VNG.selectedProbeId() : "";
    public/assets/probe.js:407:    function explicitProbePatchPath(probeId) {
    public/assets/probe.js:419:        const selectedProbeId = typeof window.VNG.selectedProbeId === "function" ? window.VNG.selectedProbeId() : "";
    public/assets/probe.js:422:            : (!selectedProbeId && probe && probe.status !== "out_of_scut_range");
    public/assets/probe.js:430:    function reachableDrones(currentProbeId) {
    public/assets/probe.js:451:    function renderProbeIdentity(data) {
    public/assets/probe.js:513:        return window.VNG.apiJson(explicitProbePatchPath(probeId), {
    public/assets/probe.js:976:    function bindProbeIdentity() {
    public/assets/main.js:391:function selectedProbeId() {
    public/assets/main.js:392:    const value = document.body.dataset.selectedProbeId || "";
    public/assets/main.js:396:function probeApiPath(suffix) {
    public/assets/main.js:398:    const probeId = selectedProbeId();
    public/assets/main.js:422:    const currentProbeId = selectedProbeId() || defaultProbeId;
    public/assets/main.js:536:function syncProbeAwareNavigation(defaultProbeId) {
    public/assets/main.js:537:    const selectedId = selectedProbeId();
    public/assets/main.js:574:    if (!error || error.errorCode !== "probe_not_in_same_sector" || !selectedProbeId()) {
    public/assets/main.js:633:        const explicitProbeId = nextProbeId && String(nextProbeId) !== String(defaultProbeId) ? nextProbeId : "";
    public/assets/main.js:635:        window.location.assign(pageHrefForProbe(route.baseHref, explicitProbeId, route.coordinates));
    public/assets/main.js:870:    selectedProbeId,
    public/assets/sector-storage.js:37:    function explicitProbeApiPath(suffix) {
    public/assets/sector-storage.js:307:            const response = await window.VNG.apiJson(explicitProbeApiPath("/mannies/" + encodeURIComponent(mannyId) + endpoint), {
    public/assets/sector-storage.js:361:            const data = await window.VNG.apiJson(explicitProbeApiPath(
    public/assets/sector-storage.js:394:                window.VNG.apiJson(explicitProbeApiPath("/sector"), {"method": "GET"}),
    public/assets/sector-storage.js:395:                window.VNG.apiJson(explicitProbeApiPath("/mannies"), {"method": "GET"}),
    (function () {
        const MESSAGE_PAGE_SIZE = 50;
        const DEFAULT_REFRESH_MS = 15000;
    
        const state = {
            "currentMessageFolder": "received",
            "currentProbeId": null,
            "currentSectorProbes": [],
            "currentSectorObjects": [],
            "currentSectorScutNetworks": [],
            "scutNetworkProbes": [],
            "receivedMessages": [],
            "receivedMessagePagination": null,
            "sentMessages": [],
            "sentMessagePagination": null,
        };
    
        const pendingAnswers = new Set();
        let i18n = {};
        let refreshTimer = null;
        let loadInProgress = false;
    
        function withVng(callback) {
            if (window.VNG) {
                callback(window.VNG);
                return;
            }
    
            window.addEventListener("VNGReady", () => callback(window.VNG), {"once": true});
        }
    
        function tr(key, fallback) {
            return window.VNG.t(i18n, key, fallback);
        }
    
        function setText(id, value) {
            const node = document.getElementById(id);
            if (node) {
                node.textContent = value;
            }
        }
    
        function normalizeMessageFolder(folder) {
            return folder === "sent" ? "sent" : "received";
        }
    
        function messagesForFolder(folder) {
            return normalizeMessageFolder(folder) === "sent" ? state.sentMessages : state.receivedMessages;
        }
    
        function paginationForFolder(folder) {
            return normalizeMessageFolder(folder) === "sent" ? state.sentMessagePagination : state.receivedMessagePagination;
        }
    
        function messageEndpointForFolder(folder) {
            return normalizeMessageFolder(folder) === "sent" ? window.VNG.probeApiPath("/messages/sent") : window.VNG.probeApiPath("/messages");
        }
    
        function setMessagesForFolder(folder, messages, append) {
            if (normalizeMessageFolder(folder) === "sent") {
                state.sentMessages = append ? state.sentMessages.concat(messages) : messages;
                return;
            }
    
            state.receivedMessages = append ? state.receivedMessages.concat(messages) : messages;
        }
    
        function setPaginationForFolder(folder, pagination) {
            if (normalizeMessageFolder(folder) === "sent") {
                state.sentMessagePagination = pagination;
                return;
            }
    
            state.receivedMessagePagination = pagination;
        }
    
        function syncMessageWarning() {
            const hasUnreadMessages = state.receivedMessages.some((message) => message && message.status === "unread");
            window.VNG.setNavigationWarning("/messaging", hasUnreadMessages);
        }
    
        function sectorProbeRecipients() {
            return Array.isArray(state.currentSectorProbes)
                ? state.currentSectorProbes
                    .filter((probe) => probe && probe.id)
                    .map((probe) => ({
                        "type": "probe",
                        "id": String(probe.id),
                        "name": probe.name || tr("unknownProbe", "Unknown probe"),
                    }))
                : [];
        }
    
        function sectorPlanetRecipients() {
            const recipients = [];
            const seen = new Set();
            const visit = (object) => {
                if (!object || typeof object !== "object") {
                    return;
                }
                if (object.type === "planet" && object.id && object.intelligentLife === true && !seen.has(String(object.id))) {
                    seen.add(String(object.id));
                    recipients.push({
                        "type": "planet",
                        "id": String(object.id),
                        "name": object.displayName || object.name || tr("inhabitedPlanetRecipient", "Inhabited planet"),
                    });
                }
                ["minableTargets", "bookmarkTargets"].forEach((key) => {
                    if (Array.isArray(object[key])) {
                        object[key].forEach(visit);
                    }
                });
            };
    
            if (Array.isArray(state.currentSectorObjects)) {
                state.currentSectorObjects.forEach(visit);
            }
    
            return recipients;
        }
    
        function messageRecipients() {
            const recipients = sectorProbeRecipients().concat(sectorPlanetRecipients(), scutNetworkProbeRecipients());
            const seen = new Set();
    
            return recipients.filter((recipient) => {
                const key = recipientOptionValue(recipient);
                if (seen.has(key)) {
                    return false;
                }
                seen.add(key);
                return true;
            });
        }
    
        function recipientOptionValue(recipient) {
            return String(recipient.type || "probe") + ":" + String(recipient.id || "");
        }
    
        function scutNetworkProbeRecipients() {
            return Array.isArray(state.scutNetworkProbes)
                ? state.scutNetworkProbes
                    .filter((probe) => probe && probe.id && String(probe.id) !== String(state.currentProbeId || ""))
                    .map((probe) => ({
                        "type": "probe",
                        "id": String(probe.id),
                        "name": probe.name || tr("unknownProbe", "Unknown probe"),
                        "networkName": probe.networkName || "",
                        "source": "scut",
            }
            if (loadMore) {
                loadMore.hidden = !(pagination && pagination.hasMore);
            }
    
            list.innerHTML = messages.map((message) => {
                const counterpart = activeFolder === "sent" ? (message.recipient || {}) : (message.sender || {});
                const sector = message.sector && message.sector.relative ? message.sector.relative : null;
                const statusIsUnread = message.status === "unread";
                const isUnread = activeFolder === "received" && statusIsUnread;
                const counterpartLabel = activeFolder === "sent" ? tr("messageTo", "To") : tr("messageFrom", "From");
                const statusBadge = activeFolder === "received"
                    ? "<span class=\"probe-message-status\">" + window.VNG.escapeHtml(statusIsUnread ? tr("messageUnread", "Unread") : tr("messageRead", "Read")) + "</span>"
                    : "";
    
                return "<article class=\"probe-message " + (isUnread ? "unread" : "read") + "\">"
                    + "<div class=\"probe-message-header\">"
                        + "<div>"
                            + "<div class=\"probe-message-sender\">" + window.VNG.escapeHtml(counterpartLabel) + " : " + window.VNG.escapeHtml((counterpart.name || tr("unknownMessageSender", "Unknown sender")) + " (" + endpointTypeLabel(counterpart.type || "probe") + ")") + "</div>"
                            + "<div class=\"probe-message-meta\">"
                                + "<span>" + window.VNG.escapeHtml(formatMessageDate(message.createdAt)) + "</span>"
                                + "<span>" + window.VNG.escapeHtml(tr("messageSector", "Sector")) + " " + window.VNG.escapeHtml(window.VNG.coordinate(sector)) + "</span>"
                            + "</div>"
                        + "</div>"
                        + statusBadge
                    + "</div>"
                    + "<p class=\"probe-message-body\">" + window.VNG.escapeHtml(message.body || "") + "</p>"
                    + "<div class=\"probe-message-actions\">"
                        + (activeFolder === "received" && Array.isArray(message.expectedAnswers)
                            ? message.expectedAnswers.map((answer) => (
                                "<button type=\"button\" data-message-answer-id=\"" + window.VNG.escapeHtml(message.id)
                                + "\" data-message-answer-value=\"" + window.VNG.escapeHtml(answer.value) + "\""
                                + (pendingAnswers.has(String(message.id)) ? " disabled" : "") + ">"
                                + window.VNG.escapeHtml(answer.label) + "</button>"
                            )).join("") : "")
                        + "<button class=\"probe-message-read-button\" data-message-read-id=\"" + window.VNG.escapeHtml(message.id) + "\" type=\"button\"" + (isUnread ? "" : " hidden") + ">"
                            + window.VNG.escapeHtml(tr("markMessageRead", "Mark read"))
                        + "</button>"
                    + "</div>"
                + "</article>";
            }).join("");
    
            syncMessageWarning();
        }
    
        async function loadMessages(options) {
            const settings = {
                "folder": state.currentMessageFolder,
                "offset": 0,
                "append": false,
                "silent": false,
                ...(options || {}),
            };
            const messageFolder = normalizeMessageFolder(settings.folder);
            const query = new URLSearchParams({
                "limit": String(MESSAGE_PAGE_SIZE),
                "offset": String(settings.offset),
            });
    
            try {
                const data = await window.VNG.apiJson(messageEndpointForFolder(messageFolder) + "?" + query.toString(), {"method": "GET"});
                const messages = Array.isArray(data.messages) ? data.messages : [];
                setMessagesForFolder(messageFolder, messages, settings.append);
                setPaginationForFolder(messageFolder, data.pagination || null);
                if (messageFolder === normalizeMessageFolder(state.currentMessageFolder)) {
                    renderMessages();
                } else {
                    syncMessageWarning();
                }
                if (!settings.silent) {
                    setText("message-status", "");
                }
            } catch (error) {
                if (!settings.append) {
                    setMessagesForFolder(messageFolder, [], false);
                    setPaginationForFolder(messageFolder, null);
                    renderMessages();
                }
                setText("message-status", error.message || tr("requestDenied", "Request denied"));
            }
        }
    
        function activateMessageFolder(folder) {
            const nextFolder = normalizeMessageFolder(folder);
            state.currentMessageFolder = nextFolder;
            renderMessages();
            if (messagesForFolder(nextFolder).length === 0 && paginationForFolder(nextFolder) === null) {
                loadMessages({"folder": nextFolder, "silent": true});
            }
        }
    
        async function replyToExpectedAnswers(messageId, answer) {
            if (!messageId || pendingAnswers.has(String(messageId))) {
                return;
            }
            const probeId = state.currentProbeId;
            const path = window.VNG.probeApiPath("/messages/" + encodeURIComponent(messageId) + "/reply-to-expected-answers");
            pendingAnswers.add(String(messageId));
            renderMessages();
            setText("message-status", tr("orderSent", "Order transmitted..."));
            try {
                const response = await window.VNG.apiJson(path, {
                    "method": "POST",
                    "body": JSON.stringify({answer}),
                });
                if (state.currentProbeId !== probeId) {
                    return;
                }
                state.receivedMessages = state.receivedMessages.map((message) => (
                    String(message.id) === String(messageId) ? response.sourceMessage : message
                ));
                state.sentMessages = [];
                state.sentMessagePagination = null;
                setText("message-status", tr("messageSent", "Message transmitted."));
                if (response.sourceMessage.sender?.type === "planet" && answer === "accept") {
                    await Promise.all([loadDeliveries(), loadMessages({"folder": "received", "silent": true})]);
                }
                if (state.currentMessageFolder === "sent") {
                    await loadMessages({"folder": "sent", "silent": true});
                }
            } catch (error) {
                // Refresh stale forms (including another tab's successful reply), then retain the error.
                await loadMessages({"folder": "received", "silent": true});
                setText("message-status", error.message || tr("requestDenied", "Request denied"));
            } finally {
                pendingAnswers.delete(String(messageId));
                renderMessages();
            }
        }
    
        async function markMessageRead(messageId) {
            if (!messageId) {
                return;
            }
    
            setText("message-status", tr("orderSent", "Order transmitted..."));
            try {
                const response = await window.VNG.apiJson(window.VNG.probeApiPath("/messages/" + encodeURIComponent(messageId) + "/read"), {
                    "method": "PATCH",
                });
                const updated = response.message || null;
                if (updated) {
                    state.receivedMessages = state.receivedMessages.map((message) => (
                        String(message.id) === String(updated.id) ? updated : message
                    ));
                }
                if (normalizeMessageFolder(state.currentMessageFolder) === "received") {
                    renderMessages();
                } else {
                    syncMessageWarning();
                }
                setText("message-status", tr("messageMarkedRead", "Message marked as read."));
                window.VNG.syncNavigationWarnings();
            } catch (error) {
                    "method": "POST", "body": "{}",
                });
                button.closest("article").remove();
            } catch (error) {
                button.disabled = false;
                setText("message-status", error.message || tr("requestDenied", "Request denied"));
            }
            await loadDeliveries();
        }
    
        async function refreshMessagingPage() {
            if (loadInProgress) {
                return;
            }
            loadInProgress = true;
            if (refreshTimer !== null) {
                window.clearTimeout(refreshTimer);
                refreshTimer = null;
            }
    
            await Promise.all([
                loadCurrentSector(),
                loadDeliveries(),
                loadMessages({"folder": "received", "silent": true}),
                state.currentMessageFolder === "sent"
                    ? loadMessages({"folder": "sent", "silent": true})
                    : Promise.resolve(),
            ]);
            scheduleRefresh();
            loadInProgress = false;
        }
    
        function bindEvents() {
            document.getElementById("active-deliveries")?.addEventListener("click", event => {
                const button = event.target.closest("[data-abandon-delivery]");
                if (button) {
                    abandonDelivery(button);
                }
            });
            document.querySelector("[data-refresh=\"messages\"]")?.addEventListener("click", refreshMessagingPage);
            document.querySelectorAll("[data-message-folder]").forEach((button) => {
                button.addEventListener("click", () => {
                    activateMessageFolder(button.dataset.messageFolder || "received");
                });
            });
            document.getElementById("messages-load-more")?.addEventListener("click", () => {
                const folder = state.currentMessageFolder;
                const messageList = folder === "sent" ? state.sentMessages : state.receivedMessages;
                loadMessages({
                    folder,
                    "offset": Array.isArray(messageList) ? messageList.length : 0,
                    "append": true,
                });
            });
            document.getElementById("messages-list")?.addEventListener("click", (event) => {
                const answerButton = event.target.closest("[data-message-answer-id]");
                if (answerButton) {
                    replyToExpectedAnswers(answerButton.dataset.messageAnswerId, answerButton.dataset.messageAnswerValue);
                    return;
                }
                const button = event.target.closest("[data-message-read-id]");
                if (button) {
                    markMessageRead(button.dataset.messageReadId || "");
                }
            });
            document.getElementById("message-form")?.addEventListener("submit", async (event) => {
                event.preventDefault();
                const formNode = event.currentTarget;
                const form = new FormData(formNode);
                const recipientValue = String(form.get("recipient") || "");
                const separatorIndex = recipientValue.indexOf(":");
                const recipientType = separatorIndex >= 0 ? recipientValue.slice(0, separatorIndex) : "probe";
                const recipientId = separatorIndex >= 0 ? recipientValue.slice(separatorIndex + 1) : recipientValue;
                const bodyValue = String(form.get("body") || "").trim();
                if (!["probe", "planet"].includes(recipientType) || recipientId === "" || bodyValue === "") {
                    setText("message-status", tr("requestDenied", "Request denied"));
                    return;
                }
    
                setText("message-status", tr("orderSent", "Order transmitted..."));
                try {
                    await window.VNG.apiJson(window.VNG.probeApiPath("/messages"), {
                        "method": "POST",
                        "body": JSON.stringify({
                            "recipient": {
                                "type": recipientType,
                                "id": recipientType === "probe" ? Number.parseInt(recipientId, 10) : recipientId,
                            },
                            "body": bodyValue,
                        }),
                    });
                    formNode.reset();
                    renderMessageRecipients();
                    state.sentMessages = [];
                    state.sentMessagePagination = null;
                    setText("message-status", tr("messageSent", "Message transmitted."));
                    if (state.currentMessageFolder === "sent") {
                        await loadMessages({"folder": "sent", "silent": true});
                    }
                    window.VNG.syncNavigationWarnings();
                } catch (error) {
                    setText("message-status", error.message || tr("requestDenied", "Request denied"));
                }
            });
        }
    
        document.addEventListener("DOMContentLoaded", () => {
            if (document.body.dataset.authenticated !== "1" || !document.getElementById("messages-list")) {
                return;
            }
    
            withVng(async () => {
                i18n = await window.VNG.loadI18n();
                bindEvents();
                refreshMessagingPage();
            });
        });
    })();
    const assert = require('node:assert/strict');
    const {readFileSync} = require('node:fs');
    const {join} = require('node:path');
    const {test} = require('node:test');
    const {runInNewContext} = require('node:vm');
    
    function page() {
        const nodes = new Map(['messages-list', 'messages-empty', 'messages-load-more', 'message-status'].map(id => [id, {
            innerHTML: '', textContent: '', setAttribute() {},
        }]));
        const source = readFileSync(join(__dirname, '../public/assets/messaging.js'), 'utf8');
        const end = source.lastIndexOf('\n}');
        const calls = [];
        const escapeHtml = value => String(value).replace(/[&<>"']/g, char => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[char]));
        const window = {VNG: {
            t: (_i18n, _key, fallback) => fallback, escapeHtml,
            coordinate: () => '0,0,0', syncNavigationWarnings() {}, setNavigationWarning() {},
            probeApiPath: path => '/api/probe/42' + path,
            apiJson: async (path, options) => { calls.push({path, ...options}); return {}; },
        }};
        const document = {
            documentElement: {lang: 'fr'}, addEventListener() {}, querySelectorAll: () => [],
            getElementById: id => nodes.get(id),
        };
        runInNewContext(source.slice(0, end) + '\nwindow.page = {state, renderMessages, replyToExpectedAnswers, loadDeliveries, abandonDelivery};' + source.slice(end), {window, document, URLSearchParams});
        const form = {id: 7, body: 'Question', expectedAnswers: [
            {value: 'accept', label: '<Oui>'}, {value: 'later', label: 'Plus tard'},
        ]};
        window.page.state.currentProbeId = '42';
        window.page.state.receivedMessages = [form];
        return {...window.page, window, nodes, calls, form};
    }
    
    test('only received messages render choices, safely escaped', () => {
        const p = page();
        p.renderMessages();
        assert.match(p.nodes.get('messages-list').innerHTML, /&lt;Oui&gt;/);
        assert.equal((p.nodes.get('messages-list').innerHTML.match(/data-message-answer-id/g) || []).length, 2);
        p.state.currentMessageFolder = 'sent';
        p.state.sentMessages = [p.form];
        p.renderMessages();
        assert.doesNotMatch(p.nodes.get('messages-list').innerHTML, /data-message-answer-id/);
    });
    
    test('double click sends one request, disables all choices, and closes on success', async () => {
        const p = page();
        let complete;
        p.window.VNG.apiJson = (path, options) => {
            p.calls.push({path, ...options});
            return new Promise(resolve => { complete = resolve; });
        };
        const pending = p.replyToExpectedAnswers('7', 'later');
        assert.equal((p.nodes.get('messages-list').innerHTML.match(/ disabled/g) || []).length, 2);
        await p.replyToExpectedAnswers('7', 'accept');
        assert.equal(p.calls.length, 1);
        assert.equal(p.calls[0].path, '/api/probe/42/messages/7/reply-to-expected-answers');
        assert.deepEqual(JSON.parse(p.calls[0].body), {answer: 'later'});
        complete({sourceMessage: {...p.form, expectedAnswers: []}, message: {id: 8}});
        await pending;
        assert.doesNotMatch(p.nodes.get('messages-list').innerHTML, /data-message-answer-id/);
        assert.equal(p.nodes.get('message-status').textContent, 'Message transmitted.');
    });
    
    test('failed send preserves choices and displays error; conflict refresh removes stale choices', async () => {
        for (const closed of [false, true]) {
            const p = page();
            p.window.VNG.apiJson = async (_path, options) => {
                if (options.method === 'POST') throw Error(closed ? 'Already answered' : 'Out of range');
                return {messages: [{...p.form, expectedAnswers: closed ? [] : p.form.expectedAnswers}]};
            };
            await p.replyToExpectedAnswers('7', 'accept');
            const html = p.nodes.get('messages-list').innerHTML;
            assert.equal(html.includes('data-message-answer-id'), !closed);
            assert.doesNotMatch(html, / disabled/);
            assert.equal(p.nodes.get('message-status').textContent, closed ? 'Already answered' : 'Out of range');
        }
    });
    
    test('deliveries show only the player’s relative destination and abandonment requires confirmation', async () => {
        const p = page();
        const panel = {};
        p.nodes.set('active-deliveries', panel);
        const mission = {id: 'ms_1', type: 'first_contact.ancestral_reliquary', title: '<Reliquary>',
            metadata: {destinationSector: {relative: {x: 4, y: 0, z: -2}}}};
        p.window.VNG.coordinate = value => [value.x, value.y, value.z].join(':');
        let active = true;
        p.window.VNG.apiJson = async (path, options) => {
            p.calls.push({path, ...options});
            if (options.method === 'POST') active = false;
            return {missions: active ? [mission, {type: 'first_contact.oracle'}] : []};
        };
        await p.loadDeliveries();
        assert.match(panel.innerHTML, /&lt;Reliquary&gt;/);
        assert.match(panel.innerHTML, /4:0:-2/);
        const button = {dataset: {abandonDelivery: mission.id}, closest: () => ({remove() {}})};
        p.window.confirm = () => false;
        await p.abandonDelivery(button);
        assert.equal(p.calls.length, 1);
        p.window.confirm = () => true;
        await p.abandonDelivery(button);
        assert.equal(p.calls[1].path, '/api/probe/missions/ms_1/abandon');
        assert.equal(panel.innerHTML, '');
    });
    c6264bd55eb5983f9d68848c68907c5a9d257fc3ee9673d0dccac99477630b4d  public/assets/messaging.js
    50e0baf2d8519a19081c888e2db1d251cb8b4493001f4adcac53b2b93c6f03fe  src/Http/ApiKernel.php
    ✓ • 0ms

## Activity

    $ sed -n '3465,3518p;1830,1885p;3432,3455p' src/Http/ApiKernel.php; sed -n '389,411p' public/assets/main.js; sed -n '418,518p' public/assets/messaging.js; rg -n 'reply-to-expected-answers|messaging\.js|probeApiPath\(.*/messages/' tests docs/openapi.yaml templates src/FrontRoute | head -55; head -16 CHANGELOG.md; rg -n 'filemtime|assetsVersion' templates src/FrontRoute | head -22
        private function probeMessageExpectedReplyResponse(Player $player, NeumannProbe $probe, int $messageId, ?string $body): ApiResponse
        {
            $probe = $this->movements->refreshProbeMovementState($probe);
            $this->movements->ensureProbeOperational($probe);
            $source = $this->messages->findById($messageId);
            if ($source === null || $source->recipientType !== ProbeMessage::ENDPOINT_PROBE || $source->recipientProbeId !== $probe->id) {
                return ApiResponse::error(404, 'not_found', 'Message not found.');
            }
            if ($source->expectedAnswers === []) {
                return ApiResponse::error(409, 'message_not_awaiting_answer', 'This message no longer expects an answer.');
            }
            $data = $this->decodeJsonBody($body);
            if (!is_array($data) || !isset($data['answer']) || !is_string($data['answer'])) {
                return ApiResponse::error(400, 'bad_request', 'An answer value is required.');
            }
            $label = null;
            foreach ($this->publicMessageAnswers($source) as $answer) {
                if ($answer['value'] === $data['answer']) { $label = $answer['label']; break; }
            }
            if ($label === null) {
                return ApiResponse::error(422, 'invalid_message_answer', 'The answer must match an expected value.');
            }
            if ($source->senderType === ProbeMessage::ENDPOINT_PROBE) {
                $recipient = $this->probes->findById($source->senderProbeId);
                if ($recipient === null) {
                    return ApiResponse::error(404, 'not_found', 'Recipient probe not found.');
                }
                $recipient = $this->movements->refreshProbeMovementState($recipient);
                if (!$this->scut->canSectorsCommunicate($probe->currentSector, $recipient->currentSector)) {
                    return ApiResponse::error(422, 'probe_not_in_same_sector', 'Recipient probe must be in the same sector or inside the same SCUT network coverage.');
                }
            } elseif ($source->senderType === ProbeMessage::ENDPOINT_PLANET) {
                // Planet IDs are local to a sector: never reply to a namesake elsewhere.
                if ($probe->currentSector != $source->sector || $this->currentSectorIntelligentLifePlanet($player, $probe, $source->senderId) === null) {
                    return ApiResponse::error(422, 'invalid_message_recipient', 'Recipient planet must be an inhabited planet in the current sector.');
                }
            } else {
                return ApiResponse::error(422, 'invalid_message_recipient', 'This sender cannot receive replies.');
            }
            $claim = fn() => $this->messages->replyToExpectedAnswers($source, fn(): ProbeMessage => $this->messages->createForEndpoints(
                ProbeMessage::ENDPOINT_PROBE, (string) $probe->id, null, $probe->id,
                $source->senderType, $source->senderId, $source->senderName, $source->senderProbeId,
                $probe->currentSector, "inreplyTomessageId {$source->id}:\n{$label}",
            ));
            $result = $this->isReliquaryMessage($source)
                ? $this->missions->replyToReliquaryOffer($player, $source, $data['answer'], $claim)
                : $claim();
            if ($result === null) {
                return ApiResponse::error(409, 'message_not_awaiting_answer', 'This message no longer expects an answer.');
            }
            return new ApiResponse(201, [
                'message' => $this->probeMessageArray($player, $result[0]),
                'sourceMessage' => $this->probeMessageArray($player, $result[1]),
            ]);
        }
    
        private function publicMissionDescription(Mission $mission, array $publicMetadata): ?string
        {
            if ($mission->type !== 'first_contact.return_to_space_program') {
                return $mission->description;
            }
    
            $planetName = is_string($publicMetadata['planetName'] ?? null) ? $publicMetadata['planetName'] : 'Monde habite';
            $signal = is_string($publicMetadata['initialSignal'] ?? null) ? $publicMetadata['initialSignal'] : MissionService::FIRST_CONTACT_SIGNAL;
            $relative = is_array($publicMetadata['sector']['relative'] ?? null) ? $publicMetadata['sector']['relative'] : null;
            $sector = $relative !== null
                ? 'secteur relatif ' . (int) ($relative['x'] ?? 0) . ':' . (int) ($relative['y'] ?? 0) . ':' . (int) ($relative['z'] ?? 0)
                : 'secteur detecte';
    
            return 'Un signal bref venu de la planete ' . $planetName . ', ' . $sector . ', semble s\'adresser a votre sonde. Il contient "' . $signal . '".';
        }
    
        private function isReliquaryMessage(ProbeMessage $message): bool
        {
            return $message->senderType === ProbeMessage::ENDPOINT_PLANET
                && str_starts_with($message->senderId, \VonNeumannGame\Service\ReliquaryService::PLANET_PREFIX);
        }
    
        private function publicMessageAnswers(ProbeMessage $message): array
        {
    
        private function probeMessageArray(Player $player, ProbeMessage $message, bool $includeReadState = true): array
        {
            $payload = [
                'id' => $message->id,
                'sender' => $this->probeMessageEndpointArray($message->senderType, $message->senderId, $message->senderName, $message->senderProbeId, $message->sector),
                'recipient' => $this->probeMessageEndpointArray($message->recipientType, $message->recipientId, $message->recipientName, $message->recipientProbeId, $message->sector),
                'sector' => [
                    'relative' => (new PlayerReferenceFrame($player->homeSector))->globalToRelative($message->sector),
                ],
                'body' => $message->body,
                'expectedAnswers' => $this->publicMessageAnswers($message),
                'createdAt' => $message->createdAt,
            ];
    
            if ($this->language === 'fr' && $this->isReliquaryMessage($message)) {
                $payload['body'] = \VonNeumannGame\I18n\ReliquaryText::french($message->body);
            }
            if ($includeReadState) {
                $payload['status'] = $message->status;
                $payload['readAt'] = $message->readAt;
                $payload['updatedAt'] = $message->updatedAt;
            }
    
            return $payload;
        }
    
        /**
         * @return array<string, mixed>
         */
        private function probeLogbookPageArray(ProbeLogbookPage $page, bool $includeContent = true): array
        {
            $payload = [
                'id' => $page->id,
                'probeId' => $page->probeId,
                'title' => $page->title,
                'sortOrder' => $page->sortOrder,
                'createdAt' => $page->createdAt,
                'updatedAt' => $page->updatedAt,
            ];
    
            if ($includeContent) {
                $payload['content'] = $page->content;
            }
    
            return $payload;
        }
    
        /**
         * @param array<string, mixed> $data
         * @return array{title?: string, content?: string}|ApiResponse
         */
        private function probeLogbookPagePayload(array $data, bool $requireBoth): array|ApiResponse
        {
    }
    
    function selectedProbeId() {
        const value = document.body.dataset.selectedProbeId || "";
        return /^\d+$/.test(value) ? value : "";
    }
    
    function probeApiPath(suffix) {
        const normalizedSuffix = suffix ? (String(suffix).startsWith("/") ? String(suffix) : "/" + String(suffix)) : "";
        const probeId = selectedProbeId();
    
        return probeId
            ? "/api/probe/" + encodeURIComponent(probeId) + normalizedSuffix
            : "/api/probe" + normalizedSuffix;
    }
    
    function loadProbeList() {
        if (probeListPromise) {
            return probeListPromise;
        }
    
        probeListPromise = apiJson("/api/probes", {"method": "GET"}).catch(() => ({"defaultProbeId": null, "probes": []}));
    
            } catch (error) {
                setText("message-status", error.message || tr("requestDenied", "Request denied"));
            }
        }
    
        async function loadCurrentSector() {
            try {
                window.VNG.setProbeUnreachablePanel?.("messages-panel", false);
                const [probeData, sectorData] = await Promise.all([
                    window.VNG.apiJson(window.VNG.probeApiPath(""), {"method": "GET"}).catch(() => null),
                    window.VNG.apiJson(window.VNG.probeApiPath("/sector"), {"method": "GET"}),
                ]);
                state.currentProbeId = probeData && probeData.probe && probeData.probe.id ? String(probeData.probe.id) : null;
                state.currentSectorProbes = Array.isArray(sectorData && sectorData.sector && sectorData.sector.probes) ? sectorData.sector.probes : [];
                state.currentSectorObjects = Array.isArray(sectorData && sectorData.sector && sectorData.sector.objects) ? sectorData.sector.objects : [];
                state.currentSectorScutNetworks = Array.isArray(sectorData && sectorData.sector && sectorData.sector.scutNetworks) ? sectorData.sector.scutNetworks : [];
                state.scutNetworkProbes = await loadScutNetworkProbes(state.currentSectorScutNetworks);
            } catch (error) {
                state.currentProbeId = null;
                state.currentSectorProbes = [];
                state.currentSectorObjects = [];
                state.currentSectorScutNetworks = [];
                state.scutNetworkProbes = [];
                if (!await window.VNG.renderUnreachableProbeTelemetry(error, {"statusId": "message-status", "panelId": "messages-panel"})) {
                    window.VNG.setProbeUnreachablePanel?.("messages-panel", false);
                    setText("message-status", error.message || tr("requestDenied", "Request denied"));
                }
            }
            renderMessageRecipients();
        }
    
        async function loadScutNetworkProbes(networks) {
            if (!Array.isArray(networks) || networks.length === 0) {
                return [];
            }
    
            const networkDetails = await Promise.all(networks
                .filter((network) => network && network.id)
                .map((network) => window.VNG.apiJson(window.VNG.probeApiPath("/scut-network/" + encodeURIComponent(network.id)), {"method": "GET"})
                    .then((data) => data && data.network ? data.network : null)
                    .catch(() => null)));
    
            return networkDetails.flatMap((network) => {
                if (!network || !Array.isArray(network.probes)) {
                    return [];
                }
    
                return network.probes.map((probe) => ({
                    ...probe,
                    "networkId": network.id,
                    "networkName": network.name || "",
                }));
            });
        }
    
        function scheduleRefresh() {
            if (refreshTimer !== null) {
                window.clearTimeout(refreshTimer);
            }
            refreshTimer = window.setTimeout(refreshMessagingPage, DEFAULT_REFRESH_MS);
        }
    
        let deliveryRefresh = 0;
        async function loadDeliveries() {
            const panel = document.getElementById("active-deliveries");
            if (!panel) {
                return;
            }
            const request = ++deliveryRefresh;
            const data = await window.VNG.apiJson("/api/probe/missions", {"method": "GET"}).catch(() => null);
            if (!data || request !== deliveryRefresh) {
                return;
            }
            const escape = window.VNG.escapeHtml;
            panel.innerHTML = data.missions.filter(mission => mission.type === "first_contact.ancestral_reliquary")
                .map(mission => {
                    const sector = window.VNG.coordinate(mission.metadata.destinationSector.relative);
                    return '<article class="probe-message"><div class="probe-message-header">'
                        + '<div><strong>' + escape(mission.title) + '</strong>'
                        + '<div class="probe-message-meta">' + escape(tr("destinationSector", "Arrival sector")) + ' ' + escape(sector) + '</div></div>'
                        + '<button type="button" data-abandon-delivery="' + escape(mission.id) + '">'
                        + escape(tr("abandonDelivery", "Abandon delivery")) + '</button></div></article>';
                }).join("");
        }
    
        async function abandonDelivery(button) {
            if (button.disabled || !window.confirm(tr("confirmAbandonDelivery", "Leave this delivery?"))) {
                return;
            }
            button.disabled = true;
            try {
                await window.VNG.apiJson("/api/probe/missions/" + encodeURIComponent(button.dataset.abandonDelivery) + "/abandon", {
                    "method": "POST", "body": "{}",
                });
                button.closest("article").remove();
            } catch (error) {
                button.disabled = false;
                setText("message-status", error.message || tr("requestDenied", "Request denied"));
            }
            await loadDeliveries();
        }
    docs/openapi.yaml:1632:  /api/probe/{probeId}/messages/{messageId}/reply-to-expected-answers:
    src/FrontRoute/FrontRouteMessaging.php:39:        return '<script src="/assets/messaging.js?v=' . (defined('ASSET_VERSION') ? ASSET_VERSION : '') .'" defer></script>';
    tests/MessageFormsUiTests.cjs:11:    const source = readFileSync(join(__dirname, '../public/assets/messaging.js'), 'utf8');
    tests/MessageFormsUiTests.cjs:56:    assert.equal(p.calls[0].path, '/api/probe/42/messages/7/reply-to-expected-answers');
    tests/ApiTests.php:519:$messagingScript = file_get_contents($root . '/public/assets/messaging.js');
    tests/ApiTests.php:4529:$scutReply = $kernel->handle('POST', '/api/probe/' . $sameSectorProbe->id . '/messages/' . $scutForm->body['message']['id'] . '/reply-to-expected-answers', $multiProbeHeaders, '{"answer":"yes"}');
    tests/Support/MessageExpectedAnswersApiTests.php:19:    $path = '/api/probe/' . $stationaryNeighborProbe->id . '/messages/' . $id . '/reply-to-expected-answers';
    tests/Support/MessageExpectedAnswersApiTests.php:26:    $senderReply = $kernel->handle('POST', '/api/probe/' . $createdProbe->id . '/messages/' . $id . '/reply-to-expected-answers', $headers, '{"answer":"accept"}');
    tests/Support/MessageExpectedAnswersApiTests.php:54:        $planetReply = $kernel->handle('POST', '/api/probe/' . $createdProbe->id . '/messages/' . $planet->id . '/reply-to-expected-answers', $headers, '{"answer":"accept"}');
    tests/Support/ReliquaryApiTests.php:80:    $reply = fn(int $i, int $id, string $answer) => $api->handle('POST', "/api/probe/{$ships[$i]->id}/messages/$id/reply-to-expected-answers",
    # Changelog
    
    Toutes les modifications notables de Von Neumann Game seront documentées ici, avec une attention particulière aux changements qui peuvent impacter les frontends et les intégrations API.
    
    ## 2026-12-31
    
    ### Fixed
    
    - L’observation d’un secteur recherche séparément les sondes présentes et celles en route vers ce secteur. La requête utilise les index existants pour éviter de parcourir l’historique des déplacements à chaque observation. Aucune migration nécessaire.
    
    ## 2026-12-30
    
    ### Changed
    
    - `scripts/purge-scheduled-events.php` conserve les événements terminés ou annulés pendant 5 jours (`--retention-days`), les échecs pendant 30 jours (`--failed-retention-days`) et les effets de secteur appliqués pendant 30 jours à compter de leur application (`--sector-effects-retention-days`). Les tâches encore référencées par un Manny et les publications en attente restent protégées.
    - Après ce délai, la purge supprime les effets de secteur expirés par lots. Elle vide uniquement le JSON des créations de secteurs pour conserver la preuve de publication, et garde les descriptions de création des objets miniers nécessaires en cas de rejeu. Les instantanés ainsi purgés ne sont plus disponibles pour une restauration. Utilisez `--dry-run` pour prévisualiser séparément les suppressions et les compactages.
    ✓ • 0ms

## Activity

    $ rg -n 'function (probeMessageEndpointArray|currentSectorIntelligentLifePlanet)' src/Http/ApiKernel.php -A48; rg -n 'define\(.ASSET_VERSION|const ASSET_VERSION' public src; rg -n '\$messagingScript' tests/ApiTests.php; rg -n 'messaging|selectedProbeId' src/FrontRoute/FrontRouteMessaging.php src/FrontRoute/FrontRouteFactory.php; rg -n 'recipient_probe_id|expected_answers' src/Database/SchemaInitializer.php | head
    2345:    private function currentSectorIntelligentLifePlanet(Player $player, NeumannProbe $probe, string $planetId): ?array
    2346-    {
    2347-        $observation = $this->observations->observe($player, $probe, $probe->currentSector)->toArray();
    2348-        foreach (($observation['objects'] ?? []) as $object) {
    2349-            if (!is_array($object)) {
    2350-                continue;
    2351-            }
    2352-            $planet = $this->findIntelligentLifePlanetInObservationObject($object, $planetId);
    2353-            if ($planet !== null) {
    2354-                return $planet;
    2355-            }
    2356-        }
    2357-
    2358-        return null;
    2359-    }
    2360-
    2361-    /**
    2362-     * @param array<string, mixed> $object
    2363-     * @return array{id: string, name: ?string}|null
    2364-     */
    2365-    private function findIntelligentLifePlanetInObservationObject(array $object, string $planetId): ?array
    2366-    {
    2367-        if (($object['type'] ?? null) === ProbeMessage::ENDPOINT_PLANET && (string) ($object['id'] ?? '') === $planetId && (bool) ($object['intelligentLife'] ?? false)) {
    2368-            return [
    2369-                'id' => (string) $object['id'],
    2370-                'name' => isset($object['name']) && $object['name'] !== null ? (string) $object['name'] : null,
    2371-            ];
    2372-        }
    2373-
    2374-        foreach (['minableTargets', 'bookmarkTargets'] as $childKey) {
    2375-            foreach (($object[$childKey] ?? []) as $child) {
    2376-                if (!is_array($child)) {
    2377-                    continue;
    2378-                }
    2379-                $planet = $this->findIntelligentLifePlanetInObservationObject($child, $planetId);
    2380-                if ($planet !== null) {
    2381-                    return $planet;
    2382-                }
    2383-            }
    2384-        }
    2385-
    2386-        return null;
    2387-    }
    2388-
    2389-    private function messagePaginationParameter(array $query, string $name, int $default, int $min, ?int $max = null): int|ApiResponse
    2390-    {
    2391-        if (!array_key_exists($name, $query)) {
    2392-            return $default;
    2393-        }
    --
    3550:    private function probeMessageEndpointArray(string $type, string $id, ?string $name, ?int $probeId, SectorCoordinates $sector): array
    3551-    {
    3552-        if ($type === ProbeMessage::ENDPOINT_PROBE) {
    3553-            $probe = $probeId !== null ? $this->probes->findById($probeId) : null;
    3554-            $publicId = $probeId ?? (int) $id;
    3555-
    3556-            return [
    3557-                'type' => ProbeMessage::ENDPOINT_PROBE,
    3558-                'id' => $publicId,
    3559-                'probeId' => $publicId,
    3560-                'name' => $probe?->name ?? $name ?? 'Probe #' . $publicId,
    3561-            ];
    3562-        }
    3563-        if ($type === ProbeMessage::ENDPOINT_UNKNOWN) {
    3564-            return [
    3565-                'type' => ProbeMessage::ENDPOINT_UNKNOWN,
    3566-                'id' => $id,
    3567-                'name' => $name !== null && trim($name) !== '' ? $name : 'Unknown sender',
    3568-            ];
    3569-        }
    3570-
    3571-        return [
    3572-            'type' => ProbeMessage::ENDPOINT_PLANET,
    3573-            'id' => $id,
    3574-            'planetId' => $id,
    3575-            'name' => $this->publicPlanetName($name, $sector, 'Monde habite'),
    3576-        ];
    3577-    }
    3578-
    3579-    private function publicPlanetName(?string $name, ?SectorCoordinates $sector, string $fallback): string
    3580-    {
    3581-        if ($name !== null && trim($name) !== '' && !$this->nameContainsAbsoluteCoordinates($name, $sector)) {
    3582-            return $name;
    3583-        }
    3584-
    3585-        return $fallback;
    3586-    }
    3587-
    3588-    /**
    3589-     * @param array{x: int, y: int, z: int} $coordinates
    3590-     */
    3591-    private function coordinateLabel(array $coordinates): string
    3592-    {
    3593-        return (string) ($coordinates['x'] ?? 0)
    3594-            . ':' . (string) ($coordinates['y'] ?? 0)
    3595-            . ':' . (string) ($coordinates['z'] ?? 0);
    3596-    }
    3597-
    3598-    private function percentLabel(float $percent): string
    public/index.php:17:const ASSET_VERSION = '20261217-reliquary';
    519:$messagingScript = file_get_contents($root . '/public/assets/messaging.js');
    1362:$test->assert(is_string($messagingScript) && str_contains($messagingScript, 'probeApiPath("/scut-network/"'), 'messaging JS loads selected-probe SCUT network probe contacts');
    1363:$test->assert(is_string($messagingScript) && str_contains($messagingScript, 'String(probe.id) !== String(state.currentProbeId'), 'messaging JS excludes the current probe from SCUT network recipients');
    1364:$test->assert(is_string($messagingScript) && str_contains($messagingScript, 'scutNetworkRecipientLabel'), 'messaging JS labels SCUT network recipients');
    src/FrontRoute/FrontRouteMessaging.php:27:        return $tpl->applyTplFile($projectRoot . '/templates/messaging.html');
    src/FrontRoute/FrontRouteMessaging.php:39:        return '<script src="/assets/messaging.js?v=' . (defined('ASSET_VERSION') ? ASSET_VERSION : '') .'" defer></script>';
    src/FrontRoute/FrontRouteFactory.php:30:                $selectedProbeId = self::selectedProbeIdFromPath($routePath);
    src/FrontRoute/FrontRouteFactory.php:31:                $frontRoute->configureRequestContext($routePath, $selectedProbeId);
    src/FrontRoute/FrontRouteFactory.php:32:                self::addMenuItems($frontRoute, $availableRoutes, $route, $projectRoot, $selectedProbeId);
    src/FrontRoute/FrontRouteFactory.php:49:    private static function addMenuItems(FrontRoute $frontRoute, array $availableRoutes, ?array $activeRoute, string $projectRoot, ?int $selectedProbeId): void
    src/FrontRoute/FrontRouteFactory.php:63:                $href = $selectedProbeId !== null
    src/FrontRoute/FrontRouteFactory.php:64:                    ? self::routeHrefForProbe($route['linkUri'], $selectedProbeId)
    src/FrontRoute/FrontRouteFactory.php:89:    private static function selectedProbeIdFromPath(string $routePath): ?int
    src/FrontRoute/FrontRouteFactory.php:94:        if (preg_match('#^/(?:sensors|inventories|sector-storage|mannies|scut|messaging|alerts)/(\d+)$#', $routePath, $matches) === 1) {
    455:                recipient_probe_id INTEGER NULL,
    460:                expected_answers $expectedAnswersColumn,
    466:                FOREIGN KEY(recipient_probe_id) REFERENCES neumann_probes(id)
    468:            "CREATE INDEX IF NOT EXISTS idx_probe_messages_recipient ON probe_messages(recipient_probe_id, status, created_at)",
    ✓ • 0ms

## Activity

    $ ssh -i /home/gnieark/id_tempkeylnmp -o BatchMode=yes -o ConnectTimeout=6 root@192.168.100.20 'cd /var/www/neumann-probe.tinad.fr && runuser -u www-data -- php <<'\''VNG'\''
        <?php
        require '\''vendor/autoload.php'\'';
        $pdo=(new VonNeumannGame\AppFactory(getcwd()))->pdo();
        echo json_encode($pdo->query("SELECT m.recipient_probe_id,JSON_LENGTH(m.expected_answers) AS choices,c.decision,d.status AS delivery_status FROM probe_messages m JOIN reliquary_contacts c ON c.message_id=m.id JOIN reliquary_deliveries d ON d.id=c.delivery_id WHERE m.id=3617 AND m.recipient_probe_id=700")->fetch()),PHP_EOL;
        VNG'
    {"recipient_probe_id":700,"choices":3,"decision":"offered","delivery_status":"available"}
    ✓ • 50ms

## Assistant

Les deux clics ont envoyé une URL sans le numéro de sonde. J’ai vérifié que l’offre est toujours ouverte. Vous pouvez déjà réessayer depuis [la messagerie de la sonde 700](https://neumann-probe.net/messaging/700). Je corrige la WebUI pour qu’elle utilise toujours l’identifiant du destinataire, même depuis la messagerie par défaut.

## Activity

    $ rg '20261217-reliquary|messaging/\(' -n | head -22; sed -n '1,55p' public/index.php; rg -n 'messaging' config | head; rg -n 'ProbeMessageEndpoint:|ProbeMessageProbeEndpoint:' docs/openapi.yaml -A26
    public/index.php:17:const ASSET_VERSION = '20261217-reliquary';
    <?php
    
    declare(strict_types=1);
    
    use VonNeumannGame\AppFactory;
    use VonNeumannGame\Domain\Player;
    use VonNeumannGame\I18n\Translator;
    use VonNeumannGame\Repository\NeumannProbeRepository;
    use VonNeumannGame\FrontRoute\FrontRouteFactory;
    
    use VonNeumannGame\View\TplBlock;
    
    require_once __DIR__ . '/../vendor/autoload.php';
    
    const SESSION_COOKIE = 'vn_session';
    const LANGUAGE_COOKIE = 'vn_lang';
    const ASSET_VERSION = '20261217-reliquary';
    
    $projectRoot = dirname(__DIR__);
    $factory = new AppFactory($projectRoot);
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $path = $_SERVER['REQUEST_URI'] ?? '/';
    $routePath = (string) (parse_url($path, PHP_URL_PATH) ?: '/');
    $requestPdo = $factory->pdo();
    (new \VonNeumannGame\Repository\StorageMigrationRepository($requestPdo))->assertReady();
    
    
    // Handle API requests
    if (str_starts_with($routePath, '/api/')) {
        $apiPdo = $requestPdo;
        refreshRememberedSessionCookie($factory, $apiPdo);
        $kernel = $factory->apiKernel($apiPdo, selectedLanguage());
        $headers = function_exists('getallheaders') ? getallheaders() : [];
        $body = file_get_contents('php://input') ?: '';
        $response = $kernel->handle($method, $path, $headers, $body);
    
        http_response_code($response->status);
        foreach ($response->headers as $name => $value) {
            header($name . ': ' . $value);
        }
    
        echo json_encode($response->body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        return;
    }
    
    
    // Handle frontend routes
    function selectedLanguage(): string
    {
        if (isset($_GET['lang'])) {
            return Translator::normalize((string) $_GET['lang']);
        }
        if (isset($_COOKIE[LANGUAGE_COOKIE])) {
            return Translator::normalize((string) $_COOKIE[LANGUAGE_COOKIE]);
        }
    8516:    ProbeMessageEndpoint:
    8517-      type: object
    8518-      required: [type, id, name]
    8519-      properties:
    8520-        type:
    8521-          type: string
    8522-          enum: [probe, planet, unknown]
    8523-        id:
    8524-          oneOf:
    8525-            - type: integer
    8526-            - type: string
    8527-          description: Numeric probe id for probe endpoints, opaque planet object id for planet endpoints, or opaque sender id for unknown endpoints. Planet ids must not be interpreted as coordinates.
    8528-        probeId:
    8529-          type: integer
    8530-          description: Present when `type` is `probe`.
    8531-        planetId:
    8532-          type: string
    8533-          description: Present when `type` is `planet`.
    8534-        name:
    8535-          type: string
    8536-          description: Public endpoint label. Planet endpoint names that would reveal absolute coordinates are replaced by a public label; unknown endpoints may use a generic sender label.
    8537-    ProbeInventory:
    8538-      type: object
    8539-      required: [capacity, capacityUnit, usedCapacity, freeCapacity, items, resourceStocks, containers, externalTanks]
    8540-      properties:
    8541-        capacity:
    8542-          type: number
    ✓ • 0ms

## Activity

    file changes: Completed · 1 changes
    Update { move_path: None }: /home/gnieark/Von-Neumann-Game/tests/MessageFormsUiTests.cjs
    @@ -25,3 +25,3 @@
         runInNewContext(source.slice(0, end) + '\nwindow.page = {state, renderMessages, replyToExpectedAnswers, loadDeliveries, abandonDelivery};' + source.slice(end), {window, document, URLSearchParams});
    -    const form = {id: 7, body: 'Question', expectedAnswers: [
    +    const form = {id: 7, body: 'Question', recipient: {type: 'probe', id: 42, probeId: 42}, expectedAnswers: [
             {value: 'accept', label: '<Oui>'}, {value: 'later', label: 'Plus tard'},
    @@ -44,2 +44,25 @@
     
    +test('default inbox replies to a planet using the recipient probe before sector data arrives', async () => {
    +    const p = page();
    +    p.window.VNG.probeApiPath = path => '/api/probe' + path;
    +    p.state.currentProbeId = null;
    +    p.form.sender = {type: 'planet', name: 'Asteria'};
    +    p.nodes.set('active-deliveries', {});
    +    const answered = {...p.form, expectedAnswers: []};
    +    p.window.VNG.apiJson = async (path, options) => {
    +        p.calls.push({path, ...options});
    +        if (options.method === 'POST') {
    +            p.state.currentProbeId = '42';
    +            return {sourceMessage: answered};
    +        }
    +        return path === '/api/probe/missions' ? {missions: []} : {messages: [answered]};
    +    };
    +    await p.replyToExpectedAnswers('7', 'accept');
    +    assert.equal(p.calls[0].path, '/api/probe/42/messages/7/reply-to-expected-answers');
    +    assert.deepEqual(JSON.parse(p.calls[0].body), {answer: 'accept'});
    +    assert.ok(p.calls.some(call => call.path === '/api/probe/missions'));
    +    assert.ok(p.calls.some(call => call.path.startsWith('/api/probe/messages?')));
    +    assert.doesNotMatch(p.nodes.get('messages-list').innerHTML, /data-message-answer-id/);
    +});
    +
     test('double click sends one request, disables all choices, and closes on success', async () => {

## Activity

    $ node --test tests/MessageFormsUiTests.cjs | head -42; rg -n 'messaging' src/FrontRoute | head -18
    ✖ tests/MessageFormsUiTests.cjs (110.265441ms)
    ℹ tests 1
    ℹ suites 0
    ℹ pass 0
    ℹ fail 1
    ℹ cancelled 0
    ℹ skipped 0
    ℹ todo 0
    ℹ duration_ms 133.907384
    
    ✖ failing tests:
    
    test at tests/MessageFormsUiTests.cjs:1:1
    ✖ tests/MessageFormsUiTests.cjs (110.265441ms)
      'test failed'
    src/FrontRoute/FrontRouteMessaging.php:27:        return $tpl->applyTplFile($projectRoot . '/templates/messaging.html');
    src/FrontRoute/FrontRouteMessaging.php:39:        return '<script src="/assets/messaging.js?v=' . (defined('ASSET_VERSION') ? ASSET_VERSION : '') .'" defer></script>';
    src/FrontRoute/FrontRouteFactory.php:94:        if (preg_match('#^/(?:sensors|inventories|sector-storage|mannies|scut|messaging|alerts)/(\d+)$#', $routePath, $matches) === 1) {
    ✓ • 497ms

## Activity

    $ node tests/MessageFormsUiTests.cjs; rg -n 'messaging' public/index.php | head -12
    ✔ only received messages render choices, safely escaped (5.595554ms)
    ✖ default inbox replies to a planet using the recipient probe before sector data arrives (4.598755ms)
    ✔ double click sends one request, disables all choices, and closes on success (3.264571ms)
    ✔ failed send preserves choices and displays error; conflict refresh removes stale choices (4.040354ms)
    ✔ deliveries show only the player’s relative destination and abandonment requires confirmation (3.577267ms)
    ℹ tests 5
    ℹ suites 0
    ℹ pass 4
    ℹ fail 1
    ℹ cancelled 0
    ℹ skipped 0
    ℹ todo 0
    ℹ duration_ms 37.858215
    
    ✖ failing tests:
    
    test at tests/MessageFormsUiTests.cjs:45:1
    ✖ default inbox replies to a planet using the recipient probe before sector data arrives (4.598755ms)
      AssertionError [ERR_ASSERTION]: Expected values to be strictly equal:
      + actual - expected
    
      + '/api/probe/messages/7/reply-to-expected-answers'
      - '/api/probe/42/messages/7/reply-to-expected-answers'
    
          at TestContext.<anonymous> (/home/gnieark/Von-Neumann-Game/tests/MessageFormsUiTests.cjs:61:12)
          at async Test.run (node:internal/test_runner/test:1313:7)
          at async Test.processPendingSubtests (node:internal/test_runner/test:897:7) {
        generatedMessage: true,
        code: 'ERR_ASSERTION',
        actual: '/api/probe/messages/7/reply-to-expected-answers',
        expected: '/api/probe/42/messages/7/reply-to-expected-answers',
        operator: 'strictEqual',
        diff: 'simple'
      }
    282:        'uriPattern' => '#^/messaging(?:/\d+)?$#',
    283:        'linkUri' => '/messaging',
    ✓ • 11ms

## Activity

    file changes: Completed · 3 changes
    Update { move_path: None }: /home/gnieark/Von-Neumann-Game/CHANGELOG.md
    @@ -8,2 +8,3 @@
     
    +- Dans la messagerie de la sonde par défaut, les boutons de réponse utilisent désormais l’identifiant de la sonde destinataire. Vous pouvez répondre à Asteria dès l’affichage du message, même si le secteur est encore en cours de chargement.
     - L’observation d’un secteur recherche séparément les sondes présentes et celles en route vers ce secteur. La requête utilise les index existants pour éviter de parcourir l’historique des déplacements à chaque observation. Aucune migration nécessaire.
    Update { move_path: None }: /home/gnieark/Von-Neumann-Game/public/assets/messaging.js
    @@ -359,4 +359,11 @@
             }
    -        const probeId = state.currentProbeId;
    -        const path = window.VNG.probeApiPath("/messages/" + encodeURIComponent(messageId) + "/reply-to-expected-answers");
    +        // Replies require an explicit probe even when the default inbox loads before the sector.
    +        const source = state.receivedMessages.find(message => String(message.id) === String(messageId));
    +        const probeId = source?.recipient?.probeId;
    +        if (!probeId) {
    +            setText("message-status", tr("requestDenied", "Request denied"));
    +            return;
    +        }
    +        const path = "/api/probe/" + encodeURIComponent(probeId)
    +            + "/messages/" + encodeURIComponent(messageId) + "/reply-to-expected-answers";
             pendingAnswers.add(String(messageId));
    @@ -369,3 +376,3 @@
                 });
    -            if (state.currentProbeId !== probeId) {
    +            if (state.currentProbeId && state.currentProbeId !== String(probeId)) {
                     return;
    Update { move_path: None }: /home/gnieark/Von-Neumann-Game/public/index.php
    @@ -16,3 +16,3 @@
     const LANGUAGE_COOKIE = 'vn_lang';
    -const ASSET_VERSION = '20261217-reliquary';
    +const ASSET_VERSION = '20261231-message-replies';
     

## Activity

    $ rg -n 'function apiJson\(' public/assets/main.js -A58; git diff --stat; tail -4 /tmp/vng-message-replies-yqQAmu; rg -n 'recipient.*probeId|recipient.*\[.id.\]' tests/ApiTests.php | head -15; rg -n '(probeId|probe\.id)' src/FrontRoute/FrontRoute.php | head -20
    110:async function apiJson(path, options) {
    111-    const token = sessionToken();
    112-    const response = await fetch(path, {
    113-        ...options,
    114-        headers: {
    115-            "Authorization": token ? "Bearer " + token : "",
    116-            "Content-Type": "application/json",
    117-            ...(options && options.headers ? options.headers : {}),
    118-        },
    119-    });
    120-    const text = await response.text();
    121-    const data = text ? JSON.parse(text) : null;
    122-    if (response.status === 401) {
    123-        await reloadIfSessionExpired();
    124-    }
    125-    if (!response.ok) {
    126-        const message = data && data.error && data.error.message
    127-            ? data.error.message
    128-            : labels().requestDenied;
    129-        const error = new Error(message);
    130-        if (data && data.error) {
    131-            error.errorCode = data.error.code || "";
    132-            error.details = data.error.details || {};
    133-            error.responseBody = data;
    134-        }
    135-        throw error;
    136-    }
    137-
    138-    return data;
    139-}
    140-
    141-function escapeHtml(value) {
    142-    return String(value ?? "")
    143-        .replaceAll("&", "&amp;")
    144-        .replaceAll("<", "&lt;")
    145-        .replaceAll(">", "&gt;")
    146-        .replaceAll("\"", "&quot;")
    147-        .replaceAll("'", "&#039;");
    148-}
    149-
    150-let i18nPromise = null;
    151-let navigationWarningTimer = null;
    152-const sectorAlertAcknowledgementsStorageKey = "vng:sector-alert-acknowledgements:v1";
    153-let probeListPromise = null;
    154-
    155-function loadI18n() {
    156-    if (window.VNG_I18N && typeof window.VNG_I18N === "object") {
    157-        return Promise.resolve(window.VNG_I18N);
    158-    }
    159-    if (i18nPromise) {
    160-        return i18nPromise;
    161-    }
    162-
    163-    const preload = document.querySelector("link[rel=\"preload\"][as=\"fetch\"]");
    164-    const url = preload?.getAttribute("href") || "/i18n?lang=" + encodeURIComponent(document.documentElement.lang || "en");
    165-    i18nPromise = fetch(url, {"headers": {"Accept": "application/json"}})
    166-        .then((response) => response.ok ? response.json() : {})
    167-        .then((messages) => {
    168-            window.VNG_I18N = messages && typeof messages === "object" ? messages : {};
     .gitignore                    |  7 +++++++
     CHANGELOG.md                  |  1 +
     public/assets/messaging.js    | 13 ++++++++++---
     public/index.php              |  2 +-
     tests/MessageFormsUiTests.cjs | 25 ++++++++++++++++++++++++-
     5 files changed, 43 insertions(+), 5 deletions(-)
    OK add-inventory-item CLI creates the paired storage container for additional containers
    OK add-inventory-item CLI exits successfully for Mannys (expected: 0, got: 0)
    OK add-inventory-item CLI creates real Manny entities (expected: 5, got: 5)
    OK add-inventory-item CLI places created Mannys in storage
    4605:$test->assertEquals($blueprintRecipientProbe->id, $blueprintShare->body['recipientProbe']['id'] ?? null, 'blueprint share response identifies the recipient probe');
    4617:$test->assertEquals($primaryProbe->id, $recipientBlueprintAlert['blueprintShare']['senderProbe']['id'] ?? null, 'blueprint share alert identifies the sender probe');
    9760:    $test->assertEquals($stationaryNeighborProbe->id, $sentMessage->body['message']['recipient']['probeId'] ?? null, 'sent probe message exposes recipient probe id');
    180:    private function selectedProbeResponse(string $bearer, int $probeId): ApiResponse
    186:        return $factory->apiKernel($pdo)->handle('GET', '/api/probe/' . $probeId, ['Authorization' => $bearer]);
    ✓ • 0ms

## Activity

    $ sed -n '55,156p' src/FrontRoute/FrontRoute.php; sed -n '528,573p' public/assets/main.js; git diff -- public/assets/messaging.js tests/MessageFormsUiTests.cjs; tail -4 /tmp/vng-message-replies-yqQAmu
                }
                if ($probeCheck->status === 401) {
                    http_response_code(401);
                    header('Content-Type: text/plain; charset=utf-8');
                    echo 'Unauthorized';
                    return;
                }
            }
    
            if(isset($this->displayOnMainPage) && $this->displayOnMainPage === false){
                // Si la route n'est pas censée être affichée sur la page principale, on l'affiche seule
                echo $this->getContent($method, $routePath, $bearer, $language);
            }
            else{
                echo $this->renderMainPage(
                    $this->getContent($method, $routePath, $bearer, $language),
                    $bearer,
                    $language
                );
    
            }
    
        }
    
        public function getPageTitle(?string $bearer, string $language): string
        {
            return "";
        }
    
        public function getMetaDescription(?string $bearer, string $language): string
        {
            return "";
        }
    
        protected function addLanguageOptions(TplBlock $tpl, Translator $translator): void
        {
            foreach (Translator::supportedLanguages() as $availableLanguage) {
                $labelKey = match ($availableLanguage) {
                    'fr' => 'languageFrench',
                    'en' => 'languageEnglish',
                    default => 'languageLabel',
                };
    
                $tpl->addSubBlock((new TplBlock('languageoptions'))->addVars([
                    'value' => self::e($availableLanguage),
                    'selected' => $translator->language() === $availableLanguage ? 'selected' : '',
                    'name' => self::e($translator->get($labelKey)),
                ]));
            }
        }
    
        protected static function e(string $value): string
        {
            return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }
    
        protected function renderMainPage(string $content, ?string $bearer, string $language): string
        {
            $projectRoot = dirname(__DIR__, 2);
            $translator = new Translator(Translator::normalize($language));
            $assetVersion = defined('ASSET_VERSION') ? ASSET_VERSION : '';
    
            $tpl = new TplBlock("");
            $tpl->addVars([
                "pageTitle" => $this->getPageTitle($bearer, $language),
                "metaDescription" => $this->getMetaDescription($bearer, $language),
                "language" => $translator->language(),
                "assetVersion" => $assetVersion,
                "authenticated" => is_null($bearer) ? '0' : '1',
                "selectedProbeId" => $this->selectedProbeId !== null ? (string) $this->selectedProbeId : '',
                "i18nUrl" => "/i18n?lang=" . rawurlencode($translator->language()) . ($assetVersion !== '' ? '&v=' . rawurlencode($assetVersion) : ''),
                "languageFormAction" => self::e((string) (parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/')),
                "customJs" => $this->getCustomJs(),
                "customCss" => $this->getCustomCss(),
                "mainContent" => "",
                "tutorialProbeName" => self::e('N°8421'),
            ]);
            $tpl->addPrefixedVars('t', $translator->allEscaped());
            $this->addLanguageOptions($tpl, $translator);
    
            foreach($this->footerMenuItems as $menuLinkItem){
                $tpl->addSubBlock((new TplBlock('footerlinks'))->addVars([
                    'title' => self::e($menuLinkItem->getTitle()),
                    'href' => self::e($menuLinkItem->getHref()),
                    'class' => $menuLinkItem->isExternal() ? 'footer-link footer-link-external' : 'footer-link',
                    'external' => $menuLinkItem->isExternal() ? ' rel="noopener noreferrer" target="_blank"' : '',
                ]));
            }
    
            if(is_null($bearer)){
                //user deconnecté
                $tpl->addSubBlock((new TplBlock('anonymousUserContent'))->addVars([
                    'mainContent' => $content,
                ]));
            }else{
                //user connecté, on affiche la console, le content ira dedans
                $tplauthenticatedUserContent = new TplBlock('authenticatedUserContent');
                $tplauthenticatedUserContent->addVars([
                    'mainContent' => $content,
                    'selectedProbeId' => $this->selectedProbeId !== null ? self::e((string) $this->selectedProbeId) : '',
                ]);
    
        const basePath = probeId ? routeHrefForProbe(baseHref, probeId) : (baseHref || "/");
        const suffix = Array.isArray(coordinates) && coordinates.length === 3
            ? "/" + coordinates.map((part) => encodeURIComponent(String(part))).join("/")
            : "";
    
        return (basePath.replace(/\/$/, "") + suffix) || "/";
    }
    
    function syncProbeAwareNavigation(defaultProbeId) {
        const selectedId = selectedProbeId();
        const nonDefaultProbeId = selectedId && String(selectedId) !== String(defaultProbeId || "") ? selectedId : "";
    
        document.querySelectorAll(".nav-panel a.panel-tab").forEach((node) => {
            const baseHref = routeBaseHref(node.dataset.navLink || node.getAttribute("href") || "/");
            node.dataset.navLink = baseHref;
            node.setAttribute("href", nonDefaultProbeId ? routeHrefForProbe(baseHref, nonDefaultProbeId) : baseHref);
        });
    }
    
    function probeUnreachableText(messages) {
        return t(
            messages,
            "probeOutOfScutRangeExplanation",
            "This probe is unreachable. It is too far away and outside the area covered by SCUT. Only its estimated coordinates are available."
        );
    }
    
    function setProbeUnreachablePanel(panelId, active) {
        const panel = panelId ? document.getElementById(panelId) : null;
        if (!panel) {
            return;
        }
    
        panel.classList.toggle("probe-unreachable-panel", Boolean(active));
        if (!active) {
            panel.querySelectorAll("[data-unreachable-status=\"1\"]").forEach((node) => {
                if (node.dataset.unreachableAddedSectorContext === "1") {
                    node.classList.remove("sector-context");
                }
                delete node.dataset.unreachableStatus;
                delete node.dataset.unreachableAddedSectorContext;
            });
        }
    }
    
    async function renderUnreachableProbeTelemetry(error, options) {
    diff --git a/public/assets/messaging.js b/public/assets/messaging.js
    index 6e059dc..5fdc43d 100644
    --- a/public/assets/messaging.js
    +++ b/public/assets/messaging.js
    @@ -357,8 +357,15 @@
             if (!messageId || pendingAnswers.has(String(messageId))) {
                 return;
             }
    -        const probeId = state.currentProbeId;
    -        const path = window.VNG.probeApiPath("/messages/" + encodeURIComponent(messageId) + "/reply-to-expected-answers");
    +        // Replies require an explicit probe even when the default inbox loads before the sector.
    +        const source = state.receivedMessages.find(message => String(message.id) === String(messageId));
    +        const probeId = source?.recipient?.probeId;
    +        if (!probeId) {
    +            setText("message-status", tr("requestDenied", "Request denied"));
    +            return;
    +        }
    +        const path = "/api/probe/" + encodeURIComponent(probeId)
    +            + "/messages/" + encodeURIComponent(messageId) + "/reply-to-expected-answers";
             pendingAnswers.add(String(messageId));
             renderMessages();
             setText("message-status", tr("orderSent", "Order transmitted..."));
    @@ -367,7 +374,7 @@
                     "method": "POST",
                     "body": JSON.stringify({answer}),
                 });
    -            if (state.currentProbeId !== probeId) {
    +            if (state.currentProbeId && state.currentProbeId !== String(probeId)) {
                     return;
                 }
                 state.receivedMessages = state.receivedMessages.map((message) => (
    diff --git a/tests/MessageFormsUiTests.cjs b/tests/MessageFormsUiTests.cjs
    index 59d4973..fea35e5 100644
    --- a/tests/MessageFormsUiTests.cjs
    +++ b/tests/MessageFormsUiTests.cjs
    @@ -23,7 +23,7 @@ function page() {
             getElementById: id => nodes.get(id),
         };
         runInNewContext(source.slice(0, end) + '\nwindow.page = {state, renderMessages, replyToExpectedAnswers, loadDeliveries, abandonDelivery};' + source.slice(end), {window, document, URLSearchParams});
    -    const form = {id: 7, body: 'Question', expectedAnswers: [
    +    const form = {id: 7, body: 'Question', recipient: {type: 'probe', id: 42, probeId: 42}, expectedAnswers: [
             {value: 'accept', label: '<Oui>'}, {value: 'later', label: 'Plus tard'},
         ]};
         window.page.state.currentProbeId = '42';
    @@ -42,6 +42,29 @@ test('only received messages render choices, safely escaped', () => {
         assert.doesNotMatch(p.nodes.get('messages-list').innerHTML, /data-message-answer-id/);
     });
    
    +test('default inbox replies to a planet using the recipient probe before sector data arrives', async () => {
    +    const p = page();
    +    p.window.VNG.probeApiPath = path => '/api/probe' + path;
    +    p.state.currentProbeId = null;
    +    p.form.sender = {type: 'planet', name: 'Asteria'};
    +    p.nodes.set('active-deliveries', {});
    +    const answered = {...p.form, expectedAnswers: []};
    +    p.window.VNG.apiJson = async (path, options) => {
    +        p.calls.push({path, ...options});
    +        if (options.method === 'POST') {
    +            p.state.currentProbeId = '42';
    +            return {sourceMessage: answered};
    +        }
    +        return path === '/api/probe/missions' ? {missions: []} : {messages: [answered]};
    +    };
    +    await p.replyToExpectedAnswers('7', 'accept');
    +    assert.equal(p.calls[0].path, '/api/probe/42/messages/7/reply-to-expected-answers');
    +    assert.deepEqual(JSON.parse(p.calls[0].body), {answer: 'accept'});
    +    assert.ok(p.calls.some(call => call.path === '/api/probe/missions'));
    +    assert.ok(p.calls.some(call => call.path.startsWith('/api/probe/messages?')));
    +    assert.doesNotMatch(p.nodes.get('messages-list').innerHTML, /data-message-answer-id/);
    +});
    +
     test('double click sends one request, disables all choices, and closes on success', async () => {
         const p = page();
         let complete;
    OK SCUT network endpoint exposes the network id (expected: 3, got: 3)
    OK SCUT network endpoint exposes relay count (expected: 1, got: 1)
    OK SCUT network endpoint lists probes in covered sectors
    OK SCUT covered probes are resolved directly from relational coverage
    ✓ • 0ms

## Activity

    $ tail -4 /tmp/vng-message-replies-yqQAmu; rg 'FAIL|^PHP (Warning|Notice|Deprecated|Fatal)|accept delivery' /tmp/vng-message-replies-yqQAmu | head; git diff --check
    {"metric":"scheduler_mining","outcome":"success","task_type":"mining","crafting_run_id":null,"duration_ms":3.002,"event_id":3467,"manny":"mny_6fc2e6ae4be1ab9966e76a90","object_id":"delivery-range-container-rock","recovered_conflicts":0,"completed":true,"admission_ms":0.153,"transaction_ms":2.409}
    OK container delivery completes during carrier transit (expected: 0.04, got: 0.04)
    OK container miner cannot dock with an in-transit carrier still reporting origin coordinates (expected: 'sector', got: 'sector')
    OK container miner finishes work during carrier transit (expected: NULL, got: NULL)
    ✓ • 0ms

## Assistant

Le nouveau test reproduisait exactement l’URL en erreur avant la correction. Les cinq tests de messagerie passent maintenant, y compris le cas où le message s’affiche avant les données du secteur. J’ai aussi mis à jour la version des fichiers WebUI pour que le navigateur recharge le script après déploiement.

## Activity

    $ node --test tests/MessageFormsUiTests.cjs; node tests/MessageFormsUiTests.cjs; php -l public/index.php; git diff --check; git status --short; log=$(mktemp /tmp/vng-message-replies-XXXXXX); echo "$log"; php tests/ApiTests.php > "$log" 2>&1; result=$?; tail -10 "$log"; exit "$result"
    ✔ tests/MessageFormsUiTests.cjs (71.368864ms)
    ℹ tests 1
    ℹ suites 0
    ℹ pass 1
    ℹ fail 0
    ℹ cancelled 0
    ℹ skipped 0
    ℹ todo 0
    ℹ duration_ms 79.893366
    ✔ only received messages render choices, safely escaped (4.223544ms)
    ✔ default inbox replies to a planet using the recipient probe before sector data arrives (5.014176ms)
    ✔ double click sends one request, disables all choices, and closes on success (3.088692ms)
    ✔ failed send preserves choices and displays error; conflict refresh removes stale choices (3.321314ms)
    ✔ deliveries show only the player’s relative destination and abandonment requires confirmation (2.143707ms)
    ℹ tests 5
    ℹ suites 0
    ℹ pass 5
    ℹ fail 0
    ℹ cancelled 0
    ℹ skipped 0
    ℹ todo 0
    ℹ duration_ms 26.962178
    No syntax errors detected in public/index.php
     M .gitignore
     M CHANGELOG.md
     M public/assets/messaging.js
     M public/index.php
     M tests/MessageFormsUiTests.cjs
    /tmp/vng-message-replies-yqQAmu
    OK V7 GET reports only delivered cargo (expected: 0.01, got: 0.01)
    OK V7 API rejects cargo removed after inventory display (expected: 422, got: 422)
    OK V7 API reports removed stock without revealing inaccessible inventory (expected: 'insufficient_resources', got: 'insufficient_resources')
    OK V7 API explains protected content exclusion (expected: 'protected_cargo', got: 'protected_cargo')
    OK V7 success and refusal expose no private activity
    
    ============================================================
    Tests passed: 5061
    Tests failed: 0
    ============================================================
    ✓ • 35.84s

## Assistant

Bug identifié et corrigé. La WebUI oubliait l’identifiant de la sonde dans l’URL de réponse lorsque vous utilisiez la sonde par défaut.

**Votre mission est toujours disponible**, les deux tentatives n’ont rien modifié.

Vous pouvez déjà répondre depuis [la messagerie explicite de la sonde 700](https://neumann-probe.net/messaging/700).

Les 5 tests de messagerie et les 5 061 tests API passent. Le correctif est prêt à déployer, sans migration.

## User

Du coup, c'est ok pour le moment. tu peux activer le danger sur la prod.

## Assistant

Je vais vérifier la configuration de production et l’état des livraisons en cours, puis activer le danger du Reliquaire et contrôler que les deux services le prennent en compte.

## Activity

    $ cat scripts/one-shot-scripts/migrate-reliquary-transport.php; cat src/Repository/TransportRepository.php | head -128; cat scripts/others-intervention-worker.php | head -135; rg -n 'function gameplayConfig' src/AppFactory.php -A20; head -50 docs/reliquary-transport.md
    <?php
    declare(strict_types=1);
    
    use VonNeumannGame\AppFactory;
    use VonNeumannGame\Database\{SchemaInitializer, StorageTransaction};
    use VonNeumannGame\Repository\{DispatchRepository, PlayerRepository, TransportRepository};
    use VonNeumannGame\Sector\SectorCoordinates;
    
    require dirname(__DIR__,2).'/vendor/autoload.php';
    
    $options = getopt('', ['database-config:', 'apply', 'dry-run','init-owner','activate','help']);
    if (isset($options['help']) || isset($options['apply'],$options['dry-run'])) {
        echo "Usage: php scripts/one-shot-scripts/migrate-reliquary-transport.php [--database-config=PATH] [--dry-run | --apply] [--init-owner] [--activate]\n";
        exit(isset($options['help']) ? 0 : 2);
    }
    $factory = new AppFactory(dirname(__DIR__,2));
    $pdo = $factory->pdo($options['database-config'] ?? null);
    $schema = new SchemaInitializer($pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
    $statements = $schema->transportStatements();
    if (!isset($options['apply'])) {
        echo "Simulation. ".count($statements)." tables, neutralisation des descriptions existantes et historique des dissolutions.\n";
        if (isset($options['init-owner'])) { echo "Initialisation du compte others_missions.\n"; }
        if (isset($options['activate'])) { echo "Démarrage du suivi des porteurs actuels.\n"; }
        exit;
    }
    foreach ($statements as $sql) { $pdo->exec($sql); }
    (new StorageTransaction($pdo))->run(function () use ($pdo,$options) {
        $pdo->exec("UPDATE probe_missions SET description='Transportez le Reliquaire ancestral jusqu’à la planète sœur.'
            WHERE type='first_contact.ancestral_reliquary' AND description='Transportez le Reliquaire ancestral jusqu’à la planète sœur. Les Others semblent s’intéresser à cet objet.'");
        $pdo->exec("INSERT INTO others_gone_fleets(public_id,player_id,gone_at)
            SELECT f.public_id,f.player_id,".time()." FROM others_fleets f WHERE f.status='dissolved'
            AND NOT EXISTS (SELECT 1 FROM others_gone_fleets g WHERE g.public_id=f.public_id)");
        if (isset($options['init-owner']) && !(new DispatchRepository($pdo))->owner()) {
            $players = new PlayerRepository($pdo);
            $username = '__others_missions__';
            if ($players->existsByUsername($username)) { throw new RuntimeException('System name already in use.'); }
            $origin = new SectorCoordinates(2*random_int(1,100000),2*random_int(1,100000),2*random_int(1,100000));
            $player = $players->createPlayer($username,null,null,$origin);
            $players->setOthersControl($player->id,true);
            $pdo->prepare("INSERT INTO system_accounts(role_name,player_id) VALUES('others_missions',?)")->execute([$player->id]);
        }
        if (isset($options['activate'])) {
            $count = (new TransportRepository($pdo))->activate(time());
            echo "$count livraison(s) en soute.\n";
        }
    });
    echo "Migration du transport terminée.\n";
    <?php
    
    declare(strict_types=1);
    
    namespace VonNeumannGame\Repository;
    
    use PDO;
    use VonNeumannGame\Database\StorageTransaction;
    use VonNeumannGame\Domain\ScheduledEvent;
    use VonNeumannGame\Sector\{SectorCoordinates, SectorService};
    
    /** All changes of custody and risk decisions serialize on the delivery. */
    final class TransportRepository
    {
        private readonly string $lock;
    
        public function __construct(private readonly PDO $pdo)
        {
            $this->lock = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
        }
    
        private function query(string $sql, array $params = []): \PDOStatement
        {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
            return $stmt;
        }
    
        public static function sector(array $row): SectorCoordinates
        {
            return new SectorCoordinates((int)$row['sector_x'], (int)$row['sector_y'], (int)$row['sector_z']);
        }
    
        private function schedule(int $stay, int $revision, int $milestone, int $at): void
        {
            (new ScheduledEventRepository($this->pdo))->schedule('reliquary.transport_risk', 'transport_stay', $stay,
                gmdate('c', $at), compact('revision', 'milestone'));
        }
    
        public function custody(int $id, ?int $probeId, int $now, bool $close = false): void
        {
            $stay = $this->query('SELECT * FROM reliquary_transport_stays WHERE current_delivery=?'.$this->lock, [$id])->fetch();
            $probe = $probeId ? $this->query('SELECT * FROM neumann_probes WHERE id=?', [$probeId])->fetch() : null;
            if ($stay) {
                $changed = $probe && self::sector($probe)->toArray() !== self::sector($stay)->toArray();
                if ($close || $changed || !$probe) {
                    $elapsed = $stay['started_at'] === null ? 0 : max(0, $now - (int)$stay['started_at']);
                    $this->query('UPDATE reliquary_transport_stays SET elapsed=elapsed+?,started_at=NULL,probe_id=NULL,
                        current_delivery=?,revision=revision+1 WHERE id=?', [$elapsed, ($close || $changed) ? null : $id, $stay['id']]);
                    $stay = null;
                }
            }
            if (!$probe || $close) { return; }
            $sector = self::sector($probe);
            if ((new ReliquaryRepository($this->pdo))->destination($id)->toArray() === $sector->toArray()) { return; }
            if (!$stay) {
                $this->query('INSERT INTO reliquary_transport_stays(delivery_id,current_delivery,sector_x,sector_y,sector_z,probe_id,started_at,seed)
                    VALUES(?,?,?,?,?,?,?,?)', [$id,$id,...array_values($sector->toArray()),$probeId,$now,bin2hex(random_bytes(32))]);
                $this->schedule((int)$this->pdo->lastInsertId(), 1, 1, $now);
            } elseif ((int)$stay['probe_id'] !== $probeId) {
                $this->query('UPDATE reliquary_transport_stays SET probe_id=?,started_at=COALESCE(started_at,?),revision=revision+1 WHERE id=?',
                    [$probeId,$now,$stay['id']]);
                if (!$stay['engaged'] && $stay['milestone'] < 3) {
                    $this->schedule((int)$stay['id'], $stay['revision'] + 1, $stay['milestone'] + 1, $now);
                }
            }
        }
    
        public function movedContainer(string $containerId, SectorCoordinates $sector): void
        {
            $rows = $this->query("SELECT s.* FROM detached_storage_container_items i JOIN reliquary_deliveries d ON i.uid=d.item_uid
                JOIN reliquary_transport_stays s ON s.current_delivery=d.id WHERE i.container_object_id=? AND i.type='ancestral_reliquary'
                AND d.status='active'".$this->lock, [$containerId])->fetchAll();
            foreach ($rows as $stay) {
                if (self::sector($stay)->toArray() !== $sector->toArray()) {
                    $this->custody((int)$stay['delivery_id'],null,time(),true);
                }
            }
        }
    
        public function movement(int $probeId, int $at, bool $arrival): void
        {
            $rows = $this->query("SELECT d.id FROM reliquary_deliveries d JOIN probe_items i ON i.uid=d.item_uid
                WHERE i.probe_id=? AND d.status='active' ORDER BY d.id".$this->lock, [$probeId])->fetchAll();
            foreach ($rows as $row) {
                $this->custody((int)$row['id'], $arrival ? $probeId : null, $at, !$arrival);
            }
        }
    
        public function activate(int $now): int
        {
            return (new StorageTransaction($this->pdo))->run(function () use ($now) {
                $rows = $this->query("SELECT d.id,i.probe_id FROM reliquary_deliveries d JOIN probe_items i ON i.uid=d.item_uid
                    WHERE d.status='active' AND NOT EXISTS (
                        SELECT 1 FROM reliquary_transport_stays s WHERE s.current_delivery=d.id AND
                        (s.milestone>0 OR EXISTS (SELECT 1 FROM scheduled_events e WHERE e.entity_type='transport_stay'
                            AND e.entity_id=s.id AND e.status IN ('pending','running'))))".$this->lock)->fetchAll();
                foreach ($rows as $row) {
                    $this->custody((int)$row['id'], null, $now, true);
                    $this->custody((int)$row['id'], (int)$row['probe_id'], $now);
                }
                return count($rows);
            });
        }
    
        public function eligible(array $stay, int $now, int $cooldown, int $except = 0): bool
        {
            if (!$stay['current_delivery'] || !$stay['probe_id'] || $stay['engaged']) { return false; }
            $probe = $this->query("SELECT p.* FROM reliquary_deliveries d JOIN probe_items i ON i.uid=d.item_uid
                JOIN neumann_probes p ON p.id=i.probe_id
                JOIN probe_operation_gates g ON g.probe_id=p.id AND g.closed=0 WHERE d.id=? AND d.status='active' AND p.id=?
                AND p.status NOT IN ('dead','trapped_by_black_hole','accelerating','cruising','decelerating')".$this->lock,
                [$stay['delivery_id'],$stay['probe_id']])->fetch();
            if (!$probe || self::sector($probe)->toArray() !== self::sector($stay)->toArray()) { return false; }
            $movement = (new ProbeMovementRepository($this->pdo))->findActiveByProbeId((int)$stay['probe_id']);
            if ($movement && strtotime($movement->preparationEndsAt) <= $now) { return false; }
            return !$this->query("SELECT 1 FROM others_interventions i JOIN reliquary_transport_stays s ON s.id=i.stay_id
                WHERE s.delivery_id=? AND i.id<>? AND i.failed_at IS NULL AND (i.confirmed_at IS NULL OR i.created_at>?) LIMIT 1",
                [$stay['delivery_id'], $except, $now-$cooldown])->fetchColumn();
        }
    
        public function process(ScheduledEvent $event, array $settings, SectorService $sectors, int $now): bool
        {
            if (empty($settings['enabled'])) { return true; }
            $id = $event->entityId;
            $row = $this->query('SELECT * FROM reliquary_transport_stays WHERE id=?', [$id])->fetch();
            if (!$row || $row['revision'] != $event->payload['revision'] || !$row['probe_id']) { return true; }
            $sector = self::sector($row);
    <?php
    declare(strict_types=1);
    
    use VonNeumannGame\AppFactory;
    
    require dirname(__DIR__).'/vendor/autoload.php';
    
    $factory = new AppFactory(dirname(__DIR__));
    $worker = $factory->interventionWorker($factory->pdo());
    if (in_array('--check',$argv,true)) {
        $ready = $worker->ready();
        echo $ready ? "Others Control v160 disponible.\n" : "Gestionnaire indisponible ou incompatible avec le lot 2.\n";
        exit($ready ? 0 : 1);
    }
    do {
        $worked = $worker->tick();
        if (!$worked) { sleep(1); }
    } while (!in_array('--once',$argv,true));
    379:    public function gameplayConfig(): array
    380-    {
    381-        return $this->configLoader()->load('gameplay');
    382-    }
    383-
    384-    public function universeConfig(): array
    385-    {
    386-        return $this->configLoader()->load('universe');
    387-    }
    388-
    389-    public function redisConfig(): array
    390-    {
    391-        return $this->configLoader()->load('redis');
    392-    }
    393-
    394-    private function absolutePath(string $path): string
    395-    {
    396-        if (str_starts_with($path, DIRECTORY_SEPARATOR)) {
    397-            return $path;
    398-        }
    399-
    # Transport du Reliquaire et interventions des Others
    
    La version 160 relie le scheduler du jeu au gestionnaire Others Control 0.6.0.
    Le scénario conserve un poids de génération nul. Son placement manuel est indépendant du danger.
    
    ## Règles
    
    Le compteur suit le Reliquaire en soute dans chaque secteur admissible. À 6 h, 12 h et 18 h, la probabilité d’intervention est de 25 %. Une préparation annulée conserve le temps cumulé. Le départ effectif termine le séjour. Une transmission sur place conserve les paliers, et le temps hors soute est suspendu. La destination et les trous noirs sont exclus.
    
    Chaque livraison peut subir une attaque par séjour et doit attendre 24 h entre deux engagements. Une seule intervention de mission peut réserver le même secteur. La flotte apparaît dans un secteur voisin libre. Sa cible reste fixe même si le porteur change de secteur. Elle comprend un vaisseau mère et deux à cinq escorteurs auxquels s’ajoute un escorteur par sonde locale admissible. Chaque escorteur emporte un auxiliaire et un missile. La mère emporte six missiles et un auxiliaire par escorteur, dont trois missiles au total pour sa défense.
    
    ## Préparer une instance
    
    1. Sauvegardez la base du jeu. Avant de redémarrer les processus PHP, appliquez la migration du lot 2 au même univers que le lot 1. La simulation est le mode par défaut. La commande crée les six tables du lot, neutralise les anciennes descriptions de mission et conserve la trace des flottes déjà dissoutes. `--init-owner` crée le compte technique sans sonde ni accès interactif. Une collision de nom interrompt l’opération.
    
       ```sh
       php scripts/one-shot-scripts/migrate-reliquary-transport.php --dry-run --init-owner
       php scripts/one-shot-scripts/migrate-reliquary-transport.php --apply --init-owner
       ```
    
    2. Mettez à jour le jeu et ses workers, puis installez le paquet Python 0.6.0 sur l’instance de contrôle correspondante. Redémarrez son API et son superviseur. Cette mise à jour conserve le registre SQLite et les instantanés tactiques v3 existants. La nouvelle stratégie persistante a son propre type d’état.
    3. Renseignez `config/others-control-api.json` à partir de [l’exemple](../config/others-control-api-sample.json). Gardez ce fichier privé. `baseUrl` est l’origine HTTPS fixe, sans chemin. Utilisez `https://others-controls.lan2:8443` pour le développement et une configuration indépendante pour la production. `resolveAddress` peut fixer une IPv4 tout en vérifiant le certificat du nom indiqué. `caFile` désigne l’autorité de confiance. `secret` est le jeton entrant de cette instance du gestionnaire. Ne réutilisez aucun secret entre univers.
    4. Configurez `keyFile` hors dépôt, lisible uniquement par le compte du worker PHP. Créez une seule fois les 32 octets aléatoires de la clé de chiffrement des jetons sortants. Conservez-la pendant toute la durée de vie des envois. PHP CLI doit disposer de cURL et de Sodium.
    
       ```sh
       php -r 'umask(0077); $f=fopen($argv[1],"xb"); if (!$f) exit(1); fwrite($f,random_bytes(32)); fclose($f);' /etc/von-neumann/others-dispatch.key
       php scripts/others-intervention-worker.php --check
       ```
    
    5. Lancez `php scripts/others-intervention-worker.php` sous supervision, séparément du scheduler. L’option `--once` exécute au plus une transition. Les appels HTTP s’effectuent hors transaction. Le contrôle initial utilise une échéance persistante à dix secondes. Les lectures de suivi ont lieu toutes les trente secondes.
    6. Activez `intelligentLife.scenarios.ancestral_reliquary.transport.enabled` dans la configuration de l’univers choisi. Redémarrez le scheduler et le worker pour prendre en compte la configuration. Pour les objets déjà en soute, exécutez au démarrage `php scripts/one-shot-scripts/migrate-reliquary-transport.php --apply --activate`. Le suivi débute à l’activation sans reprendre le temps antérieur. Ramener `enabled` à `false` et redémarrer les processus coupe les nouveaux départs. Laissez le worker actif pour suivre les interventions engagées.
    
    ## Contrôle et fin de mission
    
    Le jeu soumet `attaque_brutale_avec_desengagement` avec une clé d’idempotence et une cible relative à l’origine du propriétaire. Chaque flotte a un jeton distinct pour les quotas. Les droits restent communs au compte. Aucun jeton de pilotage n’est enregistré en clair dans la base.
    
    - Le jeu vérifie `GET /v1/fleets/{fleetId}/directive` dix secondes après le premier envoi. Une directive en file suffit. Une erreur de ce contrôle initial provoque la suppression immédiate de la flotte et la demande d’arrêt à distance. Le prochain palier du même séjour permet de réessayer sans nouveau tirage. Une panne ultérieure du suivi conserve la flotte.
    - À chaque démarrage, le pilote relit la flotte. Une erreur réseau ou un 404 de proxy conserve la réservation. Un `404 others_fleet_gone` sur la lecture de la flotte confirme sa disparition pour son propriétaire. Les identifiants étrangers restent masqués.
    - Le pilote demande `DELETE /api/others/fleets/{fleetId}` avec une clé stable si la mère atteint 15 % d’intégrité, si tous les escorteurs sont perdus, si l’offensive ne peut plus être ravitaillée ou après une heure d’observations sans sonde ni manny sur place. Une interruption des observations remet le compteur à zéro. La stratégie ordinaire reste inchangée.
    - Après le `202`, le jeu termine les trajets et supprime la flotte sans arrivée dans le secteur voisin. Les missiles en vol, les alertes, les résultats des combats et les reçus de commande restent indépendants. Une flotte détruite au combat est clôturée sans repli simulé.
    
    Les contrats détaillés figurent dans [l’API du gestionnaire](openapi-others-control.yaml) et [l’API Others du jeu](openapi-others.yaml).
    ✓ • 0ms

## Activity

    $ cat src/Config/JsonConfigLoader.php; sed -n '135,189p' src/Repository/TransportRepository.php; rg -n 'CREATE TABLE IF NOT EXISTS scheduled_events' src/Database/SchemaInitializer.php -A21; rg 'function ready' src/Service -n | head
    <?php
    
    declare(strict_types=1);
    
    namespace VonNeumannGame\Config;
    
    final class JsonConfigLoader
    {
        public function __construct(private readonly string $projectRoot) {}
    
        /**
         * @return array<mixed>
         */
        public function load(string $name): array
        {
            $config = [];
            foreach ($this->paths($name) as $path) {
                if (!is_file($path)) {
                    continue;
                }
    
                $data = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
                if (!is_array($data)) {
                    continue;
                }
    
                $config = Config::merge($config, $data);
            }
    
            return $config;
        }
    
        /**
         * @return array<string>
         */
        private function paths(string $name): array
        {
            $base = rtrim($this->projectRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . $name;
    
            return [
                $base . '.json',
                $base . '-local.json',
                $base . '.local.json',
            ];
        }
    }
                    || !$s['probe_id'] || $s['engaged'] || $next > 3) { return; }
                $interval = max(1, (int)$settings['intervalSeconds']);
                $start = (int)$s['started_at'] - (int)$s['elapsed'];
                $due = min(3, intdiv(max(0,$now-$start), $interval));
                if ($due >= $next) {
                    // Serialize competing reservations, including the first one for a sector.
                    $this->query("SELECT player_id FROM system_accounts WHERE role_name='others_missions'".$this->lock)->fetch();
                    $key = implode(',', $sector->toArray());
                    $eligible = $this->eligible($s, $now, (int)$settings['cooldownSeconds']);
                    $busy = $this->query('SELECT 1 FROM others_interventions WHERE target_key=?'.$this->lock, [$key])->fetchColumn();
                    $trigger = $s['triggered_at'];
                    for ($n=$next; $n<=$due; ++$n) {
                        $roll = null;
                        $outcome = 'expired';
                        if ($n === $due) {
                            $outcome = 'excluded';
                            if ($eligible && !$busy) {
                                if (!$trigger) {
                                    $roll = hexdec(substr(hash_hmac('sha256', "$id:$n", $s['seed']),0,8)) % 100;
                                    if ($roll < $settings['probabilityPercent']) { $trigger = $n; }
                                }
                                $outcome = !$trigger ? 'miss' : ($roll === null ? 'retry' : 'hit');
                                if ($trigger) {
                                    $this->query('INSERT INTO others_interventions(stay_id,milestone,revision,target_key,requested_at) VALUES(?,?,?,?,?)',
                                        [$id,$n,$s['revision'],$key,$now]);
                                    $this->query("INSERT INTO others_control_dispatches(intervention_id,request_key,state,next_at)
                                        VALUES(?,?,'prepare',?)", [$this->pdo->lastInsertId(),'intervention-'.bin2hex(random_bytes(16)),$now]);
                                }
                            }
                        }
                        $this->query('INSERT INTO reliquary_transport_checks(stay_id,milestone,outcome,roll,original_milestone,checked_at)
                            VALUES(?,?,?,?,?,?)', [$id,$n,$outcome,$roll,$trigger,$now]);
                    }
                    $this->query('UPDATE reliquary_transport_stays SET milestone=?,triggered_at=? WHERE id=?', [$due,$trigger,$id]);
                    $next = $due+1;
                }
                if ($next <= 3) { $this->schedule($id,(int)$s['revision'],$next,$start+$interval*$next); }
            });
            return true;
        }
    }
    597:            "CREATE TABLE IF NOT EXISTS scheduled_events (
    598-                id $id,
    599-                type $text NOT NULL,
    600-                entity_type $text NOT NULL,
    601-                entity_id INTEGER NOT NULL,
    602-                run_at $text NOT NULL,
    603-                status $text NOT NULL,
    604-                payload_json TEXT NOT NULL,
    605-                attempts INTEGER NOT NULL DEFAULT 0,
    606-                conflict_count INTEGER NOT NULL DEFAULT 0,
    607-                conflict_started_at $nullableText,
    608-                conflict_alerted_at $nullableText,
    609-                locked_at $nullableText,
    610-                locked_by $nullableText,
    611-                processed_at $nullableText,
    612-                last_error TEXT NULL,
    613-                created_at $text NOT NULL,
    614-                updated_at $text NOT NULL
    615-            )",
    616-            "CREATE INDEX IF NOT EXISTS idx_scheduled_events_due ON scheduled_events(status, run_at)",
    617-            "CREATE INDEX IF NOT EXISTS idx_scheduled_events_entity ON scheduled_events(entity_type, entity_id)",
    618-            "CREATE TABLE IF NOT EXISTS manny_tasks (
    src/Service/InterventionWorker.php:119:    public function ready(): bool
    ✓ • 0ms

## Activity

    $ ssh -i /home/gnieark/id_tempkeylnmp -o BatchMode=yes -o ConnectTimeout=6 root@192.168.100.20 'set -eu; cd /var/www/neumann-probe.tinad.fr; ls -l config/gameplay*; systemctl list-units --type=service --all --no-pager | grep -Ei '\''neumann|scheduler|intervention|others'\''; grep -nE '\''config|git |restart|rsync'\'' update-production.sh; date -Is
        runuser -u www-data -- php <<'\''VNG'\''
        <?php
        require '\''vendor/autoload.php'\'';
        $f=new VonNeumannGame\AppFactory(getcwd());
        $p=$f->pdo();
        echo '\''scénario='\'',json_encode($f->gameplayConfig()['\''intelligentLife'\'']['\''scenarios'\'']['\''ancestral_reliquary'\'']),PHP_EOL;
        echo '\''owner='\'',(int)(bool)(new VonNeumannGame\Repository\DispatchRepository($p))->owner(),PHP_EOL;
        foreach (["SELECT d.id,d.status,i.probe_id,p.status probe_status,s.id stay,s.started_at,s.elapsed,s.milestone,s.revision FROM reliquary_deliveries d LEFT JOIN probe_items i ON i.uid=d.item_uid LEFT JOIN neumann_probes p ON p.id=i.probe_id LEFT JOIN reliquary_transport_stays s ON s.current_delivery=d.id WHERE d.status IN ('\''active'\'','\''available'\'')",
        "SELECT s.delivery_id,e.id,e.entity_id,e.status,e.run_at,e.payload_json FROM scheduled_events e JOIN reliquary_transport_stays s ON e.entity_id=s.id WHERE e.entity_type='\''transport_stay'\'' AND e.type='\''reliquary.transport_risk'\'' ORDER BY e.id DESC LIMIT 6",
        "SELECT state, COUNT(*) n FROM others_control_dispatches GROUP BY state"] as $sql)echo json_encode($p->query($sql)->fetchAll()),PHP_EOL;
        VNG
        runuser -u www-data -- php scripts/others-intervention-worker.php --check'
    -rw-r--r-- 1 www-data www-data 14369 Dec 28 22:00 config/gameplay.json
      php-vhost-neumann-probe-interventions.service loaded    active   running Von Neumann Game Others intervention worker
      php-vhost-neumann-probe-scheduler.service     loaded    active   running Von Neumann Game scheduled events worker
    72:            echo "Error: failed to restart worker service: $WORKER_SERVICE" >&2
    94:run_as_web_user git -C "$PROJECT_DIR" pull --ff-only
    97:systemctl restart "$PHP_FPM_SERVICE"
    2026-12-31T15:02:29+01:00
    scénario={"weight":0,"transport":{"enabled":false,"intervalSeconds":21600,"probabilityPercent":25,"cooldownSeconds":86400}}
    owner=1
    [{"id":1,"status":"active","probe_id":700,"probe_status":"idle","stay":1,"started_at":1798725334,"elapsed":0,"milestone":0,"revision":1}]
    [{"delivery_id":1,"id":9041451,"entity_id":1,"status":"done","run_at":"2026-12-31T13:55:34+00:00","payload_json":"{\"revision\":1,\"milestone\":1}"}]
    []
    Others Control v160 disponible.
    ✓ • 225ms

## Activity

    $ cat src/Config/Config.php | head -93; sed -n '109,145p' src/Service/InterventionWorker.php; head -95 scripts/scheduler-worker.php; rg -n 'function transportStatements' src/Database/SchemaInitializer.php -A35
    <?php
    
    declare(strict_types=1);
    
    namespace VonNeumannGame\Config;
    
    final class Config
    {
        public static function value(array $config, string $path, mixed $default = null): mixed
        {
            $cursor = $config;
            foreach (explode('.', $path) as $segment) {
                if (!is_array($cursor) || !array_key_exists($segment, $cursor)) {
                    return $default;
                }
                $cursor = $cursor[$segment];
            }
    
            return $cursor;
        }
    
        public static function int(array $config, string $path, int $default): int
        {
            $value = self::value($config, $path, $default);
    
            return is_numeric($value) ? (int) $value : $default;
        }
    
        public static function float(array $config, string $path, float $default): float
        {
            $value = self::value($config, $path, $default);
    
            return is_numeric($value) ? (float) $value : $default;
        }
    
        public static function bool(array $config, string $path, bool $default): bool
        {
            $value = self::value($config, $path, $default);
            if (is_bool($value)) {
                return $value;
            }
            if (is_numeric($value)) {
                return (int) $value !== 0;
            }
    
            return $default;
        }
    
        /**
         * @return array<mixed>
         */
        public static function getArray(array $config, string $path, array $default = []): array
        {
            $value = self::value($config, $path, $default);
    
            return is_array($value) ? $value : $default;
        }
    
        /**
         * @param array<mixed> $base
         * @param array<mixed> $override
         * @return array<mixed>
         */
        public static function merge(array $base, array $override): array
        {
            foreach ($override as $key => $value) {
                if (
                    is_array($value)
                    && isset($base[$key])
                    && is_array($base[$key])
                    && self::isAssociative($value)
                    && self::isAssociative($base[$key])
                ) {
                    $base[$key] = self::merge($base[$key], $value);
                    continue;
                }
    
                $base[$key] = $value;
            }
    
            return $base;
        }
    
        private static function isAssociative(array $array): bool
        {
            if ($array === []) {
                return false;
            }
    
            return array_keys($array) !== range(0, count($array) - 1);
        }
    }
            $target = $data['targetSector'] ?? [];
            $relative = $target['relative'] ?? null;
            return is_string($data['directiveId'] ?? null) && $data['directiveId'] !== ''
                && (!$job['directive_id'] || $job['directive_id'] === $data['directiveId'])
                && ($data['type'] ?? null) === self::STRATEGY && ($data['fleetId'] ?? null) === $job['fleet_public_id']
                && in_array($data['status'] ?? null,['queued','starting','running','retry_wait','blocked','stopping','failed','stopped','succeeded'],true)
                && ($target['frame'] ?? null) === 'owner_home' && is_array($relative) && count($relative) === 3
                && array_replace($expected['relative'],$relative) === $expected['relative'];
        }
    
        public function ready(): bool
        {
            [$code,$health] = ($this->request)('GET','/health/ready');
            return $code === 200 && ($health['ready'] ?? false) === true && ($health['game'] ?? '') === 'available'
                && is_int($health['apiVersion'] ?? null) && $health['apiVersion'] >= 160;
        }
    
        private function prepareFleet(array $job, int $now): void
        {
            if (!$this->settings['enabled'] || $now >= $job['requested_at']+900) {
                $this->repo->fail($job,$now,'unavailable',$this->others);
                return;
            }
            $owner = $this->repo->owner();
            if ($owner?->canControlOthers && $this->ready()) {
                $neighbors = (new SectorGrid())->getNeighbors(TransportRepository::sector($job));
                shuffle($neighbors);
                foreach ($neighbors as $origin) {
                    if (!$this->repo->available($origin) || $this->sectors->getOrCreateSector($origin)->hasBlackHole()) { continue; }
                    $token = 'vng_'.rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
                    $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
                    $box = base64_encode($nonce.sodium_crypto_secretbox($token,$nonce,$this->key));
                    $this->repo->prepareFleet($job,$now,$origin,$owner,$this->config['baseUrl'],$token,$box,$this->others,(int)$this->settings['cooldownSeconds']);
                    return;
                }
            }
            $this->repo->release($job,'prepare',$now+15,'waiting_for_capacity');
    <?php
    
    declare(strict_types=1);
    
    use VonNeumannGame\AppFactory;
    use VonNeumannGame\Repository\ScheduledEventRepository;
    
    require_once __DIR__ . '/../vendor/autoload.php';
    
    $factory = new AppFactory(dirname(__DIR__));
    $appConfig = $factory->appConfig();
    $limit = max(1, (int) ($appConfig['schedulerProcessLimit'] ?? 100));
    $maximumSleepSeconds = 5;
    $leaseSeconds = max(60, (int) ($appConfig['schedulerLeaseSeconds'] ?? 3600));
    $recoveryIntervalSeconds = max(10, (int) ($appConfig['schedulerRecoveryIntervalSeconds'] ?? 60));
    
    foreach (array_slice($argv, 1) as $argument) {
        if (str_starts_with($argument, '--limit=')) {
            $limit = max(1, (int) substr($argument, strlen('--limit=')));
        }
        if (str_starts_with($argument, '--maximum-sleep=')) {
            $maximumSleepSeconds = max(1, (int) substr($argument, strlen('--maximum-sleep=')));
        }
        if (str_starts_with($argument, '--lease-seconds=')) {
            $leaseSeconds = max(60, (int) substr($argument, strlen('--lease-seconds=')));
        }
    }
    
    $running = true;
    if (function_exists('pcntl_async_signals') && function_exists('pcntl_signal')) {
        pcntl_async_signals(true);
        pcntl_signal(SIGTERM, static function () use (&$running): void {
            $running = false;
        });
        pcntl_signal(SIGINT, static function () use (&$running): void {
            $running = false;
        });
    }
    
    $pdo = $factory->pdo();
    $scheduler = $factory->schedulerService($pdo);
    $events = new ScheduledEventRepository($pdo);
    
    fwrite(STDOUT, sprintf("[%s] scheduler worker started\n", gmdate('c')));
    $lastRecoveryAt = 0;
    
    while ($running) {
        if (time() - $lastRecoveryAt >= $recoveryIntervalSeconds) {
            $recovered = $scheduler->recoverExpiredRunningEvents($leaseSeconds);
            $lastRecoveryAt = time();
            if ($recovered > 0) {
                fwrite(STDOUT, sprintf("[%s] recovered expired scheduled events: %d\n", gmdate('c'), $recovered));
            }
        }
        $stats = $scheduler->processDueEvents($limit);
    
        if ($stats['processed'] > 0 || $stats['deferred'] > 0 || $stats['failed'] > 0) {
            fwrite(
                $stats['failed'] > 0 ? STDERR : STDOUT,
                sprintf(
                    "[%s] scheduled events: due=%d processed=%d deferred=%d failed=%d\n",
                    gmdate('c'),
                    $stats['due'],
                    $stats['processed'],
                    $stats['deferred'],
                    $stats['failed'],
                ),
            );
        }
    
        if (!$running) {
            break;
        }
    
        if ($stats['due'] >= $limit) {
            continue;
        }
    
        $nextRunAt = $events->findNextPendingRunAt();
        $sleepSeconds = $maximumSleepSeconds;
        if ($nextRunAt !== null) {
            try {
                $secondsUntilNextRun = (new DateTimeImmutable($nextRunAt))->getTimestamp() - time();
                $sleepSeconds = max(0, min($maximumSleepSeconds, $secondsUntilNextRun));
            } catch (Throwable $error) {
                fwrite(STDERR, sprintf("[%s] invalid scheduled event date: %s\n", gmdate('c'), $error->getMessage()));
            }
        }
    
        if ($sleepSeconds > 0) {
            sleep($sleepSeconds);
        }
    }
    
    fwrite(STDOUT, sprintf("[%s] scheduler worker stopped\n", gmdate('c')));
    61:    public function transportStatements(): array
    62-    {
    63-        $id = $this->driver === 'mysql' ? 'INT AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
    64-        $statements = [
    65-            "CREATE TABLE IF NOT EXISTS system_accounts (
    66-                role_name VARCHAR(48) PRIMARY KEY, player_id INTEGER NOT NULL, UNIQUE(player_id),
    67-                FOREIGN KEY(player_id) REFERENCES players(id)
    68-            )",
    69-            "CREATE TABLE IF NOT EXISTS reliquary_transport_stays (
    70-                id $id, delivery_id INTEGER NOT NULL, current_delivery INTEGER UNIQUE,
    71-                sector_x INTEGER NOT NULL, sector_y INTEGER NOT NULL, sector_z INTEGER NOT NULL,
    72-                probe_id INTEGER, started_at BIGINT, elapsed BIGINT NOT NULL DEFAULT 0,
    73-                revision INTEGER NOT NULL DEFAULT 1, milestone INTEGER NOT NULL DEFAULT 0,
    74-                seed VARCHAR(64) NOT NULL, triggered_at INTEGER, engaged INTEGER NOT NULL DEFAULT 0,
    75-                FOREIGN KEY(delivery_id) REFERENCES reliquary_deliveries(id)
    76-            )",
    77-            "CREATE TABLE IF NOT EXISTS reliquary_transport_checks (
    78-                stay_id INTEGER NOT NULL, milestone INTEGER NOT NULL, outcome VARCHAR(32) NOT NULL,
    79-                roll INTEGER, original_milestone INTEGER, checked_at BIGINT NOT NULL,
    80-                PRIMARY KEY(stay_id,milestone), FOREIGN KEY(stay_id) REFERENCES reliquary_transport_stays(id)
    81-            )",
    82-            "CREATE TABLE IF NOT EXISTS others_interventions (
    83-                id $id, stay_id INTEGER NOT NULL, milestone INTEGER NOT NULL, revision INTEGER NOT NULL,
    84-                target_key VARCHAR(96) UNIQUE, requested_at BIGINT NOT NULL, owner_id INTEGER,
    85-                origin_sector VARCHAR(96), probes INTEGER, escorts INTEGER, fleet_public_id VARCHAR(96) UNIQUE,
    86-                created_at BIGINT, confirmed_at BIGINT, withdrawal_at BIGINT, withdrawal_count INTEGER,
    87-                purged_at BIGINT, failed_at BIGINT, UNIQUE(stay_id,milestone),
    88-                FOREIGN KEY(stay_id) REFERENCES reliquary_transport_stays(id)
    89-            )",
    90-            "CREATE TABLE IF NOT EXISTS others_control_dispatches (
    91-                intervention_id INTEGER PRIMARY KEY, request_key VARCHAR(80) NOT NULL UNIQUE,
    92-                instance_url VARCHAR(255), key_id INTEGER, encrypted_key TEXT,
    93-                state VARCHAR(24) NOT NULL, directive_id VARCHAR(128), phase VARCHAR(128),
    94-                sent_at BIGINT, next_at BIGINT NOT NULL, lease_token VARCHAR(64), lease_until BIGINT,
    95-                attempts INTEGER NOT NULL DEFAULT 0, last_error VARCHAR(64),
    96-                FOREIGN KEY(intervention_id) REFERENCES others_interventions(id)
    ✓ • 0ms

## Activity

    $ ssh -i /home/gnieark/id_tempkeylnmp -o BatchMode=yes -o ConnectTimeout=6 root@192.168.100.20 'set -eu; cd /var/www/neumann-probe.tinad.fr; systemctl show php-vhost-neumann-probe-{interventions,scheduler}.service -p Id -p MainPID -p ActiveState -p User -p ExecMainStartTimestamp -p TimeoutStopUSec -p KillSignal; runuser -u www-data -- git check-ignore config/gameplay.local.json; runuser -u www-data -- php scripts/one-shot-scripts/migrate-reliquary-transport.php --dry-run --activate; sha256sum scripts/one-shot-scripts/migrate-reliquary-transport.php src/Repository/TransportRepository.php'
    TimeoutStopUSec=1min 30s
    MainPID=13943
    ExecMainStartTimestamp=Mon 2026-12-28 22:01:10 CET
    User=www-data
    KillSignal=15
    Id=php-vhost-neumann-probe-interventions.service
    ActiveState=active
    
    TimeoutStopUSec=30s
    MainPID=71891
    ExecMainStartTimestamp=Thu 2026-12-31 14:49:50 CET
    User=www-data
    KillSignal=15
    Id=php-vhost-neumann-probe-scheduler.service
    ActiveState=active
    config/gameplay.local.json
    Simulation. 6 tables, neutralisation des descriptions existantes et historique des dissolutions.
    Démarrage du suivi des porteurs actuels.
    3241ab86d5997b44333da9574b1e3952801dc17d74ab9708fa28f39808cd844c  scripts/one-shot-scripts/migrate-reliquary-transport.php
    e7651ffaf395656c9fd914b2ec656a588a9955845b42be9a579a64f4aa82dc68  src/Repository/TransportRepository.php
    ✓ • 127ms

## Activity

    $ sha256sum scripts/one-shot-scripts/migrate-reliquary-transport.php src/Repository/TransportRepository.php
    3241ab86d5997b44333da9574b1e3952801dc17d74ab9708fa28f39808cd844c  scripts/one-shot-scripts/migrate-reliquary-transport.php
    e7651ffaf395656c9fd914b2ec656a588a9955845b42be9a579a64f4aa82dc68  src/Repository/TransportRepository.php
    ✓ • 0ms

## Activity

    $ ssh -i /home/gnieark/id_tempkeylnmp -o BatchMode=yes -o ConnectTimeout=6 root@192.168.100.20 'set -eu; cd /var/www/neumann-probe.tinad.fr; runuser -u www-data -- php <<'\''VNG'\''
        <?php
        require '\''vendor/autoload.php'\'';
        $f=new VonNeumannGame\AppFactory(getcwd());
        $p=$f->pdo();
        echo '\''ownerCanControl='\'',(int)(new VonNeumannGame\Repository\DispatchRepository($p))->owner()?->canControlOthers,PHP_EOL;
        echo '\''historicalFleetsToBackfill='\'', $p->query("SELECT count(*) FROM others_fleets f WHERE f.status='\''dissolved'\'' AND NOT EXISTS (SELECT 1 FROM others_gone_fleets g WHERE g.public_id=f.public_id)")->fetchColumn(),PHP_EOL;
        echo '\''otherDescriptionsToChange='\'', $p->query("SELECT count(*) FROM probe_missions WHERE type='\''first_contact.ancestral_reliquary'\'' AND description LIKE '\''%Les Others%'\''")->fetchColumn(),PHP_EOL;
        VNG'
    ownerCanControl=1
    historicalFleetsToBackfill=0
    otherDescriptionsToChange=0
    ✓ • 101ms

## Assistant

La sonde 700 a le Reliquaire en soute et Others Control répond correctement. Je vais activer le danger pour toute la production avec les réglages existants. Le compteur de la sonde 700 démarrera à l’activation, sans reprendre le temps déjà passé en soute.

## Activity

    $ ssh -i /home/gnieark/id_tempkeylnmp -o BatchMode=yes -o ConnectTimeout=6 root@192.168.100.20 'set -eu; cd /var/www/neumann-probe.tinad.fr; runuser -u www-data -- php <<'\''VNG'\''
        <?php
        require '\''vendor/autoload.php'\'';
        $f=new VonNeumannGame\AppFactory(getcwd());
        $before=$f->gameplayConfig();
        if ($before['\''intelligentLife'\'']['\''scenarios'\'']['\''ancestral_reliquary'\'']['\''transport'\'']['\''enabled'\''] !== false) throw new RuntimeException('\''Unexpected initial state'\'');
        $override=['\''intelligentLife'\''=>['\''scenarios'\''=>['\''ancestral_reliquary'\''=>['\''transport'\''=>['\''enabled'\''=>true]]]]];
        $expected=$before;
        $expected['\''intelligentLife'\'']['\''scenarios'\'']['\''ancestral_reliquary'\'']['\''transport'\'']['\''enabled'\'']=true;
        $path='\''config/gameplay.local.json'\'';
        $json=json_encode($override,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR)."\n";
        umask(0027);
        $tmp=tempnam(realpath('\''config'\''),'\''transport-'\'');
        try {
            if (file_put_contents($tmp,$json)!==strlen($json) || !chmod($tmp,0640) || !link($tmp,$path)) throw new RuntimeException('\''Cannot install override'\'');
            clearstatcache();
            if ($f->gameplayConfig()!==$expected) {unlink($path);throw new RuntimeException('\''Configuration mismatch'\'');}
            echo "Production transport enabled. No other gameplay settings changed.\n";
        } finally { unlink($tmp); }
        VNG
        systemctl restart php-vhost-neumann-probe-interventions.service php-vhost-neumann-probe-scheduler.service
        systemctl is-active php-vhost-neumann-probe-interventions.service php-vhost-neumann-probe-scheduler.service
        runuser -u www-data -- php scripts/others-intervention-worker.php --check
        runuser -u www-data -- php scripts/one-shot-scripts/migrate-reliquary-transport.php --apply --activate
        systemctl show php-vhost-neumann-probe-interventions.service php-vhost-neumann-probe-scheduler.service -p Id -p ActiveState -p SubState -p MainPID -p ExecMainStartTimestamp'
    Production transport enabled. No other gameplay settings changed.
    active
    active
    Others Control v160 disponible.
    1 livraison(s) en soute.
    Migration du transport terminée.
    MainPID=72032
    ExecMainStartTimestamp=Thu 2026-12-31 15:03:03 CET
    Id=php-vhost-neumann-probe-interventions.service
    ActiveState=active
    SubState=running
    
    MainPID=72036
    ExecMainStartTimestamp=Thu 2026-12-31 15:03:03 CET
    Id=php-vhost-neumann-probe-scheduler.service
    ActiveState=active
    SubState=running
    ✓ • 332ms

## Activity

    $ ssh -i /home/gnieark/id_tempkeylnmp -o BatchMode=yes -o ConnectTimeout=6 root@192.168.100.20 'set -eu; cd /var/www/neumann-probe.tinad.fr; date -Is
        runuser -u www-data -- php <<'\''VNG'\''
        <?php
        require '\''vendor/autoload.php'\'';
        $f=new VonNeumannGame\AppFactory(getcwd());
        $p=$f->pdo();
        echo '\''scénario='\'',json_encode($f->gameplayConfig()['\''intelligentLife'\'']['\''scenarios'\'']['\''ancestral_reliquary'\'']),PHP_EOL;
        echo '\''owner='\'',(int)(bool)(new VonNeumannGame\Repository\DispatchRepository($p))->owner(),PHP_EOL;
        foreach (["SELECT d.id,d.status,i.probe_id,p.status probe_status,s.id stay,s.started_at,s.elapsed,s.milestone,s.revision FROM reliquary_deliveries d LEFT JOIN probe_items i ON i.uid=d.item_uid LEFT JOIN neumann_probes p ON p.id=i.probe_id LEFT JOIN reliquary_transport_stays s ON s.current_delivery=d.id WHERE d.status IN ('\''active'\'','\''available'\'')",
        "SELECT s.delivery_id,e.id,e.entity_id,e.status,e.run_at,e.payload_json FROM scheduled_events e JOIN reliquary_transport_stays s ON e.entity_id=s.id WHERE e.entity_type='\''transport_stay'\'' AND e.type='\''reliquary.transport_risk'\'' ORDER BY e.id DESC LIMIT 6",
        "SELECT state, COUNT(*) n FROM others_control_dispatches GROUP BY state"] as $sql)echo json_encode($p->query($sql)->fetchAll()),PHP_EOL;
        VNG
        runuser -u www-data -- php scripts/others-intervention-worker.php --check
        systemctl is-active php-vhost-neumann-probe-interventions.service php-vhost-neumann-probe-scheduler.service
        runuser -u www-data -- php <<'\''VNG'\''
        <?php
        require '\''vendor/autoload.php'\'';
        $f=new VonNeumannGame\AppFactory(getcwd());
        $p=$f->pdo();
        $sql="SELECT e.run_at,s.started_at,s.elapsed,s.milestone,s.revision,e.payload_json FROM scheduled_events e JOIN reliquary_transport_stays s ON e.entity_id=s.id AND s.current_delivery=1 AND s.probe_id=700 WHERE e.entity_type='\''transport_stay'\'' AND e.type='\''reliquary.transport_risk'\'' AND e.status='\''pending'\''";
        $rows=$p->query($sql)->fetchAll();
        if(count($rows)!==1)throw new RuntimeException('\''Pending event count mismatch'\'');
        $r=$rows[0];$payload=json_decode($r['\''payload_json'\''],true);
        $t=strtotime($r['\''run_at'\'']);
        if ($payload['\''revision'\'']!=$r['\''revision'\''] || $payload['\''milestone'\'']!=1 || $t-$r['\''started_at'\'']+$r['\''elapsed'\'']!=21600)throw new RuntimeException('\''Unexpected milestone'\'');
        echo "First check Paris: ",(new DateTimeImmutable('\''@'\''.$t))->setTimezone(new DateTimeZone('\''Europe/Paris'\''))->format('\''Y-m-d H:i:s T'\''),PHP_EOL;
        VNG'
    2026-12-31T15:03:12+01:00
    scénario={"weight":0,"transport":{"enabled":true,"intervalSeconds":21600,"probabilityPercent":25,"cooldownSeconds":86400}}
    owner=1
    [{"id":1,"status":"active","probe_id":700,"probe_status":"idle","stay":2,"started_at":1798725783,"elapsed":0,"milestone":0,"revision":1}]
    [{"delivery_id":1,"id":9042229,"entity_id":2,"status":"pending","run_at":"2026-12-31T20:03:03+00:00","payload_json":"{\"revision\":1,\"milestone\":1}"},{"delivery_id":1,"id":9042228,"entity_id":2,"status":"done","run_at":"2026-12-31T14:03:03+00:00","payload_json":"{\"revision\":1,\"milestone\":1}"},{"delivery_id":1,"id":9041451,"entity_id":1,"status":"done","run_at":"2026-12-31T13:55:34+00:00","payload_json":"{\"revision\":1,\"milestone\":1}"}]
    []
    Others Control v160 disponible.
    active
    active
    First check Paris: 2026-12-31 21:03:03 CET
    ✓ • 274ms

## Assistant

**Danger du Reliquaire activé en production.** Les deux services ont été redémarrés et vérifiés. Others Control est opérationnel.

Pour la sonde 700, le compteur a démarré à 15 h 03, sans rétroactivité.

Si elle reste dans ce secteur avec le Reliquaire en soute :

| Palier | Heure de Paris | Risque d’intervention |
|---|---|---|
| 6 h | 31 décembre à 21 h 03 | 25 % |
| 12 h | 1er janvier à 3 h 03 | 25 % |
| 18 h | 1er janvier à 9 h 03 | 25 % |

Le premier événement est bien enregistré dans le scheduler.

La génération aléatoire de nouvelles missions reste désactivée.

## User

Ok, je viens d'innitier un déplacement. je viens de voir que j'ai un fragile storage warning. Du coup, ça m'intérroge,oOn avait prévu des choses si une sonde perd l'objet du fait d'une perte de container, si c'est une autre sonde/joueur qui récupère le container contenant le reliquaire... ?

## Assistant

Je vais vérifier ce que couvre l’alerte « fragile storage », où se trouve le Reliquaire de la sonde 700 et comment le jeu gère la récupération du conteneur par un autre joueur. Je ferai ces vérifications en lecture seule.

## Activity

    $ rg -ni 'fragile storage|fragile.storage|storage.fragile' src tests docs public | head -90; cat src/Repository/ReliquaryRepository.php | sed -n '119,400p'; rg -n -i 'reliquary|recordLocation|movedContainer' src/Repository src/Service | grep -vE '(Reliquary|DispatchRepository|Service/MissionService|Service/SchedulerService|Service/ProbeMovementService)' | head -120; cat tests/Support/ReliquaryApiTests.php | tail -132
    tests/ApiTests.php:1477:$test->assert(is_string($translatorSource) && str_contains($translatorSource, 'à partir de {threshold} containers supplémentaires'), 'French fragile-storage warning interpolates the effective probe threshold');
    tests/ApiTests.php:1478:$test->assert(is_string($translatorSource) && str_contains($translatorSource, 'from {threshold} additional containers onward'), 'English fragile-storage warning interpolates the effective probe threshold');
    tests/ApiTests.php:8165:$damageWarningPlayer = $auth->registerPlayerWithPassword('fragile-storage', 'secret', 'Fragile Storage', 'Fragile probe');
    tests/ApiTests.php:8167:$damageWarningSession = $kernel->handle('POST', '/api/session', [], json_encode(['username' => 'fragile-storage', 'password' => 'secret'], JSON_THROW_ON_ERROR));
    src/Http/ApiKernel.php:3659:            $alert['message'] = 'Fragile storage warning: '
    public/assets/alerts.js:42:            tr("damageWarningContainerBreakMessage", "Fragile storage warning: {container} may break loose during this jump near the {when} ({sector}). Risk: {risk}. This can happen from {threshold} additional containers onward."),
    src/I18n/Translator.php:1712:            'damageWarningContainerBreakMessage' => 'Fragile storage warning: {container} may break loose during this jump near the {when} ({sector}). Risk: {risk}. This can happen from {threshold} additional containers onward.',
            }
    
            $mission = (new MissionRepository($this->pdo))->create(
                $player, 'first_contact.ancestral_reliquary', 'Le Reliquaire ancestral',
                'Transportez le Reliquaire ancestral jusqu’à la planète sœur.',
                Mission::STEP_ORDER_SEQUENTIAL,
                ['scenario' => 'ancestral_reliquary', 'destinationSector' => $this->destination($id)->toArray()],
            );
            $this->query('INSERT INTO reliquary_participants(delivery_id,player_id,mission_id,first_carried_at) VALUES(?,?,?,?)',
                [$id, $player, $mission->id, $carried ? $now : null]);
        }
    
        /** Called only by the transaction that changes the physical inventory, never by a read or a reservation for looting. */
        public function recordLocation(string $uid, string $kind, ?int $probeId = null): void
        {
            if (!$this->pdo->inTransaction()) { throw new \LogicException('Custody requires the inventory transaction.'); }
            $id = $this->query("SELECT id FROM reliquary_deliveries WHERE item_uid=? AND status='active'" . $this->lock, [$uid])->fetchColumn();
            if ($id === false) { throw new \LogicException('Unknown or lost Reliquary.'); }
            $id = (int) $id;
            $last = $this->query('SELECT location_kind,probe_id FROM reliquary_custody WHERE delivery_id=? ORDER BY id DESC LIMIT 1' . $this->lock,
                [$id])->fetch(PDO::FETCH_ASSOC);
            if ($last && $last['location_kind'] === $kind && (int) $last['probe_id'] === (int) $probeId) { return; }
            $player = $probeId === null ? null : (int) $this->query('SELECT player_id FROM neumann_probes WHERE id=?', [$probeId])->fetchColumn();
            $now = gmdate('c');
            $this->query('INSERT INTO reliquary_custody(delivery_id,location_kind,probe_id,player_id,created_at) VALUES(?,?,?,?,?)',
                [$id, $kind, $probeId, $player, $now]);
            $transport = new TransportRepository($this->pdo);
            $transport->custody($id, $kind === 'onboard' ? $probeId : null, time(), $kind === 'black_hole_trap');
            if ($kind === 'onboard') {
                $contact = $this->contact($id, $player);
                if (!$contact || $contact['decision'] === 'informed') {
                    $source = $this->query("SELECT w.* FROM reliquary_worlds w JOIN neumann_probes p
                        ON p.sector_x=w.sector_x AND p.sector_y=w.sector_y AND p.sector_z=w.sector_z
                        WHERE p.id=? AND w.delivery_id=? AND w.world_role='source'", [$probeId, $id])->fetch(PDO::FETCH_ASSOC);
                    if ($source) {
                        $sector = TransportRepository::sector($source);
                        (new ProbeMessageRepository($this->pdo))->createForEndpoints(
                            \VonNeumannGame\Domain\ProbeMessage::ENDPOINT_PLANET, $source['planet_id'], null, null,
                            \VonNeumannGame\Domain\ProbeMessage::ENDPOINT_PROBE, (string) $probeId, null, $probeId, $sector,
                            \VonNeumannGame\I18n\ReliquaryText::CARRIER);
                        $this->recordContact($id, $player, 'carrier', null);
                    }
                }
                $this->join($id, $player, true);
            } elseif ($kind === 'black_hole_trap') {
                $this->query("UPDATE reliquary_deliveries SET status='failed',failure_reason=?,failed_at=? WHERE id=?", [$kind, $now, $id]);
                $this->query("UPDATE probe_missions SET status='failed',failed_at=?,updated_at=?
                    WHERE status='active' AND id IN (SELECT mission_id FROM reliquary_participants WHERE delivery_id=?)", [$now, $now, $id]);
            }
        }
    }
    src/Repository/ProbeItemRepository.php:23:        $stmt->execute([$probeId, ProbeItem::TYPE_RELIQUARY]);
    src/Repository/ProbeItemRepository.php:61:            if ($type === ProbeItem::TYPE_RELIQUARY) {
    src/Repository/ProbeItemRepository.php:62:                $this->reliquaries()->recordLocation($uid, 'onboard', $probeId);
    src/Repository/ProbeItemRepository.php:136:    public function delete(ProbeItem $item, string $reliquaryLocation = 'detached'): void
    src/Repository/ProbeItemRepository.php:138:        (new \VonNeumannGame\Database\StorageTransaction($this->pdo))->run(function () use ($item, $reliquaryLocation): void {
    src/Repository/ProbeItemRepository.php:143:            if ($item->type === ProbeItem::TYPE_RELIQUARY) {
    src/Repository/ProbeItemRepository.php:145:                $this->reliquaries()->recordLocation($item->uid, $reliquaryLocation);
    src/Service/MannyCargoService.php:176:        if ($target->getItemType() === ProbeItem::TYPE_RELIQUARY) {
    src/Service/MannyCargoService.php:213:            if ($reservedItem['type'] === ProbeItem::TYPE_RELIQUARY) {
    src/Service/MannyCargoService.php:214:                $uid = SectorDriftingItem::reliquaryUid($reservedItem['objectId']);
    src/Service/MannyCargoService.php:216:                $sector->addObject(SectorDriftingItem::reliquary($uid, $reservedItem['containerSpace']));
    src/Service/MannyCargoService.php:429:                $reservedItem['type'] === ProbeItem::TYPE_RELIQUARY
    src/Service/MannyCargoService.php:430:                    ? SectorDriftingItem::reliquaryUid($reservedItem['objectId']) : null,
    src/Service/ProbeStorageService.php:29:        $this->items->reliquaries()->recordLocation($uid, $kind, $probeId);
    src/Service/ProbeStorageService.php:39:                $released[] = \VonNeumannGame\Sector\SectorDriftingItem::reliquary($item->uid, $item->containerSpace);
    src/Repository/TransportRepository.php:36:        (new ScheduledEventRepository($this->pdo))->schedule('reliquary.transport_risk', 'transport_stay', $stay,
    src/Repository/TransportRepository.php:42:        $stay = $this->query('SELECT * FROM reliquary_transport_stays WHERE current_delivery=?'.$this->lock, [$id])->fetch();
    src/Repository/TransportRepository.php:48:                $this->query('UPDATE reliquary_transport_stays SET elapsed=elapsed+?,started_at=NULL,probe_id=NULL,
    src/Repository/TransportRepository.php:57:            $this->query('INSERT INTO reliquary_transport_stays(delivery_id,current_delivery,sector_x,sector_y,sector_z,probe_id,started_at,seed)
    src/Repository/TransportRepository.php:61:            $this->query('UPDATE reliquary_transport_stays SET probe_id=?,started_at=COALESCE(started_at,?),revision=revision+1 WHERE id=?',
    src/Repository/TransportRepository.php:69:    public function movedContainer(string $containerId, SectorCoordinates $sector): void
    src/Repository/TransportRepository.php:71:        $rows = $this->query("SELECT s.* FROM detached_storage_container_items i JOIN reliquary_deliveries d ON i.uid=d.item_uid
    src/Repository/TransportRepository.php:72:            JOIN reliquary_transport_stays s ON s.current_delivery=d.id WHERE i.container_object_id=? AND i.type='ancestral_reliquary'
    src/Repository/TransportRepository.php:83:        $rows = $this->query("SELECT d.id FROM reliquary_deliveries d JOIN probe_items i ON i.uid=d.item_uid
    src/Repository/TransportRepository.php:93:            $rows = $this->query("SELECT d.id,i.probe_id FROM reliquary_deliveries d JOIN probe_items i ON i.uid=d.item_uid
    src/Repository/TransportRepository.php:95:                    SELECT 1 FROM reliquary_transport_stays s WHERE s.current_delivery=d.id AND
    src/Repository/TransportRepository.php:109:        $probe = $this->query("SELECT p.* FROM reliquary_deliveries d JOIN probe_items i ON i.uid=d.item_uid
    src/Repository/TransportRepository.php:117:        return !$this->query("SELECT 1 FROM others_interventions i JOIN reliquary_transport_stays s ON s.id=i.stay_id
    src/Repository/TransportRepository.php:126:        $row = $this->query('SELECT * FROM reliquary_transport_stays WHERE id=?', [$id])->fetch();
    src/Repository/TransportRepository.php:131:            $this->query('SELECT id FROM reliquary_deliveries WHERE id=?'.$this->lock, [$row['delivery_id']])->fetch();
    src/Repository/TransportRepository.php:132:            $s = $this->query('SELECT * FROM reliquary_transport_stays WHERE id=?'.$this->lock, [$id])->fetch();
    src/Repository/TransportRepository.php:165:                    $this->query('INSERT INTO reliquary_transport_checks(stay_id,milestone,outcome,roll,original_milestone,checked_at)
    src/Repository/TransportRepository.php:168:                $this->query('UPDATE reliquary_transport_stays SET milestone=?,triggered_at=? WHERE id=?', [$due,$trigger,$id]);
    src/Repository/DetachedStorageContainerRepository.php:130:            (new TransportRepository($this->pdo))->movedContainer($container->getId(), $sector);
    src/Repository/Storage/SqlInventoryTransferRepository.php:128:            if ($item['type'] === \VonNeumannGame\Domain\ProbeItem::TYPE_RELIQUARY) {
    src/Repository/Others/FleetLifecycle.php:111:        $this->query('UPDATE reliquary_transport_stays SET engaged=1 WHERE id=(SELECT stay_id FROM others_interventions WHERE id=?)', [$id]);
    src/Service/MannyStorageTransferService.php:482:            'itemIds' => array_values(array_filter($cargo['itemIds'], static fn(string $id) => $types[$id] !== ProbeItem::TYPE_RELIQUARY)),
    src/Service/MannyService.php:1968:        if ($item->type === ProbeItem::TYPE_RELIQUARY) {
    src/Service/MannyService.php:1969:            $drifting = SectorDriftingItem::reliquary($item->uid, $item->containerSpace);
    src/Service/MannyService.php:3156:            ProbeItem::TYPE_RELIQUARY,
    src/Service/SectorObservationService.php:323:            if ($object->getItemType() === \VonNeumannGame\Domain\ProbeItem::TYPE_RELIQUARY) {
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
    ✓ • 0ms

## Activity

    $ sed -n '529,549p;370,400p' src/Database/SchemaInitializer.php; rg -n 'containerBreak|ContainerBreak|detach|Warning' src/Service/ProbeMovementService.php; rg -n 'function .*([dD]etach|[rR]ecover|[rR]eattach|[bB]reak)|reliquar|->items->(create|delete)' src/Service/{ProbeStorageService,MannyService,MannyCargoService}.php; sed -n '101,158p' src/Repository/Storage/SqlInventoryTransferRepository.php; sed -n '3635,3674p' src/Http/ApiKernel.php; sed -n '34,95p' src/Repository/ProbeItemRepository.php; rg -n -i 'break.*container|container.*break' src/Service | head -68
                    id $id,
                    container_object_id $text NOT NULL,
                    uid $text NOT NULL,
                    type $text NOT NULL,
                    name $text NOT NULL,
                    container_space $decimal NOT NULL,
                    reserved_transfer_id INTEGER NULL,
                    created_at $text NOT NULL DEFAULT '',
                    updated_at $text NOT NULL DEFAULT '',
                    recipe $nullableText,
                    crafting_run_id $nullableText,
                    crafted_by_manny_id $nullableText,
                    crafted_by_manny_name $nullableText,
                    crafted_at $nullableText,
                    fabricator $nullableText,
                    capacity_bonus $decimal NOT NULL DEFAULT 0,
                    restored_detached_container_source_uid $nullableText,
                    audit_metadata_json TEXT NOT NULL,
                    is_backing_item $boolean,
                    UNIQUE(container_object_id, uid),
                    FOREIGN KEY(container_object_id) REFERENCES detached_storage_containers(object_id) ON DELETE CASCADE
                )",
                "CREATE INDEX IF NOT EXISTS idx_detached_storage_container_items_container ON detached_storage_container_items(container_object_id)",
                "CREATE TABLE IF NOT EXISTS detached_storage_container_rules (
                    container_object_id $text NOT NULL,
                    rule_kind $text NOT NULL,
                    resource_type $text NOT NULL,
                    sort_order INTEGER NOT NULL,
                    PRIMARY KEY(container_object_id, rule_kind, resource_type),
                    FOREIGN KEY(container_object_id) REFERENCES detached_storage_containers(object_id) ON DELETE CASCADE
                )",
                    type $text NOT NULL,
                    status $text NOT NULL,
                    phase $text NOT NULL,
                    scheduled_at $text NOT NULL,
                    sector_x INTEGER NOT NULL,
                    sector_y INTEGER NOT NULL,
                    sector_z INTEGER NOT NULL,
                    container_id $text NOT NULL,
                    container_label $text NOT NULL,
                    object_id $text NOT NULL,
                    risk_percent $decimal NOT NULL,
                    additional_container_count INTEGER NOT NULL,
                    message TEXT NOT NULL,
                    illustration_image_url $nullableUrl,
                    read_at $nullableText,
                    resolved_at $nullableText,
                    created_at $text NOT NULL,
                    updated_at $text NOT NULL,
                    FOREIGN KEY(probe_id) REFERENCES neumann_probes(id),
                    FOREIGN KEY(movement_id) REFERENCES probe_movements(id)
                )",
    15:use VonNeumannGame\Domain\ProbeDamageWarning;
    21:use VonNeumannGame\Repository\ProbeDamageWarningRepository;
    62:        private readonly ?ProbeDamageWarningRepository $damageWarnings = null,
    165:            foreach ($this->damageWarnings?->idsByMovementId($movement->id) ?? [] as $warningId) {
    167:                $this->damageWarnings?->markResolved($warningId);
    489:        if ($this->sectors === null || $this->damageWarnings === null) {
    500:            $this->damageWarnings->createIntelligentLifeAlert(
    526:        if ($this->sectors === null || $this->damageWarnings === null) {
    532:            $this->damageWarnings->createSectorObjectDetectedAlert(
    546:        if ($this->damageWarnings === null) { return; }
    552:                $this->damageWarnings->createOthersAlert($probe->id, $movement->id, ProbeDamageWarning::TYPE_OTHERS_PRESENCE, 'others-presence', $movement->target, 'Artificial vessels detected: ' . count($entities['ships']) . ' ship(s), states ' . json_encode($states, JSON_UNESCAPED_SLASHES) . ', and ' . $auxiliaryCount . ' deployed auxiliary unit(s). Do not deploy Mannys: their transmissions are immediately detectable.', 'arrival');
    559:                    $this->damageWarnings->createOthersAlert($probe->id, $movement->id, ProbeDamageWarning::TYPE_OTHERS_HARVEST_TRACES, 'harvest-traces-' . $planet->getId(), $movement->target, 'Artificial mining traces are visible on planet ' . $planet->getId() . ': constitutive material is missing.', 'arrival');
    695:        if ($this->scheduledEvents === null || $this->storage === null || $this->damageWarnings === null) {
    723:        $startsAtAdditionalContainers = ProbeModel::containerBreakThreshold(
    733:        $warning = $this->damageWarnings->createStorageContainerBreakWarning(
    768:    public function breakStorageContainerFromScheduledWarning(array $payload, ?MannyService $mannyService = null, ?OthersService $othersService = null): void
    779:                $this->damageWarnings?->markResolved((int) $payload['warningId']);
    803:            if ((int) ($payload['warningId'] ?? 0) > 0) { $this->damageWarnings?->markResolved((int) $payload['warningId']); }
    815:        $snapshot = $this->storage->detachAdditionalContainerSnapshot($probe, $containerId, (int) ($payload['playerId'] ?? $probe->playerId));
    832:                'movementDamageWarningId' => (int) ($payload['warningId'] ?? 0),
    849:        if ($this->damageWarnings !== null && (int) ($payload['warningId'] ?? 0) > 0) {
    850:            $this->damageWarnings->markResolved((int) $payload['warningId']);
    856:        $threshold = ProbeModel::containerBreakThreshold(
    src/Service/MannyService.php:277:                $this->items->delete($item);
    src/Service/MannyService.php:357:            fn(ProbeItem $item): mixed => $this->items->delete($item),
    src/Service/MannyService.php:643:                $this->items->delete($item);
    src/Service/MannyService.php:685:                $this->items->delete($item);
    src/Service/MannyService.php:768:                $this->items->delete($item);
    src/Service/MannyService.php:953:    public function recoverForgottenManniesForProbe(NeumannProbe $probe): void
    src/Service/MannyService.php:1238:    public function startDetachStorageContainer(NeumannProbe $probe, int $ownerPlayerId, string $uid, string $containerId, string $mode, ?string $objectId = null): Manny
    src/Service/MannyService.php:1247:    private function startDetachStorageContainerLocked(NeumannProbe $probe, int $ownerPlayerId, string $uid, string $containerId, string $mode, ?string $objectId = null): Manny
    src/Service/MannyService.php:1284:    public function startRecoverDetachedContainer(NeumannProbe $probe, string $uid, string $objectId, ?string $mannyId = null): Manny
    src/Service/MannyService.php:1291:    private function startRecoverDetachedContainerLocked(NeumannProbe $probe, string $uid, string $objectId, ?string $mannyId): Manny
    src/Service/MannyService.php:1344:    public function recallMiningManniesTargetingDetachedContainers(
    src/Service/MannyService.php:1955:            $this->items->delete($item);
    src/Service/MannyService.php:1969:            $drifting = SectorDriftingItem::reliquary($item->uid, $item->containerSpace);
    src/Service/MannyService.php:1970:            $this->items->delete($item, 'drifting');
    src/Service/MannyService.php:1976:            $this->items->delete($item);
    src/Service/MannyService.php:2064:    private function recoverStorageTask(Manny $manny, NeumannProbe $probe): Manny
    src/Service/MannyService.php:2545:    private function hiddenDetachedContainerDetection(SectorContent $sector, string $objectId, ?int $discoveringPlayerId = null): ?array
    src/Service/MannyService.php:2565:    private function hiddenDetachedContainerDetectionPayload(string $objectId, ?string $targetObjectId, string $mode): array
    src/Service/MannyService.php:2578:    private function detachedContainerPublicArray(SectorDetachedContainer $container): array
    src/Service/MannyService.php:2595:    private function detachedContainerInspectionReport(SectorDetachedContainer $container, int $playerId): array
    src/Service/MannyService.php:2909:    private function miningTargetContainerPayload(SectorDetachedContainer $container, bool $sameObject): array
    src/Service/MannyService.php:2923:    private function detachedContainerFreeCapacity(SectorDetachedContainer $container): float
    src/Service/MannyService.php:2928:    private function detachedContainerUsedCapacity(SectorDetachedContainer $container): float
    src/Service/MannyService.php:3249:    private function detachStorageContainerSeconds(): int
    src/Service/MannyService.php:3373:    private function recoverForgottenManniesInCurrentSector(NeumannProbe $probe): void
    src/Service/MannyCargoService.php:181:                $this->storage->recordReliquaryLocation(SectorDriftingItem::reliquaryUid($target->getId()), 'reserved', $probe->id);
    src/Service/MannyCargoService.php:214:                $uid = SectorDriftingItem::reliquaryUid($reservedItem['objectId']);
    src/Service/MannyCargoService.php:216:                $sector->addObject(SectorDriftingItem::reliquary($uid, $reservedItem['containerSpace']));
    src/Service/MannyCargoService.php:226:    public function reserveDetachedContainerForSalvage(NeumannProbe $probe, Manny $manny, SectorDetachedContainer $target): array
    src/Service/MannyCargoService.php:235:    public function restoreReservedDetachedContainer(Manny $manny): void
    src/Service/MannyCargoService.php:430:                    ? SectorDriftingItem::reliquaryUid($reservedItem['objectId']) : null,
    src/Service/MannyCargoService.php:438:    public function deliverReservedDetachedContainer(NeumannProbe $probe, array $payload, Manny $manny): void
    src/Service/MannyCargoService.php:492:    public function reservedDetachedContainerPayload(Manny $manny): ?array
    src/Service/MannyCargoService.php:659:    private function reservedDetachedContainerPayloadFrom(array $payload): ?array
    src/Service/MannyCargoService.php:679:    private function detachedContainerReservedPayload(SectorDetachedContainer $container): array
    src/Service/ProbeStorageService.php:29:        $this->items->reliquaries()->recordLocation($uid, $kind, $probeId);
    src/Service/ProbeStorageService.php:36:        foreach ($this->items->reliquariesForProbe($probe->id) as $item) {
    src/Service/ProbeStorageService.php:37:            $this->items->delete($item, $absorbed ? 'black_hole_trap' : 'drifting');
    src/Service/ProbeStorageService.php:39:                $released[] = \VonNeumannGame\Sector\SectorDriftingItem::reliquary($item->uid, $item->containerSpace);
    src/Service/ProbeStorageService.php:800:        $item = $this->items->create($probe->id, $type, $name, $containerSpace, $metadata, $container->id, $uid);
    src/Service/ProbeStorageService.php:818:        $item = $this->items->create($probe->id, $type, $name, $containerSpace, $metadata, $container->id, $uid);
    src/Service/ProbeStorageService.php:902:            $this->items->delete($containerItem);
    src/Service/ProbeStorageService.php:911:    public function detachAdditionalContainerSnapshot(NeumannProbe $probe, string $containerUid, int $ownerPlayerId): array
    src/Service/ProbeStorageService.php:916:    private function detachAdditionalContainerSnapshotLocked(NeumannProbe $probe, string $containerUid, int $ownerPlayerId): array
    src/Service/ProbeStorageService.php:983:                $this->items->delete($stored);
    src/Service/ProbeStorageService.php:986:        $this->items->delete($containerItem);
    src/Service/ProbeStorageService.php:995:    public function restoreDetachedContainerSnapshot(NeumannProbe $probe, array $snapshot): ?StorageContainer
    src/Service/ProbeStorageService.php:1018:        $restoredContainerItem = $this->items->create(
    src/Service/ProbeStorageService.php:1060:            $this->items->create(
    src/Service/ProbeStorageService.php:1077:    private function detachedContainerSnapshotAlreadyRestored(NeumannProbe $probe, string $sourceContainerUid, array $containerData): bool
            $this->pdo->prepare('INSERT INTO sector_storage_capacity_reservations(transfer_id,inventory_kind,inventory_id,amount) VALUES(?,?,?,?)')->execute([$transferId, $this->kind, (string) $this->id, $space]);
        }
    
        public function debit(int $transferId, int $actionId, array $resources, array $itemIds, string $now): void
        {
            foreach ($resources as $type => $amount) {
                $query = $this->pdo->prepare("UPDATE {$this->resourcesTable} SET amount=ROUND(amount-CAST(? AS DECIMAL(20,4)),4),reserved_amount=ROUND(reserved_amount-CAST(? AS DECIMAL(20,4)),4) WHERE {$this->resourceOwnerColumn}=? AND resource_type=? AND reserved_amount>=CAST(? AS DECIMAL(20,4)) AND amount>=CAST(? AS DECIMAL(20,4))
                    AND EXISTS (SELECT 1 FROM sector_storage_resource_reservations r WHERE r.transfer_id=? AND r.inventory_kind=?
                        AND r.inventory_id=? AND r.resource_type=? AND r.amount>=CAST(? AS DECIMAL(20,4)))");
                $query->execute([$amount, $amount, $this->id, $type, $amount, $amount, $transferId, $this->kind, (string) $this->id, $type, $amount]);
                if ($query->rowCount() !== 1) { throw new \RuntimeException('Reserved resource debit invariant violated.'); }
                // Remove full debits before updating partial ones (the remainder may equal the debit).
                $this->pdo->prepare('DELETE FROM sector_storage_resource_reservations WHERE transfer_id=? AND inventory_kind=? AND inventory_id=? AND resource_type=? AND amount=CAST(? AS DECIMAL(20,4))')->execute([$transferId, $this->kind, (string) $this->id, $type, $amount]);
                $this->pdo->prepare('UPDATE sector_storage_resource_reservations SET amount=ROUND(amount-CAST(? AS DECIMAL(20,4)),4) WHERE transfer_id=? AND inventory_kind=? AND inventory_id=? AND resource_type=? AND amount>CAST(? AS DECIMAL(20,4))')->execute([$amount, $transferId, $this->kind, (string) $this->id, $type, $amount]);
            }
            foreach (array_chunk($itemIds, 100) as $chunk) {
                $marks = implode(',', array_fill(0, count($chunk), '?'));
                $query = $this->pdo->prepare("DELETE FROM {$this->itemsTable} WHERE {$this->ownerColumn}=? AND {$this->reservationColumn}=? AND {$this->identityColumn} IN ($marks)");
                $query->execute([$this->id, $this->kind === 'ship' ? $actionId : $transferId, ...$chunk]);
                if ($query->rowCount() !== count($chunk)) { throw new \RuntimeException('Reserved item debit invariant violated.'); }
            }
            $this->touch();
        }
    
        public function credit(array $resources, array $items, string $now): void
        {
            foreach ($items as $item) {
                if ($item['type'] === \VonNeumannGame\Domain\ProbeItem::TYPE_RELIQUARY) {
                    (new \VonNeumannGame\Repository\ReliquaryRepository($this->pdo))->recordLocation(
                        $item['id'], $this->kind === 'container' ? 'onboard' : $this->kind, $this->probeId);
                }
            }
            foreach ($resources as $type => $amount) {
                $extraColumn = in_array($this->kind, ['ship','container'], true) ? ',updated_at' : '';
                $extraValue = in_array($this->kind, ['ship','container'], true) ? ',?' : '';
                $conflict = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
                    ? ' ON DUPLICATE KEY UPDATE amount=ROUND(amount+VALUES(amount),4)'
                    : " ON CONFLICT({$this->resourceOwnerColumn},resource_type) DO UPDATE SET amount=ROUND(amount+excluded.amount,4)";
                $this->pdo->prepare("INSERT INTO {$this->resourcesTable}({$this->resourceOwnerColumn},resource_type,amount,reserved_amount$extraColumn) VALUES(?,?,?,0$extraValue)$conflict")->execute([$this->id, $type, $amount, ...(in_array($this->kind, ['ship','container'], true) ? [$now] : [])]);
            }
            if (in_array($this->kind, ['container','detached'], true)) {
                $this->creditCanonicalItems($items, $now);
                $this->touch();
                return;
            }
            foreach (array_chunk($items, 80) as $chunk) {
                $params = [];
                foreach ($chunk as $item) { array_push($params, $this->id, $item['id'], $item['type'], $item['name'], $item['containerSpace'], json_encode($item['metadata'], JSON_THROW_ON_ERROR), $item['createdAt'], $now); }
                $this->pdo->prepare("INSERT INTO {$this->itemsTable}({$this->ownerColumn},public_id,type,name,container_space,metadata_json,created_at,updated_at) VALUES " . implode(',', array_fill(0, count($chunk), '(?,?,?,?,?,?,?,?)')))->execute($params);
            }
            $this->touch();
        }
    
        public function release(int $transferId, int $actionId, string $now): void
        {
            $query = $this->pdo->prepare('SELECT resource_type,amount FROM sector_storage_resource_reservations WHERE transfer_id=? AND inventory_kind=? AND inventory_id=? ORDER BY resource_type');
            $query->execute([$transferId, $this->kind, (string) $this->id]);
            foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
                'phase' => $warning->phase,
                'scheduledAt' => $warning->scheduledAt,
                'sector' => [
                    'relative' => $relativeSector,
                ],
                'createdAt' => $warning->createdAt,
                'updatedAt' => $warning->updatedAt,
                'readAt' => $warning->readAt,
                'resolvedAt' => $warning->resolvedAt,
            ];
    
            if ($warning->type === ProbeDamageWarning::TYPE_STORAGE_CONTAINER_BREAK) {
                $startsAtAdditionalContainers = $this->containerBreakThreshold($this->probes->findById($warning->probeId));
                $alert['container'] = [
                    'id' => $warning->containerId,
                    'label' => $warning->containerLabel,
                    'detachedObjectId' => $warning->objectId,
                ];
                $alert['risk'] = [
                    'percent' => $warning->riskPercent,
                    'additionalContainerCount' => $warning->additionalContainerCount,
                    'ruleStartsAtAdditionalContainers' => $startsAtAdditionalContainers,
                ];
                $when = $warning->phase === 'deceleration_start' ? 'arrival sector' : 'origin sector';
                $alert['message'] = 'Fragile storage warning: '
                    . ($warning->containerLabel !== '' ? $warning->containerLabel : 'Detached container')
                    . ' may break loose during this jump near the ' . $when
                    . ' (relative sector ' . $this->coordinateLabel($relativeSector) . '). Risk: '
                    . $this->percentLabel($warning->riskPercent)
                    . '. This can happen from ' . $startsAtAdditionalContainers . ' additional containers onward.';
            }
    
            if ($warning->type === ProbeDamageWarning::TYPE_INTELLIGENT_LIFE) {
                $planetName = $this->publicPlanetName(
                    $warning->containerLabel !== '' ? $warning->containerLabel : null,
                    $sector,
                    'Monde habite',
                );
                $alert['planet'] = [
                    'id' => $warning->objectId,
                $name = ProbeItem::canonicalNameForType($type) ?? $name;
                $exists = $this->pdo->prepare('SELECT COUNT(*) FROM probe_items WHERE uid = :uid');
                $exists->execute(['uid' => $uid]);
                if ((int) $exists->fetchColumn() > 0) {
                    throw new \RuntimeException('Probe item uid already exists.');
                }
                $stmt = $this->pdo->prepare(
                    'INSERT INTO probe_items
                     (uid, probe_id, storage_container_id, type, name, container_space, recipe, crafting_run_id,
                      crafted_by_manny_id, crafted_by_manny_name, crafted_at, fabricator, capacity_bonus,
                      restored_detached_container_source_uid, audit_metadata_json, created_at, updated_at)
                     VALUES (:uid, :probe_id, :storage_container_id, :type, :name, :container_space, :recipe, :crafting_run_id,
                      :crafted_by_manny_id, :crafted_by_manny_name, :crafted_at, :fabricator, :capacity_bonus,
                      :restored_detached_container_source_uid, :audit_metadata_json, :created_at, :updated_at)'
                );
                $stmt->execute([
                    'uid' => $uid,
                    'probe_id' => $probeId,
                    'storage_container_id' => $storageContainerId,
                    'type' => $type,
                    'name' => $name,
                    'container_space' => $containerSpace,
                    'created_at' => $now,
                    'updated_at' => $now,
                ] + ItemMetadataColumns::parameters($metadata));
    
                $id = (int) $this->pdo->lastInsertId();
                if ($type === ProbeItem::TYPE_RELIQUARY) {
                    $this->reliquaries()->recordLocation($uid, 'onboard', $probeId);
                }
                $this->touchContainers([$storageContainerId]);
                return $this->findById($id) ?? throw new \RuntimeException('Probe item creation failed.');
            });
        }
    
        public function saveStorageContainer(ProbeItem $item, ?int $storageContainerId): void
        {
            (new \VonNeumannGame\Database\StorageTransaction($this->pdo))->run(function () use ($item, $storageContainerId): void {
                $previous = $item->storageContainerId;
                $this->lockContainers([$previous, $storageContainerId]);
                $this->assertUnreserved($item);
                $item->storageContainerId = $storageContainerId;
                $item->updatedAt = gmdate('c');
                $stmt = $this->pdo->prepare(
                    'UPDATE probe_items SET storage_container_id = :storage_container_id, updated_at = :updated_at WHERE id = :id'
                );
                $stmt->execute([
                    'id' => $item->id,
                    'storage_container_id' => $storageContainerId,
                    'updated_at' => $item->updatedAt,
                ]);
                $this->touchContainers([$previous, $storageContainerId]);
            });
        }
    
        /**
         * @return array<ProbeItem>
         */
        public function findByProbeId(int $probeId): array
        {
            $stmt = $this->pdo->prepare('SELECT * FROM probe_items WHERE probe_id = :probe_id ORDER BY created_at ASC, id ASC');
            $stmt->execute(['probe_id' => $probeId]);
    src/Service/SchedulerService.php:22:    public const PROBE_STORAGE_CONTAINER_BREAK = 'probe.storage_container.break';
    src/Service/SchedulerService.php:193:            self::PROBE_STORAGE_CONTAINER_BREAK => $this->processProbeStorageContainerBreak($event),
    src/Service/SchedulerService.php:263:    private function processProbeStorageContainerBreak(ScheduledEvent $event): bool
    src/Service/SchedulerService.php:269:        $this->movementService->breakStorageContainerFromScheduledWarning($event->payload, $this->mannyService, $this->othersService);
    src/Service/ProbeMovementService.php:166:                $this->scheduledEvents?->cancelPending(SchedulerService::PROBE_STORAGE_CONTAINER_BREAK, 'probe_damage_warning', $warningId);
    src/Service/ProbeMovementService.php:723:        $startsAtAdditionalContainers = ProbeModel::containerBreakThreshold(
    src/Service/ProbeMovementService.php:728:        $message = 'Fragile external storage warning: from ' . $startsAtAdditionalContainers . ' additional containers onward, movement can break a container link. '
    src/Service/ProbeMovementService.php:733:        $warning = $this->damageWarnings->createStorageContainerBreakWarning(
    src/Service/ProbeMovementService.php:748:            SchedulerService::PROBE_STORAGE_CONTAINER_BREAK,
    src/Service/ProbeMovementService.php:768:    public function breakStorageContainerFromScheduledWarning(array $payload, ?MannyService $mannyService = null, ?OthersService $othersService = null): void
    src/Service/ProbeMovementService.php:775:            $this->probes->withProbeLock($probeId, fn() => $this->breakStorageContainerLocked($payload, $mannyService, $othersService));
    src/Service/ProbeMovementService.php:784:    private function breakStorageContainerLocked(array $payload, ?MannyService $mannyService, ?OthersService $othersService): void
    src/Service/ProbeMovementService.php:836:            'Detached storage container drifting after a movement stress break.',
    src/Service/ProbeMovementService.php:856:        $threshold = ProbeModel::containerBreakThreshold(
    ✓ • 0ms

## Activity

    $ sed -n '688,860p' src/Service/ProbeMovementService.php; sed -n '916,1078p' src/Service/ProbeStorageService.php; sed -n '438,488p' src/Service/MannyCargoService.php; rg -n 'TYPE_STORAGE_CONTAINER_BREAK' src/Domain/ProbeDamageWarning.php; rg -n 'restoreDetachedContainerSnapshot|deliverReservedDetachedContainer' src; rg -n 'detach|credit|transfer|custody|move' tests/Support/TransportApiTests.php | head -55
                    ],
                );
            }
        }
    
        private function scheduleFragileContainerLossIfNeeded(NeumannProbe $probe, ProbeMovement $movement, ?Player $player = null): void
        {
            if ($this->scheduledEvents === null || $this->storage === null || $this->damageWarnings === null) {
                return;
            }
    
            $containers = $this->storage->additionalContainerCandidates($probe);
            $count = count($containers);
            $risk = $this->fragileContainerLossRisk($probe, $count);
            if ($risk <= 0.0 || $containers === []) {
                return;
            }
            if ($this->deterministicFloat('fragile-container-loss-risk', $movement) >= $risk) {
                return;
            }
    
            $containers = array_values(array_filter($containers, fn(array $container): bool => $this->storage->canLoseContainerAccidentally($probe, $container['id'])));
            if ($containers === []) { return; }
    
            $containerIndex = min(
                count($containers) - 1,
                (int) floor($this->deterministicFloat('fragile-container-loss-container', $movement) * count($containers)),
            );
            $container = $containers[$containerIndex];
            $atOrigin = $this->deterministicFloat('fragile-container-loss-sector', $movement) < 0.5;
            $sector = $atOrigin ? $movement->origin : $movement->target;
            $phase = $atOrigin ? 'acceleration_end' : 'deceleration_start';
            $runAt = $atOrigin ? $movement->accelerationEndsAt : $movement->cruiseEndsAt;
            $objectId = SectorDetachedContainer::objectIdForContainer((string) $container['id']);
            $riskPercent = round($risk * 100, 2);
            $startsAtAdditionalContainers = ProbeModel::containerBreakThreshold(
                $probe->model,
                $this->hasReinforcedContainerCouplings($probe),
            );
            $sectorLabel = $this->publicMovementSectorLabel($sector, $player, $atOrigin ? 'movement origin sector' : 'movement target sector');
            $message = 'Fragile external storage warning: from ' . $startsAtAdditionalContainers . ' additional containers onward, movement can break a container link. '
                . 'This jump is expected to lose ' . (string) $container['label']
                . ' near ' . $sectorLabel
                . ' with a ' . $riskPercent . '% break risk.';
    
            $warning = $this->damageWarnings->createStorageContainerBreakWarning(
                $probe->id,
                $movement->id,
                $phase,
                $runAt,
                $sector,
                (string) $container['id'],
                (string) $container['label'],
                $objectId,
                $riskPercent,
                $count,
                $message,
            );
    
            $this->scheduledEvents->schedule(
                SchedulerService::PROBE_STORAGE_CONTAINER_BREAK,
                'probe_damage_warning',
                $warning->id,
                $runAt,
                [
                    'warningId' => $warning->id,
                    'probeId' => $probe->id,
                    'playerId' => $probe->playerId,
                    'movementId' => $movement->id,
                    'containerId' => (string) $container['id'],
                    'objectId' => $objectId,
                    'phase' => $phase,
                    'sector' => $sector->toArray(),
                ],
            );
        }
    
        /**
         * @param array<string, mixed> $payload
         */
        public function breakStorageContainerFromScheduledWarning(array $payload, ?MannyService $mannyService = null, ?OthersService $othersService = null): void
        {
            $probeId = (int) ($payload['probeId'] ?? 0);
            if ($probeId <= 0) { return; }
            $sector = $this->sectorFromPayload($payload['sector'] ?? null);
            if ($sector !== null) { $this->sectors?->getOrCreateSector($sector); }
            try {
                $this->probes->withProbeLock($probeId, fn() => $this->breakStorageContainerLocked($payload, $mannyService, $othersService));
            } catch (MannyActionException) {
                // The contents or protection may have changed since the warning.
                if ((int) ($payload['warningId'] ?? 0) > 0) {
                    $this->damageWarnings?->markResolved((int) $payload['warningId']);
                }
            }
        }
    
        private function breakStorageContainerLocked(array $payload, ?MannyService $mannyService, ?OthersService $othersService): void
        {
            if ($this->storage === null || $this->sectors === null) {
                return;
            }
    
            $probeId = (int) ($payload['probeId'] ?? 0);
            $containerId = (string) ($payload['containerId'] ?? '');
            $sector = $this->sectorFromPayload($payload['sector'] ?? null);
            if ($probeId <= 0 || $containerId === '' || $sector === null) {
                return;
            }
    
            $probe = $this->probes->findById($probeId);
            if ($probe === null) {
                return;
            }
    
            if (!$this->storage->canLoseContainerAccidentally($probe, $containerId)) {
                if ((int) ($payload['warningId'] ?? 0) > 0) { $this->damageWarnings?->markResolved((int) $payload['warningId']); }
                return;
            }
            $occupants = $this->storage->containerMannies($probe, $containerId);
            foreach ($occupants as $manny) {
                if ($manny->currentTask === Manny::TASK_PREPARING_MISSILE) {
                    ($othersService ?? throw new \LogicException('Missile cancellation requires the Others service.'))
                        ->cancelMannyMissilePreparation($manny);
                }
                ($mannyService ?? throw new \LogicException('Container loss requires the Manny service.'))
                    ->abandonMannyForContainerLoss($probe, $manny, $sector);
            }
            $snapshot = $this->storage->detachAdditionalContainerSnapshot($probe, $containerId, (int) ($payload['playerId'] ?? $probe->playerId));
    
            $containerData = is_array($snapshot['container'] ?? null) ? $snapshot['container'] : [];
            $object = new SectorDetachedContainer(
                (string) ($payload['objectId'] ?? SectorDetachedContainer::objectIdForContainer((string) ($snapshot['sourceContainerId'] ?? $containerId))),
                (string) ($containerData['label'] ?? 'Detached storage container'),
                SectorDetachedContainer::MODE_DRIFTING,
                (int) ($snapshot['ownerProbeId'] ?? $probe->id),
                (int) ($snapshot['ownerPlayerId'] ?? $probe->playerId),
                null,
                null,
                (float) ($containerData['capacity'] ?? 0.0),
                ProbeInventory::CAPACITY_UNIT,
                gmdate('c'),
                $snapshot + [
                    'mode' => SectorDetachedContainer::MODE_DRIFTING,
                    'sector' => $sector->toArray(),
                    'movementDamageWarningId' => (int) ($payload['warningId'] ?? 0),
                    'movementId' => (int) ($payload['movementId'] ?? 0),
                    'phase' => (string) ($payload['phase'] ?? ''),
                ],
                'Detached storage container drifting after a movement stress break.',
            );
    
            $sectorContent = $this->sectors->getOrCreateSector($sector);
            if (!$sectorContent->replaceObject($object)) {
                $sectorContent->addObject($object);
            }
            $this->sectors->saveDetachedContainerChanges($sectorContent);
            foreach ($occupants as $manny) {
                ($this->mannies ?? throw new \LogicException('Manny repository required.'))->putInDetachedContainer(
                    $manny, $object->getId(), Config::float($this->gameplayConfig, 'manny.containerSpace', Manny::CONTAINER_SPACE),
                );
            }
            if ($this->damageWarnings !== null && (int) ($payload['warningId'] ?? 0) > 0) {
                $this->damageWarnings->markResolved((int) $payload['warningId']);
            }
        }
    
        private function fragileContainerLossRisk(NeumannProbe $probe, int $additionalContainerCount): float
        {
            $threshold = ProbeModel::containerBreakThreshold(
                $probe->model,
                $this->hasReinforcedContainerCouplings($probe),
            );
    
        private function detachAdditionalContainerSnapshotLocked(NeumannProbe $probe, string $containerUid, int $ownerPlayerId): array
        {
            $this->containers->lockForMannyPlacement($probe->id);
            $this->ensureProbeStorage($probe);
            if ($containerUid === StorageContainer::CORE_UID) {
                throw new MannyActionException(422, 'storage_container_not_detachable', 'The probe core storage cannot be detached.');
            }
    
            $container = $this->containers->findByUidForProbe($probe->id, $containerUid)
                ?? throw new MannyActionException(404, 'invalid_storage_container', 'Storage container not found.');
            if ($container->kind !== StorageContainer::KIND_CONTAINER || !str_starts_with($container->uid, 'container-')) {
                throw new MannyActionException(422, 'storage_container_not_detachable', 'Only additional storage containers can be detached.');
            }
    
            $this->containers->assertNoStorageTransfer($container->id);
            foreach ($this->mannies->findCargoReservationsByProbeId($probe->id) as $reservation) {
                if (
                    $reservation['containerId'] === $container->id
                    && $reservation['space'] > self::EPSILON
                ) {
                    throw new MannyActionException(
                        409,
                        'storage_container_reserved',
                        'This storage container has space reserved for an active crafting output and cannot be detached.',
                    );
                }
            }
    
            $containerItemUid = substr($container->uid, strlen('container-'));
            $containerItem = $this->items->findByUidForProbe($probe->id, $containerItemUid)
                ?? throw new MannyActionException(422, 'storage_container_not_detachable', 'The backing additional container item is missing.');
            if ($containerItem->type !== ProbeItem::TYPE_ADDITIONAL_CONTAINER) {
                throw new MannyActionException(422, 'storage_container_not_detachable', 'Only additional storage containers can be detached.');
            }
    
            $items = [];
            foreach ($this->items->findByProbeId($probe->id) as $item) {
                if ($item->storageContainerId !== $container->id || $item->uid === $containerItem->uid) {
                    continue;
                }
                if ($item->type === ProbeItem::TYPE_ADDITIONAL_CONTAINER) {
                    throw new MannyActionException(422, 'storage_container_not_detachable', 'Nested additional containers cannot be detached.');
                }
                $items[] = $this->probeItemPayload($item);
            }
    
            foreach ($this->mannies->findByProbeId($probe->id) as $manny) {
                if ($manny->isOnProbe() && $manny->storageContainerId === $container->id) {
                    throw new MannyActionException(422, 'storage_container_not_detachable', 'Move Mannies out of this container before detaching it.');
                }
            }
    
            $resources = $this->containers->resourceAmounts($container->id);
            $snapshot = [
                'sourceContainerId' => $container->uid,
                'ownerProbeId' => $probe->id,
                'ownerPlayerId' => $ownerPlayerId,
                'container' => $container->toArray(),
                'containerItem' => $this->probeItemPayload($containerItem),
                'resources' => $resources,
                'items' => $items,
                'detachedAt' => gmdate('c'),
            ];
    
            foreach ($items as $item) {
                $stored = $this->items->findByUidForProbe($probe->id, (string) $item['uid']);
                if ($stored !== null) {
                    $this->items->delete($stored);
                }
            }
            $this->items->delete($containerItem);
            $this->containers->delete($container);
    
            return $snapshot;
        }
    
        /**
         * @param array<string, mixed> $snapshot
         */
        public function restoreDetachedContainerSnapshot(NeumannProbe $probe, array $snapshot): ?StorageContainer
        {
            $this->ensureProbeStorage($probe);
            $containerData = is_array($snapshot['container'] ?? null) ? $snapshot['container'] : [];
            $containerItemData = is_array($snapshot['containerItem'] ?? null) ? $snapshot['containerItem'] : [];
            $sourceContainerUid = (string) ($snapshot['sourceContainerId'] ?? $containerData['id'] ?? '');
            $sourceItemUid = (string) ($containerItemData['uid'] ?? ($sourceContainerUid !== '' && str_starts_with($sourceContainerUid, 'container-') ? substr($sourceContainerUid, 10) : ''));
            if ($sourceContainerUid === '' || $sourceItemUid === '') {
                throw new MannyActionException(422, 'detached_container_not_recoverable', 'Detached container data is incomplete.');
            }
            if ($this->detachedContainerSnapshotAlreadyRestored($probe, $sourceContainerUid, $containerData)) {
                return null;
            }
            $itemUid = null;
            if (
                $this->items->findByUidForProbe($probe->id, $sourceItemUid) === null
                && $this->containers->findByUidForProbe($probe->id, 'container-' . $sourceItemUid) === null
            ) {
                $itemUid = $sourceItemUid;
            }
    
            $itemContainer = $this->placeUnit($probe, ProbeItem::TYPE_ADDITIONAL_CONTAINER, (float) ($containerItemData['containerSpace'] ?? 0.0))
                ?? throw new MannyActionException(422, 'insufficient_cargo_capacity', 'Insufficient probe cargo capacity to attach this container.');
            $restoredContainerItem = $this->items->create(
                $probe->id,
                ProbeItem::TYPE_ADDITIONAL_CONTAINER,
                (string) ($containerItemData['name'] ?? ProbeItem::ADDITIONAL_CONTAINER_NAME),
                round(max(0.0, (float) ($containerItemData['containerSpace'] ?? 0.0)), 4),
                (is_array($containerItemData['metadata'] ?? null) ? $containerItemData['metadata'] : []) + [
                    'restoredDetachedContainerSourceUid' => $sourceContainerUid,
                ],
                $itemContainer->id,
                $itemUid,
            );
            $containerUid = 'container-' . $restoredContainerItem->uid;
    
            $rules = is_array($containerData['rules'] ?? null) ? $containerData['rules'] : [];
            $restoredContainer = $this->containers->createDetachedRestoredContainer(
                $probe->id,
                $containerUid,
                (string) ($containerData['label'] ?? 'Container'),
                (int) ($containerData['sortOrder'] ?? 1),
                (float) ($containerData['capacity'] ?? 0.0),
                is_array($rules['priority'] ?? null) ? $rules['priority'] : [],
                is_array($rules['exclusion'] ?? null) ? $rules['exclusion'] : [],
                is_array($rules['strictExclusion'] ?? null) ? $rules['strictExclusion'] : [],
            );
    
            $resources = is_array($snapshot['resources'] ?? null) ? $snapshot['resources'] : [];
            foreach ($resources as $type => $amount) {
                if ((float) $amount > 0.0) {
                    $this->containers->setResourceAmount($restoredContainer->id, (string) $type, (float) $amount);
                }
            }
    
            $items = is_array($snapshot['items'] ?? null) ? $snapshot['items'] : [];
            foreach ($items as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $type = (string) ($item['type'] ?? '');
                if ($type === '') {
                    continue;
                }
                $uid = trim((string) ($item['uid'] ?? ''));
                $this->items->create(
                    $probe->id,
                    $type,
                    (string) ($item['name'] ?? $type),
                    round(max(0.0, (float) ($item['containerSpace'] ?? 0.0)), 4),
                    is_array($item['metadata'] ?? null) ? $item['metadata'] : [],
                    $restoredContainer->id,
                    $uid !== '' ? $uid : null,
                );
            }
    
            return $restoredContainer;
        }
    
        /**
         * @param array<string, mixed> $containerData
         */
        private function detachedContainerSnapshotAlreadyRestored(NeumannProbe $probe, string $sourceContainerUid, array $containerData): bool
        {
        public function deliverReservedDetachedContainer(NeumannProbe $probe, array $payload, Manny $manny): void
        {
            $reserved = $this->reservedDetachedContainerPayloadFrom($payload);
            if ($reserved === null) {
                return;
            }
    
            $object = $this->sectors->reservedDetachedContainer($reserved['objectId'], $manny->id);
            if (!$object instanceof SectorDetachedContainer) {
                return;
            }
            $occupants = $this->mannies->findInDetachedContainer($object->getId(), lock: true);
            if (isset($reserved['mannyId'])) {
                foreach ($occupants as $occupant) {
                    if ($occupant->uid !== $reserved['mannyId']) { continue; }
                    $this->adoptContainerManny($probe, $occupant, $object->getId());
                    if (!$this->storage->placeMannyOnProbe($probe, $occupant)) {
                        throw new MannyActionException(422, 'insufficient_cargo_capacity', 'No room for the recovered Manny.');
                    }
                    $this->mannies->save($occupant);
                    $this->sectors->releaseDetachedContainerReservation($object->getId(), $manny->id);
                    return;
                }
                throw new MannyActionException(404, 'manny_not_found', 'The reserved Manny is no longer inside the container.');
            }
            $snapshot = $object->getPayload();
            $attached = $this->storage->restoreDetachedContainerSnapshot($probe, $snapshot);
            if ($attached === null && $occupants !== []) { throw new \LogicException('Occupied container restoration must produce attached storage.'); }
            foreach ($occupants as $occupant) {
                $this->adoptContainerManny($probe, $occupant, $object->getId());
                $occupant->storageContainerId = $attached->id;
                $this->mannies->save($occupant);
            }
            $this->sectors->deleteDetachedContainer($object->getId());
        }
    
        private function adoptContainerManny(NeumannProbe $probe, Manny $manny, string $objectId): void
        {
            if ($manny->probeId !== null || $manny->locationType !== Manny::LOCATION_DETACHED_CONTAINER) {
                throw new \LogicException('Container occupant is not abandoned.');
            }
            $this->mannies->removeFromDetachedContainer($manny, $objectId);
            $manny->name = $this->uniqueMannyNameForProbe($probe, $manny->name, $manny->id);
            $manny->probeId = $probe->id;
            $manny->locationType = Manny::LOCATION_PROBE;
            $manny->sector = null;
            $this->clearTask($manny);
        }
    
        public function reservedSalvageItemPayload(Manny $manny): ?array
        {
    9:    public const TYPE_STORAGE_CONTAINER_BREAK = 'storage_container_break';
    src/Service/MannyCargoService.php:145:        $this->deliverReservedDetachedContainer($probe, $resultPayload, $manny);
    src/Service/MannyCargoService.php:438:    public function deliverReservedDetachedContainer(NeumannProbe $probe, array $payload, Manny $manny): void
    src/Service/MannyCargoService.php:464:        $attached = $this->storage->restoreDetachedContainerSnapshot($probe, $snapshot);
    src/Service/ProbeStorageService.php:995:    public function restoreDetachedContainerSnapshot(NeumannProbe $probe, array $snapshot): ?StorageContainer
    src/Service/Manny/ReturningTaskHandler.php:17:     * @param \Closure(NeumannProbe, Manny, array<string, mixed>): void $deliverReservedDetachedContainer
    src/Service/Manny/ReturningTaskHandler.php:31:        private readonly \Closure $deliverReservedDetachedContainer,
    src/Service/Manny/ReturningTaskHandler.php:62:        ($this->deliverReservedDetachedContainer)($probe, $manny, $manny->taskPayload);
    src/Service/Manny/DetachStorageContainerTaskHandler.php:31:     * @param \Closure(NeumannProbe, array<string, mixed>): void $restoreDetachedContainerSnapshot
    src/Service/Manny/DetachStorageContainerTaskHandler.php:53:        private readonly \Closure $restoreDetachedContainerSnapshot,
    src/Service/Manny/DetachStorageContainerTaskHandler.php:180:            ($this->restoreDetachedContainerSnapshot)($targetProbe, $snapshot);
    src/Service/MannyService.php:241:                $this->storage->restoreDetachedContainerSnapshot($probe, $snapshot);
    src/Service/MannyService.php:556:                $this->cargo->deliverReservedDetachedContainer($probe, $payload, $manny);
    src/Service/MannyService.php:1641:                $this->storage->restoreDetachedContainerSnapshot($probe, $snapshot);
    src/Service/MannyService.php:1651:                $this->storage->restoreDetachedContainerSnapshot($probe, $snapshot);
    src/Service/MannyService.php:1755:                $this->storage->restoreDetachedContainerSnapshot($probe, $snapshot);
    src/Service/MannyService.php:1760:                $this->storage->restoreDetachedContainerSnapshot($probe, $snapshot);
    src/Service/MannyService.php:2210:        $this->cargo->deliverReservedDetachedContainer($probe, $manny->taskPayload, $manny);
    src/Service/MannyService.php:2318:        $this->cargo->deliverReservedDetachedContainer($probe, $manny->taskPayload, $manny);
    57:        && $resumed['elapsed']===$paused['elapsed'], 'same sector custody resumes elapsed time');
    60:    $test->assertEquals(0,(int)$value('SELECT count(*) FROM others_interventions'),'stale custody event ignored');
    114:    $test->assertEquals(409,$api->handle('DELETE',"/api/others/ships/$ship/move",$headers)->status,'withdrawal cannot be cancelled');
    123:    $test->assertEquals(0,(int)$value("SELECT count(*) FROM scheduled_events WHERE entity_type='others_action'"),'purge removes departure events');
    ✓ • 0ms

## Activity

    $ ssh -i /home/gnieark/id_tempkeylnmp -o BatchMode=yes -o ConnectTimeout=6 root@192.168.100.20 'set -eu; cd /var/www/neumann-probe.tinad.fr; date -Is
        runuser -u www-data -- php <<'\''VNG'\''
        <?php
        require '\''vendor/autoload.php'\'';
        $f=new VonNeumannGame\AppFactory(getcwd());
        $p=$f->pdo();
        $p->exec('\''START TRANSACTION READ ONLY'\'');
        foreach (["SELECT m.id,m.status,m.preparation_ends_at,m.acceleration_ends_at,m.cruise_ends_at,m.arrival_at FROM probe_movements m WHERE probe_id=700 ORDER BY m.id DESC LIMIT 2",
        "SELECT w.id,w.movement_id,w.phase,w.container_label,w.scheduled_at,w.risk_percent,w.additional_container_count,w.status,w.resolved_at,e.status event_status,EXISTS(SELECT 1 FROM storage_containers sc JOIN probe_items i ON i.storage_container_id=sc.id WHERE sc.probe_id=w.probe_id AND sc.uid=w.container_id AND i.type='\''ancestral_reliquary'\'') AS has_reliquary,EXISTS(SELECT 1 FROM detached_storage_containers dc WHERE dc.object_id=w.object_id) AS detached FROM probe_damage_warnings w LEFT JOIN scheduled_events e ON e.entity_id=w.id AND e.entity_type='\''probe_damage_warning'\'' AND e.type='\''probe.storage_container.break'\'' WHERE w.probe_id=700 AND w.type='\''storage_container_break'\'' ORDER BY w.id DESC LIMIT 2",
        "SELECT d.status,i.probe_id,sc.label,sc.kind,dc.container_label AS detached_container,dc.mode, s.started_at,s.elapsed,s.milestone FROM reliquary_deliveries d LEFT JOIN probe_items i ON i.uid=d.item_uid LEFT JOIN storage_containers sc ON sc.id=i.storage_container_id LEFT JOIN detached_storage_container_items di ON di.uid=d.item_uid LEFT JOIN detached_storage_containers dc ON dc.object_id=di.container_object_id LEFT JOIN reliquary_transport_stays s ON s.current_delivery=d.id WHERE d.id=1",
        "SELECT location_kind,probe_id,created_at FROM reliquary_custody WHERE delivery_id=1 ORDER BY id DESC LIMIT 3"] as $q)echo json_encode($p->query($q)->fetchAll()),PHP_EOL;
        $p->rollBack();
        VNG
        sha256sum src/Service/ProbeStorageService.php src/Repository/ReliquaryRepository.php src/Service/ProbeMovementService.php'
    2026-12-31T15:08:23+01:00
    [{"id":261410,"status":"arrived","preparation_ends_at":"2026-12-31T13:04:39+00:00","acceleration_ends_at":"2026-12-31T13:14:39+00:00","cruise_ends_at":"2026-12-31T13:29:39+00:00","arrival_at":"2026-12-31T13:39:39+00:00"},{"id":3365,"status":"arrived","preparation_ends_at":"2026-07-18T10:22:22+00:00","acceleration_ends_at":"2026-07-18T10:42:22+00:00","cruise_ends_at":"2026-07-18T11:12:22+00:00","arrival_at":"2026-07-18T11:32:22+00:00"}]
    []
    [{"status":"active","probe_id":700,"label":"Sonde","kind":"probe","detached_container":null,"mode":null,"started_at":1798725783,"elapsed":0,"milestone":0}]
    [{"location_kind":"onboard","probe_id":700,"created_at":"2026-12-31T13:55:34+00:00"},{"location_kind":"reserved","probe_id":700,"created_at":"2026-12-31T13:50:34+00:00"},{"location_kind":"drifting","probe_id":null,"created_at":"2026-12-31T13:49:57+00:00"}]
    2ee3b4b9c0fe5feb3310ca1ba1298db28f7b14545c296298094126542b6bf7a4  src/Service/ProbeStorageService.php
    a7b9887cfa4ddaecd274be358eca52034dfc455d649399f2bdeb9ffb38d58156  src/Repository/ReliquaryRepository.php
    eaab19eae3eeda826cc54088e59565ed01fad7721ffb7a4f7df3f2fc95542a98  src/Service/ProbeMovementService.php
    ✓ • 141ms

## Activity

    $ ssh -i /home/gnieark/id_tempkeylnmp -o BatchMode=yes -o ConnectTimeout=6 root@192.168.100.20 'set -eu; cd /var/www/neumann-probe.tinad.fr; date -Is
        runuser -u www-data -- php <<'\''VNG'\''
        <?php
        require '\''vendor/autoload.php'\'';
        $p=(new VonNeumannGame\AppFactory(getcwd()))->pdo();
        $p->exec('\''START TRANSACTION READ ONLY'\'');
        foreach (["SELECT p.id,p.status,(u.default_probe_id=p.id) AS is_default,m.id movement,m.started_at,m.status AS move_status,m.arrival_at FROM neumann_probes p JOIN players u ON u.id=p.player_id LEFT JOIN probe_movements m ON m.probe_id=p.id WHERE u.id=(SELECT player_id FROM neumann_probes WHERE id=700) ORDER BY m.id DESC LIMIT 5",
        "SELECT w.probe_id,w.movement_id,w.phase,w.container_label,w.scheduled_at,w.risk_percent,w.additional_container_count,w.status,w.resolved_at,e.status event_status FROM probe_damage_warnings w LEFT JOIN scheduled_events e ON e.entity_id=w.id AND e.entity_type='\''probe_damage_warning'\'' AND e.type='\''probe.storage_container.break'\'' JOIN neumann_probes p ON p.id=w.probe_id WHERE p.player_id=(SELECT player_id FROM neumann_probes WHERE id=700) AND w.type='\''storage_container_break'\'' ORDER BY w.id DESC LIMIT 4",
        "SELECT p.id,p.status,c.kind,c.label, c.uid='\''probe-core'\'' AS core FROM probe_items i JOIN storage_containers c ON i.storage_container_id=c.id JOIN neumann_probes p ON p.id=i.probe_id WHERE i.probe_id=700 AND i.type='\''ancestral_reliquary'\''"] as $q)echo json_encode($p->query($q)->fetchAll()),PHP_EOL;
        $p->rollBack();
        VNG'
    2026-12-31T15:08:35+01:00
    [{"id":546,"status":"preparing","is_default":0,"movement":262317,"started_at":"2026-12-31T14:04:21+00:00","move_status":"preparing","arrival_at":"2026-12-31T14:44:21+00:00"},{"id":700,"status":"idle","is_default":1,"movement":261410,"started_at":"2026-12-31T12:59:39+00:00","move_status":"arrived","arrival_at":"2026-12-31T13:39:39+00:00"},{"id":546,"status":"preparing","is_default":0,"movement":18236,"started_at":"2026-09-18T07:21:35+00:00","move_status":"cancelled","arrival_at":"2026-09-18T08:01:35+00:00"},{"id":546,"status":"preparing","is_default":0,"movement":5487,"started_at":"2026-08-01T20:15:41+00:00","move_status":"arrived","arrival_at":"2026-08-01T20:55:41+00:00"},{"id":546,"status":"preparing","is_default":0,"movement":5471,"started_at":"2026-08-01T17:42:57+00:00","move_status":"arrived","arrival_at":"2026-08-01T18:22:57+00:00"}]
    [{"probe_id":546,"movement_id":262317,"phase":"deceleration_start","container_label":"Container 13","scheduled_at":"2026-12-31T14:34:21+00:00","risk_percent":10,"additional_container_count":5,"status":"read","resolved_at":null,"event_status":"pending"}]
    [{"id":700,"status":"idle","kind":"probe","label":"Sonde","core":1}]
    ✓ • 122ms

## Assistant

**L’alerte concerne la sonde 546, pas la 700.** Le saut de la 546 a commencé à 15 h 04 et le détachement du « Container 13 » est programmé à 15 h 34 (heure de Paris), côté arrivée. La 700 est à l’arrêt avec le Reliquaire dans sa soute centrale, à l’abri de ce type de rupture. Je n’ai modifié aucun ordre.

## Activity

    $ sha256sum src/Service/ProbeStorageService.php src/Repository/ReliquaryRepository.php src/Service/ProbeMovementService.php; sed -n '1283,1345p' src/Service/MannyService.php; rg -n 'function (canLoseContainerAccidentally|additionalContainerCandidates)' src/Service/ProbeStorageService.php -A47; sed -n '1,74p' tests/Support/TransportApiTests.php; rg -n -i 'recover.*(another|foreign|other player)|other player.*container|recover.*owner|other.*recover.*detached|reliquary.*detached|detached.*reliquary' tests docs/openapi.yaml | head -42; rg -n 'transportTransition' src/Service; rg -n 'function .*([Rr]ecover|[Ss]alvage).*|[oO]wnerPlayerId' src/Sector/SectorDetachedContainer.php
    2ee3b4b9c0fe5feb3310ca1ba1298db28f7b14545c296298094126542b6bf7a4  src/Service/ProbeStorageService.php
    a7b9887cfa4ddaecd274be358eca52034dfc455d649399f2bdeb9ffb38d58156  src/Repository/ReliquaryRepository.php
    eaab19eae3eeda826cc54088e59565ed01fad7721ffb7a4f7df3f2fc95542a98  src/Service/ProbeMovementService.php
    
        public function startRecoverDetachedContainer(NeumannProbe $probe, string $uid, string $objectId, ?string $mannyId = null): Manny
        {
            return $this->withMannyOrder($probe, $uid,
                fn(NeumannProbe $lockedProbe): Manny => $this->startRecoverDetachedContainerLocked($lockedProbe, $uid, $objectId, $mannyId),
            );
        }
    
        private function startRecoverDetachedContainerLocked(NeumannProbe $probe, string $uid, string $objectId, ?string $mannyId): Manny
        {
            $this->ensureProbeAcceptsMannyOrders($probe);
            $manny = $this->refreshMannyState($this->requiredManny($probe, $uid), $probe);
            $this->ensureMannyInRange($manny, $probe);
            $this->ensureMannyIdle($manny);
            $this->refreshOtherMannyStates($probe, $manny);
    
            $sector = $this->sectors->getOrCreateSector($probe->currentSector);
            $target = $sector->findObjectById($objectId);
            if (!$target instanceof SectorDetachedContainer) {
                $target = $sector->findHiddenDetachedContainerById($objectId);
            }
            if (!$target instanceof SectorDetachedContainer) {
                throw new MannyActionException(404, 'detached_container_not_found', 'Detached storage container not found.');
            }
    
            if ($mannyId !== null && !$this->mannies->hasInspectedContainer($objectId, $probe->playerId)) {
                throw new MannyActionException(404, 'manny_not_found', 'Inspect the container to select an abandoned Manny inside it.');
            }
            $reservedDetachedContainer = $this->cargo->reserveDetachedContainerForSalvage($probe, $manny, $target);
            if ($mannyId !== null) {
                $occupants = $this->mannies->findInDetachedContainer($objectId, lock: true);
                if (!array_filter($occupants, static fn(Manny $occupant): bool => $occupant->uid === $mannyId)) {
                    throw new MannyActionException(404, 'manny_not_found', 'The Manny is no longer inside this container.');
                }
                $reservedDetachedContainer['mannyId'] = $mannyId;
            }
            $this->recallMiningManniesTargetingDetachedContainers([$objectId], 'target_container_recovered', $manny->id);
            $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
            $salvageSeconds = $this->salvageSeconds();
            $manny->locationType = Manny::LOCATION_SECTOR;
            $manny->sector = $probe->currentSector;
            $manny->currentTask = Manny::TASK_SALVAGE;
            $manny->taskStartedAt = $now->format('c');
            $manny->taskEndsAt = $now->modify('+' . $salvageSeconds . ' seconds')->format('c');
            $manny->taskPayload = [
                'objectId' => $objectId,
                'durationSeconds' => $salvageSeconds,
                'target' => $this->cargo->salvageTargetArray($target),
                'result' => 'pending',
                'reservedDetachedContainer' => $reservedDetachedContainer,
            ];
            $this->storage->releaseMannyFromStorage($manny);
            $this->removeMannyFromSector($manny);
            $this->mannies->save($manny);
    
            return $this->requiredManny($probe, $uid);
        }
    
        /**
         * @param list<string> $containerIds
         */
        public function recallMiningManniesTargetingDetachedContainers(
            array $containerIds,
    400:    public function additionalContainerCandidates(NeumannProbe $probe): array
    401-    {
    402-        $this->ensureProbeStorage($probe);
    403-        $candidates = [];
    404-        foreach ($this->containers->findByProbeId($probe->id) as $container) {
    405-            if ($container->kind !== StorageContainer::KIND_CONTAINER || !str_starts_with($container->uid, 'container-')) {
    406-                continue;
    407-            }
    408-            $candidates[] = [
    409-                'id' => $container->uid,
    410-                'label' => $container->label,
    411-                'sortOrder' => $container->sortOrder,
    412-                'capacity' => $container->capacity,
    413-            ];
    414-        }
    415-
    416-        return $candidates;
    417-    }
    418-
    419-    public function additionalContainerCount(NeumannProbe $probe): int
    420-    {
    421-        return count($this->additionalContainerCandidates($probe));
    422-    }
    423-
    424-    /** The last occupied attached container is protected, including when other Mannies are outside. */
    425:    public function canLoseContainerAccidentally(NeumannProbe $probe, string $containerUid): bool
    426-    {
    427-        $containers = $this->containers->findByProbeId($probe->id);
    428-        $target = $this->containerByUid($containers, $containerUid);
    429-        if ($target === null || $target->kind !== StorageContainer::KIND_CONTAINER) { return false; }
    430-        $attachedIds = array_fill_keys(array_map(static fn(StorageContainer $c): int => $c->id, $containers), true);
    431-        $hasOccupants = false;
    432-        foreach ($this->mannies->findInventoryProjectionsByProbeId($probe->id) as $manny) {
    433-            if (!$manny->isOnProbe() || !isset($attachedIds[$manny->storageContainerId])) { continue; }
    434-            if ($manny->storageContainerId !== $target->id) { return true; }
    435-            $hasOccupants = true;
    436-        }
    437-        return !$hasOccupants;
    438-    }
    439-
    440-    /** @return list<Manny> */
    441-    public function containerMannies(NeumannProbe $probe, string $containerUid): array
    442-    {
    443-        $container = $this->containers->findByUidForProbe($probe->id, $containerUid);
    444-        return $container === null ? [] : array_values(array_filter(
    445-            $this->mannies->findByProbeId($probe->id),
    446-            static fn(Manny $manny): bool => $manny->isOnProbe() && $manny->storageContainerId === $container->id,
    447-        ));
    448-    }
    449-
    450-    public function updateContainerRules(NeumannProbe $probe, string $containerUid, array $priority, array $exclusion, array $strictExclusion): array
    451-    {
    452-        $this->ensureProbeStorage($probe);
    453-        $container = $this->containers->findByUidForProbe($probe->id, $containerUid)
    454-            ?? throw new MannyActionException(404, 'storage_container_not_found', 'Storage container not found.');
    455-        $container = $this->containers->updateRules(
    456-            $container,
    457-            $this->normalizedFilter($priority),
    458-            $this->normalizedFilter($exclusion),
    459-            $this->normalizedFilter($strictExclusion),
    460-        );
    461-        $used = $this->usedCapacityByContainer($probe, [$container], $this->mannies->findByProbeId($probe->id), $this->items->findByProbeId($probe->id));
    462-
    463-        return $container->toArray((float) ($used[$container->id] ?? 0.0));
    464-    }
    465-
    466-    /**
    467-     * @return array<string, mixed>
    468-     */
    469-    public function renameContainer(NeumannProbe $probe, string $containerUid, string $label): array
    470-    {
    471-        $this->ensureProbeStorage($probe);
    472-        $container = $this->containers->findByUidForProbe($probe->id, $containerUid)
    <?php
    declare(strict_types=1);
    
    use VonNeumannGame\AppFactory;
    use VonNeumannGame\Database\StorageTransaction;
    use VonNeumannGame\Domain\ProbeItem;
    use VonNeumannGame\Repository\{ApiKeyRepository, NeumannProbeRepository, OthersRepository, PlayerRepository, ProbeItemRepository, ReliquaryRepository};
    use VonNeumannGame\Sector\{SectorCoordinates, SectorContent, SectorFileRepository, SectorGrid};
    
    (function () use ($test,$tmp) {
        $root = "$tmp/transport";
        mkdir("$root/config",0700,true);
        $risk = ['enabled'=>true,'intervalSeconds'=>21600,'probabilityPercent'=>100,'cooldownSeconds'=>86400];
        foreach (['app'=>['worldSeed'=>'transport','universePath'=>'universe'],'universe'=>[],
            'gameplay'=>['intelligentLife'=>['scenarios'=>['ancestral_reliquary'=>['transport'=>$risk]]]],
            'redis'=>['rateLimit'=>['enabled'=>false]],'database'=>['driver'=>'sqlite','path'=>'game.sqlite']] as $name=>$data) {
            file_put_contents("$root/config/$name.json",json_encode($data));
        }
        $factory = new AppFactory($root);
        $db = $factory->pdo(initializeSchema:true);
        $db->exec('PRAGMA foreign_keys=ON');
        $players = new PlayerRepository($db);
        $owner = $players->createPlayer('system',null,null,new SectorCoordinates(20,22,10));
        $players->setOthersControl($owner->id,true);
        $db->exec("INSERT INTO system_accounts VALUES('others_missions',{$owner->id})");
        $sender = $players->createPlayer('sender',null);
        $carrier = $players->createPlayer('carrier',null);
        $source = new SectorCoordinates(100,100,0);
        $files = new SectorFileRepository("$root/universe");
        foreach ([$source,...(new SectorGrid())->getNeighbors($source)] as $sector) { $files->save(new SectorContent($sector)); }
        $probe = (new NeumannProbeRepository($db))->createForPlayer($carrier->id,'carrier',$source);
        $deliveries = new ReliquaryRepository($db);
        $deliveries->register($source,'reliquary-world-test',new SectorCoordinates(120,100,0),'reliquary-world-target');
        $uid = 'itm_'.bin2hex(random_bytes(12));
        (new StorageTransaction($db))->run(fn()=>$deliveries->launch(1,$sender->id,$uid));
        (new ProbeItemRepository($db))->create($probe->id,ProbeItem::TYPE_RELIQUARY,'object',0.05,uid:$uid);
        $value = fn($sql)=>$db->query($sql)->fetchColumn();
        $test->assertEquals(1,(int)$value("SELECT count(*) FROM probe_messages WHERE recipient_probe_id=$probe->id"),'planet informs new local carrier');
        $scheduler = $factory->schedulerService($db);
        $scheduler->processDueEvents();
        $test->assertEquals(0,(int)$value('SELECT count(*) FROM others_interventions'),'no risk on boarding');
        $advance = function (int $hours) use ($db,$scheduler) {
            $db->exec('UPDATE reliquary_transport_stays SET started_at='.(time()-3600*$hours));
            $db->exec("UPDATE scheduled_events SET run_at='2001-01-01' WHERE type='reliquary.transport_risk' AND status='pending'");
            $scheduler->processDueEvents();
        };
        $stay = fn()=> $db->query('SELECT * FROM reliquary_transport_stays WHERE current_delivery=1')->fetch(PDO::FETCH_ASSOC);
        $prior = $stay();
        $db->exec('UPDATE reliquary_transport_stays SET started_at='.(time()-20400));
        $items = new ProbeItemRepository($db);
        $items->delete($items->findByUidForProbe($probe->id,$uid),'drifting');
        $paused = $stay();
        $test->assert($paused['started_at'] === null && $paused['elapsed'] >= 20400, 'outside cargo pauses after 5h40');
        $items->create($probe->id,ProbeItem::TYPE_RELIQUARY,'object',0.05,uid:$uid);
        $resumed = $stay();
        $test->assert($resumed['id']===$prior['id'] && $resumed['revision']>$prior['revision']
            && $resumed['elapsed']===$paused['elapsed'], 'same sector custody resumes elapsed time');
        $test->assertEquals(1,(int)$value("SELECT count(*) FROM probe_messages WHERE recipient_probe_id=$probe->id"),'planet warns only once');
        $scheduler->processDueEvents();
        $test->assertEquals(0,(int)$value('SELECT count(*) FROM others_interventions'),'stale custody event ignored');
        $db->exec('UPDATE reliquary_transport_stays SET started_at='.(time()-1201));
        $db->exec("UPDATE scheduled_events SET run_at='2001-01-01' WHERE type='reliquary.transport_risk' AND status='pending'");
        $scheduler->processDueEvents();
        $test->assertEquals(1,(int)$value('SELECT count(*) FROM others_interventions'),'six hour risk reserves intervention');
        $payload = [];
        $result = 503;
        $request = function ($method,$path,$data=null,$key=null) use (&$payload,&$result) {
            if ($path==='/health/ready') { return [200,['ready'=>true,'game'=>'available','apiVersion'=>160]]; }
            if ($path==='/v1/directives') { $payload = $data; return [202,[]]; }
            if (str_ends_with($path,'/stop')) { return [200,['directiveId'=>'dir','status'=>'stopped']]; }
            return [$result,['directiveId'=>'dir','status'=>'queued']+$payload];
        };
        file_put_contents("$root/key",random_bytes(32));
        chmod("$root/key",0600);
    tests/ApiTests.php:2512:$recoveredLeaseEvent = $leaseOwnerA->findById($leaseEvent->id);
    tests/ApiTests.php:2514:$test->assertEquals(null, $recoveredLeaseEvent?->lockedBy, 'recovered scheduler events release their owner');
    tests/ApiTests.php:7595:            $test->assertEquals($hiddenDetachedObjectId, $scoutInspectHidden->body['manny']['task']['artificialObjectDetected']['objectId'] ?? null, 'asteroid inspection by another player detects the hidden container');
    tests/ApiTests.php:11681:    $test->assertEquals('sector', $recoveredManny?->locationType, 'salvaged Manny joins the owner list outside the probe');
    src/Service/ProbeMovementService.php:211:            $this->movements->transportTransition($movement, false);
    src/Service/ProbeMovementService.php:237:            $this->movements->transportTransition($movement, true);
    25:        private readonly int $ownerPlayerId,
    68:    public function getOwnerPlayerId(): int
    70:        return $this->ownerPlayerId;
    133:            $this->ownerPlayerId,
    157:            $this->ownerPlayerId,
    178:            $this->ownerPlayerId,
    198:            'ownerPlayerId' => $this->ownerPlayerId,
    216:            max(0, (int) ($data['ownerPlayerId'] ?? 0)),
    ✓ • 0ms

## Activity

    $ head -68 tests/Support/ReliquaryApiTests.php; sed -n '8170,8270p' tests/ApiTests.php; sed -n '224,244p' src/Service/MannyCargoService.php; rg -n 'recover-detached|recover-container|recover-storage|recoverDetached|recover.*[Cc]ontainer' tests/ApiTests.php | head -32; rg -n 'function (move|create|add|store)' src/Service/ProbeStorageService.php; rg -n 'function .*Service|function .*Storage' src/AppFactory.php | head -50; sed -n '203,244p' src/Service/ProbeMovementService.php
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
        for ($index = 0; $index < 14; $index++) {
            $storage->addItem($damageWarningProbe, ProbeItem::TYPE_ADDITIONAL_CONTAINER, ProbeItem::ADDITIONAL_CONTAINER_NAME, 0.0, ['capacityBonus' => 1.0]);
        }
        $damageMove = $kernel->handle('POST', '/api/probe/move', $damageWarningHeaders, json_encode([
            'target' => [
                'x' => 2,
                'y' => 0,
                'z' => 0,
            ],
        ], JSON_THROW_ON_ERROR));
        $test->assertEquals(202, $damageMove->status, 'movement with fourteen additional containers starts');
    
        $damageWarningsResponse = $kernel->handle('GET', '/api/probe/damage-warnings', $damageWarningHeaders);
        $test->assertEquals(200, $damageWarningsResponse->status, 'GET /api/probe/damage-warnings lists movement damage warnings');
        $damageWarning = $damageWarningsResponse->body['damageWarnings'][0] ?? null;
        $test->assertEquals('unread', $damageWarning['status'] ?? null, 'damage warning starts unread');
        $test->assertEquals(100.0, $damageWarning['risk']['percent'] ?? null, 'fourteen additional containers produce a 100 percent break risk');
        $test->assertEquals(14, $damageWarning['risk']['additionalContainerCount'] ?? null, 'damage warning exposes the additional container count');
        $damageWarningRelativeSector = is_array($damageWarning['sector']['relative'] ?? null) ? $damageWarning['sector']['relative'] : [];
        $damageWarningRelativeLabel = (string) ($damageWarningRelativeSector['x'] ?? 0)
            . ':' . (string) ($damageWarningRelativeSector['y'] ?? 0)
            . ':' . (string) ($damageWarningRelativeSector['z'] ?? 0);
        $damageWarningMessage = (string) ($damageWarning['message'] ?? '');
        $test->assert(str_contains($damageWarningMessage, 'relative sector ' . $damageWarningRelativeLabel), 'damage warning API message uses relative sector coordinates');
        $test->assert(!str_contains($damageWarningMessage, ' near sector '), 'damage warning API message does not expose raw sector coordinates');
        $warningContainerId = (string) ($damageWarning['container']['id'] ?? '');
        $warningObjectId = (string) ($damageWarning['container']['detachedObjectId'] ?? '');
        $warningId = (int) ($damageWarning['id'] ?? 0);
    
        $warningContainer = $storageContainers->findByUidForProbe($damageWarningProbe->id, $warningContainerId);
        if ($warningContainer !== null) {
            $storageContainers->setResourceAmount($warningContainer->id, 'metals', 0.2);
            $storage->ensureProbeStorage($damageWarningProbe);
        }
    
        $markDamageWarningRead = $kernel->handle('PATCH', '/api/probe/damage-warnings/' . $warningId, $damageWarningHeaders, json_encode([], JSON_THROW_ON_ERROR));
        $test->assertEquals(200, $markDamageWarningRead->status, 'PATCH /api/probe/damage-warnings/{id} marks the warning read');
        $test->assertEquals('read', $markDamageWarningRead->body['damageWarning']['status'] ?? null, 'damage warning read response exposes read status');
    
        $pdo->exec("UPDATE scheduled_events SET run_at = '2000-01-01T00:00:00+00:00' WHERE type = 'probe.storage_container.break'");
        $schedulerStats = $scheduler->processDueEvents();
        $test->assert($schedulerStats['processed'] >= 1, 'scheduler processes due storage container break events');
    
        $storedWarning = $damageWarnings->findById($warningId);
        $test->assert($storedWarning?->resolvedAt !== null, 'processed storage break resolves the damage warning');
        $test->assert($storedWarning !== null && str_contains($storedWarning->message, 'relative sector'), 'stored movement damage warning message avoids absolute sector coordinates');
        $test->assert($storedWarning === null || !str_contains($storedWarning->message, ' near sector '), 'stored movement damage warning message does not use raw sector keys');
        $test->assert($storageContainers->findByUidForProbe($damageWarningProbe->id, $warningContainerId) === null, 'storage break removes the selected container from probe storage');
        $test->assertEquals(0.0, probeTestStoredResource($storage, $probes, $damageWarningPlayer->id, ResourceComposition::METALS), 'storage break removes selected container resources from probe totals');
        if ($storedWarning !== null) {
            $warningSector = new SectorCoordinates($storedWarning->sectorX, $storedWarning->sectorY, $storedWarning->sectorZ);
            $detachedByMovement = $sectorService->getOrCreateSector($warningSector)->findObjectById($warningObjectId);
            $test->assertEquals('detached_container', $detachedByMovement?->getType()->value, 'storage break persists the lost container as a drifting sector object');
        }
        $deleteDamageWarning = $kernel->handle('DELETE', '/api/probe/damage-warnings/' . $warningId, $damageWarningHeaders);
        $test->assertEquals(204, $deleteDamageWarning->status, 'DELETE /api/probe/damage-warnings/{damageWarningId} deletes an owned warning');
        $test->assert($damageWarnings->findById($warningId) === null, 'damage-warning deletion removes the owned warning from storage');
    }
    
    $oraclePlayer = $auth->registerPlayerWithPassword('oracle-contact', 'secret', 'Oracle Contact', 'Oracle probe');
    $oracleProbe = $probes->findByPlayerId($oraclePlayer->id);
    if ($oracleProbe !== null) {
        $oracleSector = $oracleProbe->currentSector->add(3, 1, 0);
        $oraclePlanet = new Planet('oracle-planet', 'Oracle world', 'frozen', 1.0, 1.0, true, 0.75, ['water_ice'], intelligentLife: true);
        $oracleMissionService = new MissionService(
            $missions,
            $messages,
            ['intelligentLife' => ['scenarios' => ['oracle' => ['weight' => 100]]]],
            'oracle-test-world',
            $sectorService,
            $probes,
            $players,
            $damageWarnings,
        );
    
        $saveSectorFixture(new SectorContent($oracleSector, [$oraclePlanet]));
        $oracleMission = $oracleMissionService->startIntelligentLifeScenario($oracleProbe, $oracleSector, $oraclePlanet);
        $test->assertEquals('first_contact.oracle', $oracleMission?->type, 'Oracle intelligent-life contact creates the Oracle mission');
        $test->assertEquals('oracle', $oracleMission?->metadata['scenario'] ?? null, 'Oracle mission stores its scenario key');
        $test->assertEquals([], $oracleMission?->steps ?? null, 'first Oracle implementation does not invent later mission steps');
        $oracleMessages = $messages->receivedByProbe($oracleProbe->id);
        $test->assertEquals(MissionService::ORACLE_INITIAL_MESSAGE, $oracleMessages[0]->body ?? null, 'Oracle planet directly sends the translated initial message');
        $test->assertEquals(ProbeMessage::ENDPOINT_PLANET, $oracleMessages[0]->senderType ?? null, 'Oracle initial message comes from the planet');
        $oracleArchives = $sectorService->getOrCreateSector($oracleSector)->findObjectById(SectorDriftingItem::objectIdForItemType(ProbeItem::TYPE_BIOLOGICAL_ARCHIVE, $oraclePlanet->getId()));
        $test->assert($oracleArchives instanceof SectorDriftingItem, 'Oracle contact places biological archives in open-space drift');
        $test->assertEquals(2, $oracleArchives instanceof SectorDriftingItem ? $oracleArchives->getQuantity() : null, 'Oracle contact places two biological archives');
        $test->assertEquals(0.05, $oracleArchives instanceof SectorDriftingItem ? $oracleArchives->getContainerSpace() : null, 'each biological archive occupies the same ECE volume as a Manny');
        $test->assertEquals(ProbeItem::BIOLOGICAL_ARCHIVE_NAME, $oracleArchives?->getName(), 'biological archive uses its English canonical name');
        $oracleAlerts = $damageWarnings->findByProbeId($oracleProbe->id);
        $test->assertEquals(MissionService::ORACLE_ARCHIVES_ALERT, $oracleAlerts[0]->message ?? null, 'Oracle contact alerts the probe about the drifting biological archives');
        $test->assertEquals('drifting_item', $oracleAlerts[0]->containerId ?? null, 'Oracle archive alert identifies a drifting item');
    
        $sameOracleMission = $oracleMissionService->startIntelligentLifeScenario($oracleProbe, $oracleSector, $oraclePlanet);
        $test->assertEquals($oracleMission?->uid, $sameOracleMission?->uid, 'Oracle scenario initialization is idempotent');
        $test->assertEquals(1, $messages->countReceivedByProbe($oracleProbe->id), 'Oracle initial message is sent only once');
        $test->assertEquals(2, $sectorService->getOrCreateSector($oracleSector)->findObjectById(SectorDriftingItem::objectIdForItemType(ProbeItem::TYPE_BIOLOGICAL_ARCHIVE, $oraclePlanet->getId()))?->getQuantity(), 'Oracle initialization does not duplicate biological archives');
        $test->assertEquals(1, count($damageWarnings->findByProbeId($oracleProbe->id)), 'Oracle initialization does not duplicate its archive alert');
    
        $oracleDestinationSector = $oracleSector->add(2, 0, 0);
        $oracleDestinationPlanet = new Planet('oracle-destination', 'Future biosphere', 'terrestrial', 1.0, 1.0, true, 0.8, ['water', 'carbon']);
        $oracleDestinationContent = new SectorContent($oracleDestinationSector, [$oracleDestinationPlanet]);
         * @return array<string, mixed>
         */
        public function reserveDetachedContainerForSalvage(NeumannProbe $probe, Manny $manny, SectorDetachedContainer $target): array
        {
            if (!$this->sectors->reserveDetachedContainer($target->getId(), $manny->id)) {
                throw new MannyActionException(422, 'detached_container_not_recoverable', 'This detached container is no longer recoverable.');
            }
    
            return $this->detachedContainerReservedPayload($target);
        }
    
        public function restoreReservedDetachedContainer(Manny $manny): void
        {
            $reserved = $this->reservedDetachedContainerPayload($manny);
            if ($reserved === null || $manny->sector === null) {
                return;
            }
    
            $this->sectors->releaseDetachedContainerReservation($reserved['objectId'], $manny->id);
        }
    
    819:    '/api/probe/{probeId}/mannies/{mannyId}/recover-storage-container' => 'inventories',
    1278:$test->assert(is_string($manniesScript) && str_contains($manniesScript, 'recoverableDetachedContainerTargets'), 'mannies JS limits recovery targets to current-sector detached container objects');
    1376:$test->assert(is_string($manniesScript) && !str_contains($manniesScript, 'recoverDetectedContainerHint'), 'mannies JS does not render hidden-container detection alerts inside Manny cards');
    7461:        $test->assertEquals(202, $recoverDrifting->status, 'existing salvage endpoint can recover a drifting detached container');
    7462:        $recoverDriftingReserved = $recoverDrifting->body['manny']['task']['reservedDetachedContainer'] ?? [];
    7463:        $test->assert(is_array($recoverDriftingReserved) && !array_key_exists('object', $recoverDriftingReserved), 'detached container salvage task does not expose its reserved sector object');
    7487:        $test->assert($restoredContainer !== null, 'recovering a detached container restores its storage container id');
    7488:        $test->assertEquals(0.21, $restoredContainer !== null ? ($storageContainers->resourceAmounts($restoredContainer->id)['metals'] ?? null) : null, 'recovering a detached container restores its resources');
    7489:        $test->assertEquals($restoredContainer?->id, $items->findByUidForProbe($detachProbe->id, $storedBar->uid)?->storageContainerId, 'recovering a detached container restores stored items inside it');
    7490:        $test->assertEquals(['metals'], $restoredContainer?->priorityFilter ?? null, 'recovering a detached container restores routing rules');
    7497:            $test->assertEquals(1, count($sameLabelRestoredContainers), 'replaying detached-container recovery does not duplicate the restored container label');
    7929:        $recoverHidden = $kernel->handle('POST', '/api/probe/mannies/' . rawurlencode($detachFourthMannyId) . '/recover-storage-container', $detachHeaders, json_encode([
    7933:        $test->assertEquals(202, $recoverHidden->status, 'Manny can recover a hidden detached container by detected id');
    7934:        $secondRecoverHidden = $kernel->handle('POST', '/api/probe/mannies/' . rawurlencode($detachMannyId) . '/recover-storage-container', $detachHeaders, json_encode([
    7938:        $test->assertEquals(404, $secondRecoverHidden->status, 'a second recovery cannot reserve the same hidden container');
    7949:        $test->assert($restoredHiddenContainer !== null, 'recovering a hidden detached container restores the container');
    7950:        $test->assertEquals(0.232, $restoredHiddenContainer !== null ? ($storageContainers->resourceAmounts($restoredHiddenContainer->id)['metals'] ?? null) : null, 'recovering a hidden detached container restores its resources');
    7951:        $test->assertEquals(0, count($sectorService->getOrCreateSector($detachProbe->currentSector)->hiddenDetachedContainersForObject('cache-rock')), 'recovering a hidden detached container removes it from SQL-backed sector state');
    8032:                $multiRecoverA = $kernel->handle('POST', '/api/probe/mannies/' . rawurlencode($multiHiddenMannyIds[2]) . '/recover-storage-container', $multiHiddenHeaders, json_encode([
    8036:                $multiRecoverB = $kernel->handle('POST', '/api/probe/mannies/' . rawurlencode($multiHiddenMannyIds[3]) . '/recover-storage-container', $multiHiddenHeaders, json_encode([
    8042:                $test->assertEquals(0, count($sectorService->getOrCreateSector($multiHiddenProbe->currentSector)->hiddenDetachedContainersForObject('multi-cache-rock')), 'recovering multiple hidden containers reserves all of them out of SQL-backed sector state');
    8044:                $test->assertEquals(Manny::TASK_RETURNING, $multiInterruptedManny?->currentTask, 'recovering a target detached container recalls Mannys mining into it across probes');
    8045:                $test->assertEquals('target_container_recovered', $multiInterruptedManny?->taskPayload['reason'] ?? null, 'interrupted mining recall records the recovered target-container reason');
    8046:                $test->assertEquals($multiHiddenObjectIdA, $multiInterruptedManny?->taskPayload['targetContainerId'] ?? null, 'interrupted mining recall records the recovered target container id');
    8060:                $test->assert($multiRestoredContainerA !== null, 'recovering multiple hidden containers restores the first source container once');
    8061:                $test->assert($multiRestoredContainerB !== null, 'recovering multiple hidden containers restores the second source container once');
    8062:                $test->assertEquals(0.111, $multiRestoredContainerA !== null ? ($storageContainers->resourceAmounts($multiRestoredContainerA->id)['metals'] ?? null) : null, 'first recovered hidden container keeps its own resources');
    8063:                $test->assertEquals(0.222, $multiRestoredContainerB !== null ? ($storageContainers->resourceAmounts($multiRestoredContainerB->id)['metals'] ?? null) : null, 'second recovered hidden container keeps its own resources');
    8132:$collisionRecoverPlayer = $auth->registerPlayerWithPassword('container-recover-collision', 'secret', 'Container Recover Collision', 'Collision probe');
    8161:        $test->assertEquals(1, count($restoredCollisionContainersAfterReplay), 'replaying a collision recovery does not duplicate the restored container label');
    9039:    $test->assert(str_contains((string) ($dormantCouplingsReports[0]['message'] ?? ''), 'Recovered data: reinforced container coupling design.'), 'dormant construct report describes recovered container-coupling data');
    10266:        ['POST', $foreignMannyPath . '/recover-storage-container', ['objectId' => 'detached-container'], 'POST /api/probe/mannies/{id}/recover-storage-container'],
    400:    public function additionalContainerCandidates(NeumannProbe $probe): array
    419:    public function additionalContainerCount(NeumannProbe $probe): int
    485:    public function addResource(NeumannProbe $probe, string $type, float $amount): float
    789:    public function addItem(NeumannProbe $probe, string $type, string $name, float $containerSpace, array $metadata = [], ?string $uid = null): ProbeItem
    795:    private function addItemLocked(NeumannProbe $probe, string $type, string $name, float $containerSpace, array $metadata, ?string $uid): ProbeItem
    808:    public function addItemToReservedContainer(
    1128:    public function moveResource(NeumannProbe $probe, string $type, float $amount, string $fromContainerUid, string $toContainerUid, ?int $ignoredStorageMoveMannyId = null): void
    1135:    private function moveResourceLocked(NeumannProbe $probe, string $type, float $amount, string $fromContainerUid, string $toContainerUid, ?int $ignoredStorageMoveMannyId = null): void
    1146:    public function moveItem(NeumannProbe $probe, string $itemUid, string $toContainerUid, ?int $ignoredStorageMoveMannyId = null): void
    1153:    private function moveItemLocked(NeumannProbe $probe, string $itemUid, string $toContainerUid, ?int $ignoredStorageMoveMannyId = null): void
    1166:    public function moveItems(NeumannProbe $probe, array $itemUids, string $toContainerUid, ?int $ignoredStorageMoveMannyId = null): void
    1176:    private function moveItemsLocked(NeumannProbe $probe, array $itemUids, string $toContainerUid, ?int $ignoredStorageMoveMannyId = null): void
    1187:    public function moveStoredManny(NeumannProbe $probe, string $mannyUid, string $toContainerUid, ?int $ignoredStorageMoveMannyId = null): void
    1194:    private function moveStoredMannyLocked(NeumannProbe $probe, string $mannyUid, string $toContainerUid, ?int $ignoredStorageMoveMannyId = null): void
    1208:    public function moveStoredMannies(NeumannProbe $probe, array $mannyUids, string $toContainerUid, ?int $ignoredStorageMoveMannyId = null): void
    1218:    private function moveStoredManniesLocked(NeumannProbe $probe, array $mannyUids, string $toContainerUid, ?int $ignoredStorageMoveMannyId = null): void
    72:    public function mannyServiceForCleanup(PDO $pdo, SectorService $sectors): MannyService
    92:    public function probeLootingTransferService(PDO $pdo): \VonNeumannGame\Service\ProbeLootingTransferService
    108:    public function probeLootingStorageService(PDO $pdo): \VonNeumannGame\Service\ProbeLootingStorageService
    120:    public function reliquaryPlacement(PDO $pdo, SectorService $sectors, SectorFileRepository $files): \VonNeumannGame\Service\ReliquaryPlacement
    225:    public function schedulerService(?PDO $pdo = null): SchedulerService
    230:    public function interventionWorker(PDO $pdo, ?\Closure $request = null, ?array $config = null): \VonNeumannGame\Service\InterventionWorker
    335:    public function authService(PDO $pdo): AuthService
    369:    public function oauthService(): OAuthService
            }
            $movement = $this->movements->findActiveByProbeId($probe->id);
            if ($movement === null) {
                return $probe;
            }
    
            $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
            if ($movement->status === 'preparing' && $this->isAtOrAfter($now, $movement->preparationEndsAt)) {
                $this->movements->transportTransition($movement, false);
            }
            if ($this->isAtOrAfter($now, $movement->arrivalAt)) {
                $movement->status = 'arrived';
                $this->movements->save($movement);
    
                $probe->currentSector = $movement->target;
                $probe->status = ProbeStatus::Idle;
                $probe->velocityC = 0.0;
                $probe->accelerationCPerDay = 0.0;
                $probe->direction = new ProbeDirection(0.0, 0.0, 0.0);
                $probe->currentTask = null;
                $probe->enteredCurrentSectorAt = $now->format('c');
                $this->applyIntersectorIntegrityLoss($probe, $movement);
                $this->probes->save($probe);
                if ($probe->status === ProbeStatus::Dead) {
                    $movement->status = 'destroyed';
                    $movement->destroyedAt = $now->format('c');
                    $movement->destructionReason = 'Hull integrity exhausted by intersector dust';
                    $this->movements->save($movement);
    
                    return $this->reinstantiation?->handleTerminalProbeLoss(
                        $probe,
                        ProbeReinstantiationService::TERMINAL_REASON_DUST,
                    ) ?? $probe;
                }
                $this->movements->transportTransition($movement, true);
                $alreadyVisited = $this->visitedSectors->getVisitedSectorByPlayerId($probe->playerId, $movement->target) !== null;
                $this->visitedSectors->markVisitedByProbe($probe->playerId, $probe->id, $movement->target);
                $this->missions?->completeReadyOracleMissions($probe);
                $this->createIntelligentLifeAlerts($probe, $movement);
                $this->createDormantConstructAlerts($probe, $movement);
                $this->createOthersArrivalAlerts($probe, $movement);
                $this->startIntelligentLifeScenarios($probe, $movement, $alreadyVisited);
    ✓ • 0ms

## Assistant

Le code prévoit bien la récupération par un autre joueur. Je vais reproduire le cas dans un univers de test isolé, avec une rupture de conteneur puis une récupération par une autre sonde, pour vérifier l’objet, les missions des deux joueurs et le compteur de danger.

## Activity

    $ sed -n '258,275p' src/Service/SchedulerService.php; sed -n '112,163p' src/Service/ProbeMovementService.php; sed -n '7448,7486p' tests/ApiTests.php; rg -n 'function (schedule\(|createStorageContainerBreakWarning)' src/Repository/{ScheduledEventRepository,ProbeDamageWarningRepository}.php -A24; rg -n 'onboard|storage|recover' src/Service/Manny/SalvageTaskHandler.php | head
            $this->movementService->trapProbeByBlackHole($probe);
    
            return true;
        }
    
        private function processProbeStorageContainerBreak(ScheduledEvent $event): bool
        {
            if ($event->entityType !== 'probe_damage_warning') {
                throw new \RuntimeException('Invalid entity type for storage break event: ' . $event->entityType);
            }
    
            $this->movementService->breakStorageContainerFromScheduledWarning($event->payload, $this->mannyService, $this->othersService);
    
            return true;
        }
    
        private function processMannyTask(ScheduledEvent $event, bool &$retrySafe, bool $cleanup): bool
        {
            }
    
            $startedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
            $movement = $this->movements->create(
                $probe->id,
                $probe->currentSector,
                $target,
                $distance,
                $this->durations->timeline($startedAt, $distance),
                $fuelCost,
            );
            $this->registerForgottenMannies($probe);
    
            $probe->deuteriumStock = round($probe->deuteriumStock - $fuelCost, 4);
            $probe->status = ProbeStatus::Preparing;
            $probe->velocityC = 0.0;
            $probe->accelerationCPerDay = 0.0;
            $probe->direction = $this->directionBetween($movement->origin, $movement->target);
            $probe->currentTask = 'intersector_movement';
            $this->probes->save($probe);
            $this->cancelBlackHoleTrap($probe);
            $this->scheduleMovementEvents($movement);
            $this->scheduleFragileContainerLossIfNeeded($probe, $movement, $player);
    
            return $movement;
        }
    
        public function cancelMovement(NeumannProbe $probe): void
        {
            $this->probes->withProbeLock($probe->id, function () use ($probe): void {
                $lockedProbe = $this->probes->findById($probe->id) ?? $probe;
                $movement = $this->movements->findActiveByProbeId($lockedProbe->id);
                if ($movement === null) {
                    throw new ProbeMovementException(404, 'active_movement_not_found', 'No active movement was found for this probe.');
                }
    
                $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
                if (!$this->isBefore($now, $movement->preparationEndsAt)) {
                    throw new ProbeMovementException(409, 'movement_cancellation_window_closed', 'The movement can no longer be cancelled after preparation.');
                }
    
                $movement->status = 'cancelled';
                $this->movements->save($movement);
    
                $lockedProbe->deuteriumStock = round($lockedProbe->deuteriumStock + $movement->fuelCostDeuterium, 4);
                $lockedProbe->status = ProbeStatus::Idle;
                $lockedProbe->velocityC = 0.0;
                $lockedProbe->accelerationCPerDay = 0.0;
                $lockedProbe->direction = new ProbeDirection(0.0, 0.0, 0.0);
                $lockedProbe->currentTask = null;
                $this->probes->save($lockedProbe);
    
            );
            $test->assertEquals($storedDriftingReport?->id, $duplicateDriftingReport->id, 'Manny report creation is idempotent for one completed inspection task');
            $containerReportAlertsAfterReplay = $kernel->handle('GET', '/api/probe/alerts', $detachHeaders);
            $driftingReportsAfterReplay = array_values(array_filter(
                $containerReportAlertsAfterReplay->body['alerts'] ?? [],
                static fn(array $alert): bool => ($alert['type'] ?? null) === 'manny_report'
                    && ($alert['report']['objectId'] ?? null) === $detachedObjectId
            ));
            $test->assertEquals(1, count($driftingReportsAfterReplay), 'replayed detached-container inspection report keeps one Manny report alert');
    
            $recoverDrifting = $kernel->handle('POST', '/api/probe/mannies/' . rawurlencode($detachMannyId) . '/salvage', $detachHeaders, json_encode([
                'objectId' => $detachedObjectId,
            ], JSON_THROW_ON_ERROR));
            $test->assertEquals(202, $recoverDrifting->status, 'existing salvage endpoint can recover a drifting detached container');
            $recoverDriftingReserved = $recoverDrifting->body['manny']['task']['reservedDetachedContainer'] ?? [];
            $test->assert(is_array($recoverDriftingReserved) && !array_key_exists('object', $recoverDriftingReserved), 'detached container salvage task does not expose its reserved sector object');
            $activeRecoverDriftingList = $kernel->handle('GET', '/api/probe/mannies', $detachHeaders);
            $activeRecoverDriftingManny = array_values(array_filter(
                $activeRecoverDriftingList->body['mannies'] ?? [],
                static fn(array $manny): bool => ($manny['id'] ?? null) === $detachMannyId,
            ))[0] ?? null;
            $activeRecoverDriftingTask = is_array($activeRecoverDriftingManny) && is_array($activeRecoverDriftingManny['task'] ?? null) ? $activeRecoverDriftingManny['task'] : [];
            $activeRecoverDriftingReserved = $activeRecoverDriftingTask['reservedDetachedContainer'] ?? [];
            $test->assert(is_array($activeRecoverDriftingReserved) && !array_key_exists('object', $activeRecoverDriftingReserved), 'GET /api/probe/mannies does not expose the reserved detached container object');
            $test->assert(!str_contains(json_encode($activeRecoverDriftingTask, JSON_THROW_ON_ERROR), '"sector"'), 'GET /api/probe/mannies detached container recovery task does not expose absolute sector coordinates');
            $pdo->prepare('UPDATE mannies SET task_ends_at = :ended WHERE id = :id')->execute([
                'id' => $detachMannyDbId,
                'ended' => gmdate('c', time() - 1),
            ]);
            $processScheduledMannyNow($detachMannyDbId);
            $completedRecoverDriftingList = $kernel->handle('GET', '/api/probe/mannies', $detachHeaders);
            $completedRecoverDriftingManny = array_values(array_filter(
                $completedRecoverDriftingList->body['mannies'] ?? [],
                static fn(array $manny): bool => ($manny['id'] ?? null) === $detachMannyId,
            ))[0] ?? null;
            $completedRecoverDriftingTask = is_array($completedRecoverDriftingManny) && is_array($completedRecoverDriftingManny['task'] ?? null) ? $completedRecoverDriftingManny['task'] : [];
            $completedRecoverDriftingReserved = $completedRecoverDriftingTask['reservedDetachedContainer'] ?? [];
            $test->assert(is_array($completedRecoverDriftingReserved) && !array_key_exists('object', $completedRecoverDriftingReserved), 'completed detached container recovery result does not expose the reserved sector object');
            $restoredContainer = $storageContainers->findByUidForProbe($detachProbe->id, $detachContainerId);
    src/Repository/ProbeDamageWarningRepository.php:16:    public function createStorageContainerBreakWarning(
    src/Repository/ProbeDamageWarningRepository.php-17-        int $probeId,
    src/Repository/ProbeDamageWarningRepository.php-18-        int $movementId,
    src/Repository/ProbeDamageWarningRepository.php-19-        string $phase,
    src/Repository/ProbeDamageWarningRepository.php-20-        string $scheduledAt,
    src/Repository/ProbeDamageWarningRepository.php-21-        SectorCoordinates $sector,
    src/Repository/ProbeDamageWarningRepository.php-22-        string $containerId,
    src/Repository/ProbeDamageWarningRepository.php-23-        string $containerLabel,
    src/Repository/ProbeDamageWarningRepository.php-24-        string $objectId,
    src/Repository/ProbeDamageWarningRepository.php-25-        float $riskPercent,
    src/Repository/ProbeDamageWarningRepository.php-26-        int $additionalContainerCount,
    src/Repository/ProbeDamageWarningRepository.php-27-        string $message,
    src/Repository/ProbeDamageWarningRepository.php-28-    ): ProbeDamageWarning {
    src/Repository/ProbeDamageWarningRepository.php-29-        $now = gmdate('c');
    src/Repository/ProbeDamageWarningRepository.php-30-        $stmt = $this->pdo->prepare(
    src/Repository/ProbeDamageWarningRepository.php-31-            'INSERT INTO probe_damage_warnings
    src/Repository/ProbeDamageWarningRepository.php-32-             (probe_id, movement_id, type, status, phase, scheduled_at, sector_x, sector_y, sector_z, container_id, container_label, object_id, risk_percent, additional_container_count, message, read_at, resolved_at, created_at, updated_at)
    src/Repository/ProbeDamageWarningRepository.php-33-             VALUES (:probe_id, :movement_id, :type, :status, :phase, :scheduled_at, :sector_x, :sector_y, :sector_z, :container_id, :container_label, :object_id, :risk_percent, :additional_container_count, :message, NULL, NULL, :created_at, :updated_at)'
    src/Repository/ProbeDamageWarningRepository.php-34-        );
    src/Repository/ProbeDamageWarningRepository.php-35-        $stmt->execute([
    src/Repository/ProbeDamageWarningRepository.php-36-            'probe_id' => $probeId,
    src/Repository/ProbeDamageWarningRepository.php-37-            'movement_id' => $movementId,
    src/Repository/ProbeDamageWarningRepository.php-38-            'type' => ProbeDamageWarning::TYPE_STORAGE_CONTAINER_BREAK,
    src/Repository/ProbeDamageWarningRepository.php-39-            'status' => ProbeDamageWarning::STATUS_UNREAD,
    src/Repository/ProbeDamageWarningRepository.php-40-            'phase' => $phase,
    --
    src/Repository/ScheduledEventRepository.php:21:    public function schedule(
    src/Repository/ScheduledEventRepository.php-22-        string $type,
    src/Repository/ScheduledEventRepository.php-23-        string $entityType,
    src/Repository/ScheduledEventRepository.php-24-        int $entityId,
    src/Repository/ScheduledEventRepository.php-25-        string $runAt,
    src/Repository/ScheduledEventRepository.php-26-        array $payload = [],
    src/Repository/ScheduledEventRepository.php-27-    ): ScheduledEvent {
    src/Repository/ScheduledEventRepository.php-28-        $now = gmdate('c');
    src/Repository/ScheduledEventRepository.php-29-        $stmt = $this->pdo->prepare(
    src/Repository/ScheduledEventRepository.php-30-            'INSERT INTO scheduled_events
    src/Repository/ScheduledEventRepository.php-31-             (type, entity_type, entity_id, run_at, status, payload_json, attempts, locked_at, locked_by, processed_at, last_error, created_at, updated_at)
    src/Repository/ScheduledEventRepository.php-32-             VALUES (:type, :entity_type, :entity_id, :run_at, :status, :payload_json, 0, NULL, NULL, NULL, NULL, :created_at, :updated_at)'
    src/Repository/ScheduledEventRepository.php-33-        );
    src/Repository/ScheduledEventRepository.php-34-        $stmt->execute([
    src/Repository/ScheduledEventRepository.php-35-            'type' => $type,
    src/Repository/ScheduledEventRepository.php-36-            'entity_type' => $entityType,
    src/Repository/ScheduledEventRepository.php-37-            'entity_id' => $entityId,
    src/Repository/ScheduledEventRepository.php-38-            'run_at' => $runAt,
    src/Repository/ScheduledEventRepository.php-39-            'status' => 'pending',
    src/Repository/ScheduledEventRepository.php-40-            'payload_json' => json_encode($this->persistedPayload($type, $payload), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
    src/Repository/ScheduledEventRepository.php-41-            'created_at' => $now,
    src/Repository/ScheduledEventRepository.php-42-            'updated_at' => $now,
    src/Repository/ScheduledEventRepository.php-43-        ]);
    src/Repository/ScheduledEventRepository.php-44-
    src/Repository/ScheduledEventRepository.php-45-        return $this->findById((int) $this->pdo->lastInsertId()) ?? throw new \RuntimeException('Scheduled event creation failed.');
    87:            throw new MannyActionException(422, 'invalid_salvage_target', 'This object cannot be recovered by a Manny.');
    154:                'type' => isset($reservedDetachedContainer['mannyId']) ? 'manny' : 'detached_storage_container',
    ✓ • 0ms

## Activity

    $ d=$(mktemp -d /tmp/vng-custody-XXXXXX); echo "$d"
        cat > "$d/test.php" <<'PHP'
        <?php
        require getcwd().'/vendor/autoload.php';
        $tmp=__DIR__;
        $test=new class {
            function assert($ok,$msg){if(!$ok)throw new RuntimeException($msg);}
            function assertEquals($a,$b,$msg){$this->assert($a===$b,$msg.' '.var_export($b,true));}
        };
        PHP
        sed -n '4,/reacquisition reactivates/p' tests/Support/ReliquaryApiTests.php | grep -v 'require_once' >> "$d/test.php"
        cat >> "$d/test.php" <<'PHP'
            for ($i=0;$i<14;$i++) $storage->addItem($ships[1],ProbeItem::TYPE_ADDITIONAL_CONTAINER,ProbeItem::ADDITIONAL_CONTAINER_NAME,0.0,['capacityBonus'=>1.0]);
            $jump=$api->handle('POST','/api/probe/move',$headers[1],json_encode(['target'=>$source->add(1,1,0)->subtract($users[1]->homeSector)]));
            $test->assertEquals(202,$jump->status,'start jump '.json_encode($jump->body['error']??null));
            $warning=$pdo->query("SELECT * FROM probe_damage_warnings WHERE type='storage_container_break' AND probe_id=".$ships[1]->id)->fetch();
            $storage->moveItem($ships[1],$uid,$warning['container_id']);
            echo "Reliquary stored in affected container\n";
            $moves=new \VonNeumannGame\Repository\ProbeMovementRepository($pdo);
            $move=$moves->findById((int)$warning['movement_id']);
            $pdo->beginTransaction();
            $moves->transportTransition($move,false);
            $pdo->commit();
            $pdo->exec("UPDATE scheduled_events SET run_at='2001-01-01' WHERE type='probe.storage_container.break'");
            $factory->schedulerService($pdo)->processDueEvents();
            $check=function($msg)use($pdo,$uid,$missions){
                echo $msg,": ",json_encode(['delivery'=>$pdo->query('SELECT status FROM reliquary_deliveries')->fetchColumn(),
                  'custody'=>$pdo->query('SELECT location_kind,probe_id FROM reliquary_custody ORDER BY id DESC LIMIT 1')->fetch(),
                  'detached'=>$pdo->query("SELECT COUNT(*) FROM detached_storage_container_items WHERE uid='$uid'")->fetchColumn(),
                  'onboard'=>$pdo->query("SELECT COUNT(*) FROM probe_items WHERE uid='$uid'")->fetchColumn(),
                  'activeMissions'=>[count($missions(1)),count($missions(2))],
                  'stay'=>$pdo->query("SELECT probe_id,elapsed,milestone FROM reliquary_transport_stays WHERE current_delivery=1")->fetch()]),"\n";
            };
            $check('break');
            $ships[2]->currentSector=new SectorCoordinates($warning['sector_x'],$warning['sector_y'],$warning['sector_z']);
            $probes->save($ships[2]);
            $manny=$mannies->findByProbeId($ships[2]->id)[0];
            $r=$api->handle('POST',"/api/probe/mannies/{$manny->uid}/recover-storage-container",$headers[2],json_encode(['objectId'=>$warning['object_id']]));
            $test->assertEquals(202,$r->status,'recovery '.json_encode($r->body['error']??null));
            $check('reserved');
            $finish(2);
            $check('recovered');
            $test->assertEquals($uid,$items->findByUidForProbe($ships[2]->id,$uid)?->uid,'same reliquary');
            $test->assertEquals($destination->subtract($users[2]->homeSector),$missions(2)[0]['metadata']['destinationSector']['relative'],'recipient destination');
            echo "Recipient destination verified\n";
        })();
        PHP
        php "$d/test.php"
    /tmp/vng-custody-3GnldA
    Reliquary stored in affected container
    break: {"delivery":"active","custody":{"location_kind":"detached","probe_id":null},"detached":1,"onboard":0,"activeMissions":[1,0],"stay":false}
    reserved: {"delivery":"active","custody":{"location_kind":"detached","probe_id":null},"detached":1,"onboard":0,"activeMissions":[1,0],"stay":false}
    recovered: {"delivery":"active","custody":{"location_kind":"onboard","probe_id":3},"detached":1,"onboard":1,"activeMissions":[1,1],"stay":{"probe_id":3,"elapsed":0,"milestone":0}}
    Recipient destination verified
    ✓ • 675ms

## Activity

    $ rg -n 'function (delete|deleteByObjectId)|DELETE FROM detached_storage_container' src/Repository/DetachedStorageContainerRepository.php -A12; rg -n 'foreign_keys|foreign_key_checks' src/Database tests/Support/ReliquaryApiTests.php; php -r '$pdo=new PDO("sqlite:/tmp/vng-custody-3GnldA/reliquary/game.sqlite"); foreach (["PRAGMA foreign_keys","SELECT count(*) FROM detached_storage_containers","PRAGMA foreign_key_check"] as $q) echo json_encode($pdo->query($q)->fetchAll(PDO::FETCH_ASSOC)),PHP_EOL;'; sed '/$pdo = $factory->pdo(initializeSchema: true);/a\    $pdo->exec("PRAGMA foreign_keys=ON");' /tmp/vng-custody-3GnldA/test.php > /tmp/vng-custody-3GnldA/test-fk.php; sed -i "s|\$tmp=__DIR__;|\$tmp=__DIR__.'/fk';|" /tmp/vng-custody-3GnldA/test-fk.php; php /tmp/vng-custody-3GnldA/test-fk.php
    188:    public function delete(string $objectId): bool
    189-    {
    190-        $this->assertNoContentTransfer($objectId);
    191:        $stmt = $this->pdo->prepare('DELETE FROM detached_storage_containers WHERE object_id = :object_id');
    192-        $stmt->execute(['object_id' => $objectId]);
    193-
    194-        return $stmt->rowCount() > 0;
    195-    }
    196-
    197:    public function deleteWithoutTransferCheck(string $objectId): void
    198-    {
    199:        $this->pdo->prepare('DELETE FROM detached_storage_containers WHERE object_id=?')->execute([$objectId]);
    200-    }
    201-
    202-    public function attachedToTarget(string $targetObjectId, SectorCoordinates $sector): array
    203-    {
    204-        $query = $this->pdo->prepare('SELECT object_id FROM detached_storage_containers WHERE target_object_id=? AND sector_x=? AND sector_y=? AND sector_z=? ORDER BY object_id');
    205-        $query->execute([$targetObjectId, $sector->getX(), $sector->getY(), $sector->getZ()]);
    206-        return $query->fetchAll(PDO::FETCH_COLUMN);
    207-    }
    208-
    209-    public function isDiscovered(string $objectId, int $playerId): bool
    210-    {
    211-        $query = $this->pdo->prepare('SELECT 1 FROM detached_storage_container_discoveries WHERE container_object_id=? AND player_id=?');
    src/Database/Migration/ProbeLootingSchemaMigration.php:84:        $foreignKeys = (int) $this->pdo->query('PRAGMA foreign_keys')->fetchColumn();
    src/Database/Migration/ProbeLootingSchemaMigration.php:85:        $this->pdo->exec('PRAGMA foreign_keys=OFF');
    src/Database/Migration/ProbeLootingSchemaMigration.php:99:        } finally { $this->pdo->exec('PRAGMA foreign_keys=' . $foreignKeys); }
    src/Database/Migration/CollectiveDepotSchemaMigration.php:34:            $foreignKeys = (int) $this->pdo->query('PRAGMA foreign_keys')->fetchColumn();
    src/Database/Migration/CollectiveDepotSchemaMigration.php:35:            $this->pdo->exec('PRAGMA foreign_keys=OFF');
    src/Database/Migration/CollectiveDepotSchemaMigration.php:49:                $this->pdo->exec('PRAGMA foreign_keys=' . $foreignKeys);
    src/Database/Migration/WorldMaintenanceBackup.php:122:        $this->pdo->exec($this->mysql() ? 'SET FOREIGN_KEY_CHECKS=0' : 'PRAGMA foreign_keys=OFF');
    src/Database/Migration/WorldMaintenanceBackup.php:176:            $this->pdo->exec($this->mysql() ? 'SET FOREIGN_KEY_CHECKS=1' : 'PRAGMA foreign_keys=ON');
    [{"foreign_keys":0}]
    [{"count(*)":0}]
    [{"table":"detached_storage_container_items","rowid":1,"parent":"detached_storage_containers","fkid":0},{"table":"detached_storage_container_items","rowid":2,"parent":"detached_storage_containers","fkid":0}]
    Reliquary stored in affected container
    break: {"delivery":"active","custody":{"location_kind":"detached","probe_id":null},"detached":1,"onboard":0,"activeMissions":[1,0],"stay":false}
    reserved: {"delivery":"active","custody":{"location_kind":"detached","probe_id":null},"detached":1,"onboard":0,"activeMissions":[1,0],"stay":false}
    recovered: {"delivery":"active","custody":{"location_kind":"onboard","probe_id":3},"detached":0,"onboard":1,"activeMissions":[1,1],"stay":{"probe_id":3,"elapsed":0,"milestone":0}}
    Recipient destination verified
    ✓ • 554ms

## Activity

    $ ssh -i /home/gnieark/id_tempkeylnmp -o BatchMode=yes -o ConnectTimeout=6 root@192.168.100.20 'set -eu; cd /var/www/neumann-probe.tinad.fr; date -Is
        runuser -u www-data -- php <<'\''VNG'\''
        <?php
        require '\''vendor/autoload.php'\'';
        $p=(new VonNeumannGame\AppFactory(getcwd()))->pdo();
        $p->exec('\''START TRANSACTION READ ONLY'\'');
        foreach (["SELECT @@foreign_key_checks AS fk, DELETE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='\''detached_storage_container_items'\'' AND REFERENCED_TABLE_NAME='\''detached_storage_containers'\''","SELECT p.id,p.status,(u.default_probe_id=p.id) AS is_default,m.id movement,m.started_at,m.status AS move_status,m.arrival_at FROM neumann_probes p JOIN players u ON u.id=p.player_id LEFT JOIN probe_movements m ON m.probe_id=p.id WHERE u.id=(SELECT player_id FROM neumann_probes WHERE id=700) ORDER BY m.id DESC LIMIT 5",
        "SELECT w.probe_id,w.movement_id,w.phase,w.container_label,w.scheduled_at,w.risk_percent,w.additional_container_count,w.status,w.resolved_at,e.status event_status FROM probe_damage_warnings w LEFT JOIN scheduled_events e ON e.entity_id=w.id AND e.entity_type='\''probe_damage_warning'\'' AND e.type='\''probe.storage_container.break'\'' JOIN neumann_probes p ON p.id=w.probe_id WHERE p.player_id=(SELECT player_id FROM neumann_probes WHERE id=700) AND w.type='\''storage_container_break'\'' ORDER BY w.id DESC LIMIT 4",
        "SELECT p.id,p.status,c.kind,c.label, c.uid='\''probe-core'\'' AS core FROM probe_items i JOIN storage_containers c ON i.storage_container_id=c.id JOIN neumann_probes p ON p.id=i.probe_id WHERE i.probe_id=700 AND i.type='\''ancestral_reliquary'\''"] as $q)echo json_encode($p->query($q)->fetchAll()),PHP_EOL;
        $p->rollBack();
        VNG'
    2026-12-31T15:09:33+01:00
    [{"fk":1,"DELETE_RULE":"CASCADE"}]
    [{"id":546,"status":"accelerating","is_default":0,"movement":262317,"started_at":"2026-12-31T14:04:21+00:00","move_status":"accelerating","arrival_at":"2026-12-31T14:44:21+00:00"},{"id":700,"status":"idle","is_default":1,"movement":261410,"started_at":"2026-12-31T12:59:39+00:00","move_status":"arrived","arrival_at":"2026-12-31T13:39:39+00:00"},{"id":546,"status":"accelerating","is_default":0,"movement":18236,"started_at":"2026-09-18T07:21:35+00:00","move_status":"cancelled","arrival_at":"2026-09-18T08:01:35+00:00"},{"id":546,"status":"accelerating","is_default":0,"movement":5487,"started_at":"2026-08-01T20:15:41+00:00","move_status":"arrived","arrival_at":"2026-08-01T20:55:41+00:00"},{"id":546,"status":"accelerating","is_default":0,"movement":5471,"started_at":"2026-08-01T17:42:57+00:00","move_status":"arrived","arrival_at":"2026-08-01T18:22:57+00:00"}]
    [{"probe_id":546,"movement_id":262317,"phase":"deceleration_start","container_label":"Container 13","scheduled_at":"2026-12-31T14:34:21+00:00","risk_percent":10,"additional_container_count":5,"status":"read","resolved_at":null,"event_status":"pending"}]
    [{"id":700,"status":"idle","kind":"probe","label":"Sonde","core":1}]
    ✓ • 320ms

## Assistant

Oui, **ce cas a bien été prévu**, et je viens de le reproduire dans un univers de test avec deux joueurs différents.

### En cas de perte du conteneur

- Le Reliquaire reste dans le conteneur à la dérive, avec son identifiant unique.
- La mission du joueur initial reste active.
- Le compteur de danger des Others est suspendu tant que l’objet est hors soute. Un départ effectif termine le séjour précédent.

### Si une autre sonde le récupère

- **Même joueur** — il poursuit sa mission avec sa nouvelle sonde porteuse.
- **Autre joueur** — il devient automatiquement participant à la mission, avec les coordonnées de destination exprimées dans son propre référentiel.
- Le joueur initial conserve sa mission.
- Le danger suit désormais le nouveau porteur.

La simple réservation du conteneur par un Manny ne suffit pas. Il faut que le Reliquaire arrive effectivement dans la soute.

J’ai également vérifié que la production dispose bien des contraintes SQL assurant la suppression de l’ancienne copie lors de la récupération.

### Concernant votre alerte actuelle

J’ai vérifié directement en production :

| Sonde | Situation |
|---|---|
| 546 | Déplacement en cours, perte du Container 13 programmée à 15 h 34 côté arrivée |
| 700 | Immobile, Reliquaire dans la soute centrale |

**Le Reliquaire est donc à l’abri de cette rupture.**

Petit détail concernant le *Fragile storage warning* : les 10 % affichés représentent le risque initial. Lorsque l'alerte apparaît, le tirage a déjà eu lieu et la rupture est programmée, sous réserve que le conteneur reste éligible.

## User

Ok, du coup, cette fois je viens de bouger la sonde 700, je te préviens quand elle est arrivée à destination? pour que tu puisse vérifier les réinitialisations des délais de danger dans le scheduler?

## Assistant

Je vais relever l’état du scheduler pour la 700 maintenant. On pourra ainsi comparer le compteur avant et après l’arrivée, et vérifier que l’ancien événement ne peut plus déclencher d’intervention.

## Activity

    $ ssh -i /home/gnieark/id_tempkeylnmp -o BatchMode=yes -o ConnectTimeout=6 root@192.168.100.20 'set -eu; cd /var/www/neumann-probe.tinad.fr; date -Is
        runuser -u www-data -- php <<'\''VNG'\''
        <?php
        require '\''vendor/autoload.php'\'';
        $f=new VonNeumannGame\AppFactory(getcwd());
        $p=$f->pdo();
        $p->exec('\''START TRANSACTION READ ONLY'\'');
        echo json_encode($f->gameplayConfig()['\''intelligentLife'\'']['\''scenarios'\'']['\''ancestral_reliquary'\'']['\''transport'\'']),"\n";
        foreach (["SELECT m.id,m.status,m.started_at,m.preparation_ends_at,m.arrival_at,EXISTS(SELECT 1 FROM reliquary_worlds w WHERE w.delivery_id=1 AND w.world_role='\''destination'\'' AND w.sector_x=m.target_x AND w.sector_y=m.target_y AND w.sector_z=m.target_z) AS sister_world FROM probe_movements m WHERE m.probe_id=700 ORDER BY m.id DESC LIMIT 1",
        "SELECT d.id,d.status,i.probe_id,p.status probe_status FROM reliquary_deliveries d LEFT JOIN probe_items i ON i.uid=d.item_uid LEFT JOIN neumann_probes p ON p.id=i.probe_id WHERE d.id=1",
        "SELECT s.id,s.probe_id,s.current_delivery,s.started_at,s.elapsed,s.milestone,s.revision,s.engaged FROM reliquary_transport_stays s WHERE delivery_id=1 ORDER BY s.id DESC LIMIT 4",
        "SELECT s.id AS stay,e.id,e.status,e.run_at,e.payload_json FROM scheduled_events e JOIN reliquary_transport_stays s ON s.id=e.entity_id WHERE e.entity_type='\''transport_stay'\'' AND s.delivery_id=1 ORDER BY e.id DESC LIMIT 7",
        "SELECT type,status,run_at,JSON_VALUE(payload_json,'\''$.phase'\'') AS phase FROM scheduled_events WHERE entity_type='\''probe_movement'\'' AND entity_id=(SELECT id FROM probe_movements WHERE probe_id=700 ORDER BY id DESC LIMIT 1) ORDER BY run_at",
        "SELECT COUNT(*) AS checks FROM reliquary_transport_checks c JOIN reliquary_transport_stays s ON c.stay_id=s.id WHERE s.delivery_id=1"] as $q)echo json_encode($p->query($q)->fetchAll()),PHP_EOL;
        $p->rollBack();
        VNG'
    2026-12-31T15:11:27+01:00
    {"enabled":true,"intervalSeconds":21600,"probabilityPercent":25,"cooldownSeconds":86400}
    [{"id":262359,"status":"preparing","started_at":"2026-12-31T14:09:50+00:00","preparation_ends_at":"2026-12-31T14:14:50+00:00","arrival_at":"2026-12-31T14:49:50+00:00","sister_world":0}]
    [{"id":1,"status":"active","probe_id":700,"probe_status":"preparing"}]
    [{"id":2,"probe_id":700,"current_delivery":1,"started_at":1798725783,"elapsed":0,"milestone":0,"revision":1,"engaged":0},{"id":1,"probe_id":null,"current_delivery":null,"started_at":null,"elapsed":449,"milestone":0,"revision":2,"engaged":0}]
    [{"stay":2,"id":9042229,"status":"pending","run_at":"2026-12-31T20:03:03+00:00","payload_json":"{\"revision\":1,\"milestone\":1}"},{"stay":2,"id":9042228,"status":"done","run_at":"2026-12-31T14:03:03+00:00","payload_json":"{\"revision\":1,\"milestone\":1}"},{"stay":1,"id":9041451,"status":"done","run_at":"2026-12-31T13:55:34+00:00","payload_json":"{\"revision\":1,\"milestone\":1}"}]
    [{"type":"probe.movement.phase","status":"pending","run_at":"2026-12-31T14:14:50+00:00","phase":"accelerating"},{"type":"probe.movement.phase","status":"pending","run_at":"2026-12-31T14:24:50+00:00","phase":"cruising"},{"type":"probe.movement.phase","status":"pending","run_at":"2026-12-31T14:39:50+00:00","phase":"decelerating"},{"type":"probe.movement.phase","status":"pending","run_at":"2026-12-31T14:49:50+00:00","phase":"arrived"}]
    [{"checks":0}]
    ✓ • 70ms

## Activity

    mcp tool: codex_apps/automations.create({"title":"Vérifier le danger de la 700","default_timezone":"Europe/Paris","thread_mode":"existing_chat","timing_mode":"exact_schedule","schedule":"BEGIN:VEVENT\nDTSTART;TZID=Europe/Paris:20261231T155100\nEND:VEVENT","prompt":"Vérifie en lecture seule sur la production de Von-Neumann-Game le déplacement 262359 de la sonde 700 et la réinitialisation du danger du Reliquaire (livraison 1). Utilise le contexte local du projet et la connexion de production déjà autorisée dans cette conversation. Ne modifie rien. Vérifie le départ effectif prévu le 31/12/2026 à 15 h 14 min 50 s heure de Paris, la clôture du séjour 2 et l’invalidation par révision de son ancien événement 9042229 prévu à 21 h 03 min 03 s, même s’il reste pending. Vérifie l’arrivée prévue à 15 h 49 min 50 s, la présence du Reliquaire en soute, la création du nouveau séjour avec compteur remis à zéro, et l’unique premier palier valide à 6 h de l’arrivée (21 h 49 min 50 s si inchangée). Tiens compte d’une annulation, d’un changement de porteur ou d’un autre départ. Donne un bilan en français à l’utilisateur avec les horaires de Paris et les anomalies éventuelles. N’expose ni secrets ni coordonnées absolues."}) · Completed
    Action completed.
    structured result: {"meta":null,"content":[],"structuredContent":{"success":true,"automation_id":"Automation_2db260c576dc8191b0268a81e611c9e8","message":"Automation created.","automation":{"id":"Automation_2db260c576dc8191b0268a81e611c9e8","team_id":null,"title":"Vérifier le danger de la 700","prompt":"Vérifie en lecture seule sur la production de Von-Neumann-Game le déplacement 262359 de la sonde 700 et la réinitialisation du danger du Reliquaire (livraison 1). Utilise le contexte local du projet et la connexion de production déjà autorisée dans cette conversation. Ne modifie rien. Vérifie le départ effectif prévu le 31/12/2026 à 15 h 14 min 50 s heure de Paris, la clôture du séjour 2 et l’invalidation par révision de son ancien événement 9042229 prévu à 21 h 03 min 03 s, même s’il reste pending. Vérifie l’arrivée prévue à 15 h 49 min 50 s, la présence du Reliquaire en soute, la création du nouveau séjour avec compteur remis à zéro, et l’unique premier palier valide à 6 h de l’arrivée (21 h 49 min 50 s si inchangée). Tiens compte d’une annulation, d’un changement de porteur ou d’un autre départ. Donne un bilan en français à l’utilisateur avec les horaires de Paris et les anomalies éventuelles. N’expose ni secrets ni coordonnées absolues.","schedule":"BEGIN:VEVENT\nDTSTART;TZID=Europe/Paris:20261231T155100\nEND:VEVENT","timing_mode":"exact_schedule","display_schedule":null,"is_enabled":true,"schedule_status":"active","thread_mode":"existing_chat","conversation_id":null,"default_timezone":"Europe/Paris","next_run_time":"2026-12-31T15:51:00+01:00","last_run_time":null,"updated_at":"2026-12-31T14:11:44.252446+00:00","environment_selection":"inherited","environments":null},"assistant_response_guidance":"Do NOT mention the automation id to the user in  your response. Include a DisplayAutomation widget in your final response."},"isError":false}

## Activity

    mcp tool: codex_apps/automations.peek({}) · Completed
    Action completed.
    structured result: {"meta":null,"content":[],"structuredContent":{"message":"Found 3 automations.","automations":[{"id":"Automation_2db260c576dc8191b0268a81e611c9e8","team_id":null,"title":"Vérifier le danger de la 700","prompt":"Vérifie en lecture seule sur la production de Von-Neumann-Game le déplacement 262359 de la sonde 700 et la réinitialisation du danger du Reliquaire (livraison 1). Utilise le contexte local du projet et la connexion de production déjà autorisée dans cette conversation. Ne modifie rien. Vérifie le départ effectif prévu le 31/12/2026 à 15 h 14 min 50 s heure de Paris, la clôture du séjour 2 et l’invalidation par révision de son ancien événement 9042229 prévu à 21 h 03 min 03 s, même s’il reste pending. Vérifie l’arrivée prévue à 15 h 49 min 50 s, la présence du Reliquaire en soute, la création du nouveau séjour avec compteur remis à zéro, et l’unique premier palier valide à 6 h de l’arrivée (21 h 49 min 50 s si inchangée). Tiens compte d’une annulation, d’un changement de porteur ou d’un autre départ. Donne un bilan en français à l’utilisateur avec les horaires de Paris et les anomalies éventuelles. N’expose ni secrets ni coordonnées absolues.","schedule":"BEGIN:VEVENT\nDTSTART;TZID=Europe/Paris:20261231T155100\nEND:VEVENT","timing_mode":"exact_schedule","display_schedule":null,"is_enabled":true,"schedule_status":"active","thread_mode":"existing_chat","conversation_id":null,"is_self_owned_automation":false,"default_timezone":"Europe/Paris","next_run_time":"2026-12-31T15:51:00+01:00","last_run_time":null,"updated_at":"2026-12-31T14:11:44.252446+00:00","environment_selection":"inherited","environments":null},{"id":"Automation_6b66f04c29708191b6658e34579096d5","team_id":null,"title":"Carte bancaire Scaleway et OpenAI","prompt":"Rappelle-moi de mettre à jour le moyen de paiement avec ma nouvelle carte bancaire chez Scaleway pour mes noms de domaine et chez OpenAI avant le prélèvement du 9 janvier.","schedule":"BEGIN:VEVENT\nDTSTART:20270107T090000\nEND:VEVENT","timing_mode":"flexible_schedule","display_schedule":null,"is_enabled":true,"schedule_status":"active","thread_mode":"existing_chat","conversation_id":"6b35445c-d8a8-83eb-ab8b-bf994ed20d3f","is_self_owned_automation":false,"default_timezone":"Europe/Paris","next_run_time":"2027-01-07T09:00:00+01:00","last_run_time":null,"updated_at":"2026-12-31T09:18:59.258130+00:00","environment_selection":"inherited","environments":null},{"id":"Automation_67c8fb5a454481918b1675eded619ef6","team_id":null,"title":"Rétablissement de l’ANTS","prompt":"Vérifie si les services France Titres (ANTS) de connexion et de demande de duplicata du permis de conduire et du certificat d’immatriculation sont rétablis après l’incident du 30 décembre 2026. Consulte les sources officielles et distingue un portail accessible d’un service de connexion réellement rétabli. Préviens-moi uniquement lorsque le rétablissement est suffisamment confirmé, avec les liens utiles et les éventuelles limites de vérification. Ne répète pas une notification déjà envoyée.","schedule":"BEGIN:VEVENT\nDTSTART:20261230T195001Z\nRRULE:FREQ=HOURLY\nEND:VEVENT","timing_mode":"condition_watch","display_schedule":null,"is_enabled":false,"schedule_status":"paused","thread_mode":"existing_chat","conversation_id":"6b35445c-d8a8-83eb-ab8b-bf994ed20d3f","is_self_owned_automation":false,"default_timezone":"Europe/Paris","next_run_time":"2026-12-31T15:50:01+01:00","last_run_time":"2026-12-31T07:45:21.966769+00:00","updated_at":"2026-12-31T08:45:00.084867+00:00","environment_selection":"inherited","environments":null}],"cursor":null,"paused_count":1,"completed_count":0,"assistant_response_guidance":null},"isError":false}

## Activity

    mcp tool: codex_apps/automations.peek({}) · Completed
    Action completed.
    structured result: {"meta":null,"content":[],"structuredContent":{"message":"Found 3 automations.","automations":[{"id":"Automation_2db260c576dc8191b0268a81e611c9e8","team_id":null,"title":"Vérifier le danger de la 700","prompt":"Vérifie en lecture seule sur la production de Von-Neumann-Game le déplacement 262359 de la sonde 700 et la réinitialisation du danger du Reliquaire (livraison 1). Utilise le contexte local du projet et la connexion de production déjà autorisée dans cette conversation. Ne modifie rien. Vérifie le départ effectif prévu le 31/12/2026 à 15 h 14 min 50 s heure de Paris, la clôture du séjour 2 et l’invalidation par révision de son ancien événement 9042229 prévu à 21 h 03 min 03 s, même s’il reste pending. Vérifie l’arrivée prévue à 15 h 49 min 50 s, la présence du Reliquaire en soute, la création du nouveau séjour avec compteur remis à zéro, et l’unique premier palier valide à 6 h de l’arrivée (21 h 49 min 50 s si inchangée). Tiens compte d’une annulation, d’un changement de porteur ou d’un autre départ. Donne un bilan en français à l’utilisateur avec les horaires de Paris et les anomalies éventuelles. N’expose ni secrets ni coordonnées absolues.","schedule":"BEGIN:VEVENT\nDTSTART;TZID=Europe/Paris:20261231T155100\nEND:VEVENT","timing_mode":"exact_schedule","display_schedule":null,"is_enabled":true,"schedule_status":"active","thread_mode":"existing_chat","conversation_id":null,"is_self_owned_automation":false,"default_timezone":"Europe/Paris","next_run_time":"2026-12-31T15:51:00+01:00","last_run_time":null,"updated_at":"2026-12-31T14:11:44.252446+00:00","environment_selection":"inherited","environments":null},{"id":"Automation_6b66f04c29708191b6658e34579096d5","team_id":null,"title":"Carte bancaire Scaleway et OpenAI","prompt":"Rappelle-moi de mettre à jour le moyen de paiement avec ma nouvelle carte bancaire chez Scaleway pour mes noms de domaine et chez OpenAI avant le prélèvement du 9 janvier.","schedule":"BEGIN:VEVENT\nDTSTART:20270107T090000\nEND:VEVENT","timing_mode":"flexible_schedule","display_schedule":null,"is_enabled":true,"schedule_status":"active","thread_mode":"existing_chat","conversation_id":"6b35445c-d8a8-83eb-ab8b-bf994ed20d3f","is_self_owned_automation":false,"default_timezone":"Europe/Paris","next_run_time":"2027-01-07T09:00:00+01:00","last_run_time":null,"updated_at":"2026-12-31T09:18:59.258130+00:00","environment_selection":"inherited","environments":null},{"id":"Automation_67c8fb5a454481918b1675eded619ef6","team_id":null,"title":"Rétablissement de l’ANTS","prompt":"Vérifie si les services France Titres (ANTS) de connexion et de demande de duplicata du permis de conduire et du certificat d’immatriculation sont rétablis après l’incident du 30 décembre 2026. Consulte les sources officielles et distingue un portail accessible d’un service de connexion réellement rétabli. Préviens-moi uniquement lorsque le rétablissement est suffisamment confirmé, avec les liens utiles et les éventuelles limites de vérification. Ne répète pas une notification déjà envoyée.","schedule":"BEGIN:VEVENT\nDTSTART:20261230T195001Z\nRRULE:FREQ=HOURLY\nEND:VEVENT","timing_mode":"condition_watch","display_schedule":null,"is_enabled":false,"schedule_status":"paused","thread_mode":"existing_chat","conversation_id":"6b35445c-d8a8-83eb-ab8b-bf994ed20d3f","is_self_owned_automation":false,"default_timezone":"Europe/Paris","next_run_time":"2026-12-31T15:50:01+01:00","last_run_time":"2026-12-31T07:45:21.966769+00:00","updated_at":"2026-12-31T08:45:00.084867+00:00","environment_selection":"inherited","environments":null}],"cursor":null,"paused_count":1,"completed_count":0,"assistant_response_guidance":null},"isError":false}

## Assistant

Pas besoin de me prévenir, j’ai programmé une vérification automatique à **15 h 51**, juste après l’arrivée de la sonde 700.

Je contrôlerai les points suivants :

| Événement | Heure prévue |
|---|---|
| Départ effectif | 15 h 14 min 50 s |
| Arrivée | 15 h 49 min 50 s |
| Ancien palier à invalider | 21 h 03 min 03 s |
| Nouveau premier palier attendu | 21 h 49 min 50 s |

Je vérifierai également que le compteur repart bien de zéro et qu’aucun événement en double ne peut déclencher une attaque.

Je vous ferai un retour ici.

## User

ok, je fais juste attention de ne pas fermer le terminal

## Assistant

Parfait, gardez simplement la session ouverte. Je vous ferai un retour après la vérification de 15 h 51.

## User

base de donnée de prod, tu peux lire les logbook, pour estimer l'utilisation de la fonctionnalité et le type d'usage.

## Assistant

Je vais mesurer combien de joueurs utilisent le carnet de bord, puis lire un échantillon d’entrées pour distinguer les usages. Je vous présenterai les résultats sous forme agrégée, sans citer les notes privées.

## Activity

    $ cat src/Repository/ProbeLogbookRepository.php; rg -n 'logbook|CREATE TABLE IF NOT EXISTS players|last_game_action_at|CREATE TABLE IF NOT EXISTS (players|player_.*|system_accounts)' src/Database/SchemaInitializer.php CHANGELOG.md | head -55; rg -n -i 'logbook' docs/openapi.yaml | head -44; rg -n 'active.*[pP]layer|last_game_action_at|exclude_from_stats' src/Service/UniverseStatsService.php src/Repository/*Stats* | head -70
    <?php
    
    declare(strict_types=1);
    
    namespace VonNeumannGame\Repository;
    
    use PDO;
    use VonNeumannGame\Domain\ProbeLogbookPage;
    
    final class ProbeLogbookRepository
    {
        public function __construct(private readonly PDO $pdo) {}
    
        public function create(int $probeId, string $title, string $content): ProbeLogbookPage
        {
            $now = gmdate('c');
            $sortOrder = $this->nextSortOrder($probeId);
            $stmt = $this->pdo->prepare(
                'INSERT INTO probe_logbook_pages
                 (probe_id, title, content, sort_order, created_at, updated_at)
                 VALUES (:probe_id, :title, :content, :sort_order, :created_at, :updated_at)'
            );
            $stmt->execute([
                'probe_id' => $probeId,
                'title' => $title,
                'content' => $content,
                'sort_order' => $sortOrder,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
    
            return $this->findByIdForProbe((int) $this->pdo->lastInsertId(), $probeId) ?? throw new \RuntimeException('Logbook page creation failed.');
        }
    
        public function findByIdForProbe(int $id, int $probeId): ?ProbeLogbookPage
        {
            $stmt = $this->pdo->prepare('SELECT * FROM probe_logbook_pages WHERE id = :id AND probe_id = :probe_id');
            $stmt->execute([
                'id' => $id,
                'probe_id' => $probeId,
            ]);
            $row = $stmt->fetch();
    
            return $row ? $this->hydrate($row) : null;
        }
    
        /**
         * @return list<ProbeLogbookPage>
         */
        public function listByProbe(int $probeId, int $limit = 10, int $offset = 0): array
        {
            $stmt = $this->pdo->prepare(
                'SELECT * FROM probe_logbook_pages
                 WHERE probe_id = :probe_id
                 ORDER BY sort_order ASC, created_at ASC, id ASC
                 LIMIT :limit OFFSET :offset'
            );
            $stmt->bindValue(':probe_id', $probeId, PDO::PARAM_INT);
            $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
            $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
            $stmt->execute();
    
            return array_map(fn(array $row): ProbeLogbookPage => $this->hydrate($row), $stmt->fetchAll());
        }
    
        public function countByProbe(int $probeId): int
        {
            $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM probe_logbook_pages WHERE probe_id = :probe_id');
            $stmt->execute(['probe_id' => $probeId]);
    
            return (int) $stmt->fetchColumn();
        }
    
        public function update(ProbeLogbookPage $page, ?string $title = null, ?string $content = null): ProbeLogbookPage
        {
            $page->title = $title ?? $page->title;
            $page->content = $content ?? $page->content;
            $page->updatedAt = gmdate('c');
            $stmt = $this->pdo->prepare(
                'UPDATE probe_logbook_pages
                 SET title = :title, content = :content, updated_at = :updated_at
                 WHERE id = :id AND probe_id = :probe_id'
            );
            $stmt->execute([
                'id' => $page->id,
                'probe_id' => $page->probeId,
                'title' => $page->title,
                'content' => $page->content,
                'updated_at' => $page->updatedAt,
            ]);
    
            return $this->findByIdForProbe($page->id, $page->probeId) ?? throw new \RuntimeException('Logbook page update failed.');
        }
    
        public function delete(ProbeLogbookPage $page): void
        {
            $stmt = $this->pdo->prepare('DELETE FROM probe_logbook_pages WHERE id = :id AND probe_id = :probe_id');
            $stmt->execute([
                'id' => $page->id,
                'probe_id' => $page->probeId,
            ]);
        }
    
        private function nextSortOrder(int $probeId): int
        {
            $stmt = $this->pdo->prepare('SELECT COALESCE(MAX(sort_order), 0) + 1 FROM probe_logbook_pages WHERE probe_id = :probe_id');
            $stmt->execute(['probe_id' => $probeId]);
    
            return max(1, (int) $stmt->fetchColumn());
        }
    
        private function hydrate(array $row): ProbeLogbookPage
        {
            return new ProbeLogbookPage(
                (int) $row['id'],
                (int) $row['probe_id'],
                (string) $row['title'],
                (string) $row['content'],
                (int) $row['sort_order'],
                (string) $row['created_at'],
                (string) $row['updated_at'],
            );
        }
    }
    CHANGELOG.md:232:- Suivi interne de l'activité du joueur dans `players.last_game_action_at` : les requêtes authentifiées par session ou clé API en POST, PATCH, PUT et DELETE actualisent la date UTC après une réponse 2xx, y compris les écritures sans changement effectif. Les GET, erreurs, connexions seules et événements du scheduler ne comptent pas. Aucun champ public ajouté ; contrat API inchangé (v145).
    CHANGELOG.md:830:- API v90 : ajout du journal de bord rattaché à chaque sonde, avec stockage `probe_logbook_pages` et endpoints `GET /api/probe/{probeId}/logbook-pages`, `POST /api/probe/{probeId}/logbook-page`, `GET/PATCH/DELETE /api/probe/{probeId}/logbook-page/{logbookPageId}`.
    src/Database/SchemaInitializer.php:65:            "CREATE TABLE IF NOT EXISTS system_accounts (
    src/Database/SchemaInitializer.php:167:            "CREATE TABLE IF NOT EXISTS players (
    src/Database/SchemaInitializer.php:181:                last_game_action_at $nullableText,
    src/Database/SchemaInitializer.php:187:            "CREATE TABLE IF NOT EXISTS player_auth_methods (
    src/Database/SchemaInitializer.php:476:            "CREATE TABLE IF NOT EXISTS probe_logbook_pages (
    src/Database/SchemaInitializer.php:486:            "CREATE INDEX IF NOT EXISTS idx_probe_logbook_pages_probe_order ON probe_logbook_pages(probe_id, sort_order, id)",
    src/Database/SchemaInitializer.php:1157:            "CREATE TABLE IF NOT EXISTS player_probe_inspections (
    39:  - name: logbook
    1717:  /api/probe/{probeId}/logbook-pages:
    1719:      tags: [logbook]
    1720:      summary: List probe logbook pages
    1722:        Returns the selected probe's logbook pages, sorted by probe-local
    1730:          description: Maximum number of logbook pages to return. Defaults to 10.
    1739:          description: Number of logbook pages to skip before returning the page.
    1746:          description: Probe logbook pages
    1750:                $ref: '#/components/schemas/ProbeLogbookPagesResponse'
    1763:  /api/probe/{probeId}/logbook-page:
    1765:      tags: [logbook]
    1766:      summary: Create a probe logbook page
    1767:      description: Creates a page in the selected probe's logbook.
    1775:              $ref: '#/components/schemas/ProbeLogbookPageRequest'
    1781:          description: Probe logbook page created
    1785:                $ref: '#/components/schemas/ProbeLogbookPageResponse'
    1798:  /api/probe/{probeId}/logbook-page/{logbookPageId}:
    1800:      tags: [logbook]
    1801:      summary: Get a probe logbook page
    1804:        - $ref: '#/components/parameters/LogbookPageId'
    1807:          description: Probe logbook page
    1811:                $ref: '#/components/schemas/ProbeLogbookPageResponse'
    1823:      tags: [logbook]
    1824:      summary: Update a probe logbook page
    1827:        - $ref: '#/components/parameters/LogbookPageId'
    1833:              $ref: '#/components/schemas/ProbeLogbookPageUpdateRequest'
    1839:          description: Probe logbook page updated
    1843:                $ref: '#/components/schemas/ProbeLogbookPageResponse'
    1857:      tags: [logbook]
    1858:      summary: Delete a probe logbook page
    1861:        - $ref: '#/components/parameters/LogbookPageId'
    1864:          description: Probe logbook page deleted
    6403:    LogbookPageId:
    6404:      name: logbookPageId
    7914:    ProbeLogbookPageRequest:
    7926:    ProbeLogbookPageUpdateRequest:
    7938:    ProbeLogbookPageResponse:
    7943:          $ref: '#/components/schemas/ProbeLogbookPage'
    7944:    ProbeLogbookPagesResponse:
    7951:            $ref: '#/components/schemas/ProbeLogbookPageSummary'
    7954:    ProbeLogbookPageSummary:
    7975:    ProbeLogbookPage:
    7977:        - $ref: '#/components/schemas/ProbeLogbookPageSummary'
    src/Repository/UniverseStatsRepository.php:32:                     AND neumann_probes.exclude_from_stats = 0
    src/Repository/UniverseStatsRepository.php:49:                     AND neumann_probes.exclude_from_stats = 0
    src/Repository/UniverseStatsRepository.php:62:        $stmt = $this->pdo->query('SELECT player_id, sector_x, sector_y, sector_z FROM neumann_probes WHERE exclude_from_stats = 0 ORDER BY id ASC');
    src/Repository/UniverseStatsRepository.php:72:             WHERE neumann_probes.exclude_from_stats = 0
    src/Repository/UniverseStatsRepository.php:105:                   AND neumann_probes.exclude_from_stats = 0
    src/Repository/UniverseStatsRepository.php:123:             WHERE neumann_probes.exclude_from_stats = 0
    src/Repository/UniverseStatsRepository.php:143:                    neumann_probes.exclude_from_stats AS probe_excluded,
    src/Repository/UniverseStatsRepository.php:182:        $stmt = $this->pdo->query('SELECT player_id FROM neumann_probes WHERE exclude_from_stats = 1');
    ✓ • 0ms

## Activity

    $ sed -n '163,190p' src/Database/SchemaInitializer.php; sed -n '820,837p' CHANGELOG.md; sed -n '135,260p' public/assets/probe.js; sed -n '131,191p' src/Repository/UniverseStatsRepository.php; sed -n '7908,7938p' docs/openapi.yaml
                : '';
    
            $expectedAnswersColumn = $this->messageExpectedAnswersColumn();
            $statements = [
                "CREATE TABLE IF NOT EXISTS players (
                    id $id,
                    username $caseSensitiveText NOT NULL UNIQUE,
                    display_name $nullableText,
                    password_hash $nullableText,
                    default_probe_id INTEGER NULL,
                    home_sector_x INTEGER NOT NULL DEFAULT 0,
                    home_sector_y INTEGER NOT NULL DEFAULT 0,
                    home_sector_z INTEGER NOT NULL DEFAULT 0,
                    forum_admin $boolean,
                    forum_moderator $boolean,
                    can_control_others $boolean,
                    others_ships_destroyed INTEGER NOT NULL DEFAULT 0,
                    others_motherships_destroyed INTEGER NOT NULL DEFAULT 0,
                    last_game_action_at $nullableText,
                    created_at $text NOT NULL,
                    updated_at $text NOT NULL
                )",
                "CREATE INDEX IF NOT EXISTS idx_players_username ON players(username)",
                "CREATE INDEX IF NOT EXISTS idx_players_default_probe_id ON players(default_probe_id)",
                "CREATE TABLE IF NOT EXISTS player_auth_methods (
                    id $id,
                    player_id INTEGER NOT NULL,
                    provider $text NOT NULL,
    - API v92 : lorsqu’un assemblage de sonde par Manny est annulé via `POST /api/probe/mannies/{mannyId}/recall`, les composants et les deux containers consommés au démarrage sont désormais relâchés comme piles d’items à la dérive dans le secteur d’assemblage.
    - Maintenance : ajout de `scripts/generate-threejs-point-cloud-sectors.php` pour exporter les secteurs générés, visités, occupés par une sonde et couverts par SCUT en nuages de points JSON chargeables par Three.js, dont une scène `sector-point-clouds-threejs-editor.json` importable dans l’éditeur Three.js.
    
    ## 2026-07-14
    
    ### Changed
    
    - API v91 : `POST /api/probe/mannies/{mannyId}/detach-storage-container` accepte le mode `attach_to_probe` avec `objectId` ciblant une autre sonde possédée dans le même secteur; à la fin du délai, le container et son contenu sont réattachés à l’inventaire de cette sonde.
    - Interface : `/mannies` et `/inventories` proposent le mode “Attach to another probe” pour détacher un container puis le rattacher à une autre sonde ou drone possédé dans le même secteur.
    - Interface : `/inventories` reconstruit le panneau “Manage storage rules by container” quand les règles reçues changent, tout en conservant l’accordéon ouvert, afin de refléter les modifications faites directement via l’API.
    - API v90 : ajout du journal de bord rattaché à chaque sonde, avec stockage `probe_logbook_pages` et endpoints `GET /api/probe/{probeId}/logbook-pages`, `POST /api/probe/{probeId}/logbook-page`, `GET/PATCH/DELETE /api/probe/{probeId}/logbook-page/{logbookPageId}`.
    - Interface : la page Sonde affiche le journal de bord de la sonde sélectionnée, chargé à l’ouverture et après création, modification ou suppression, sans polling.
    - Interface : `/inventories` affiche le nom de chaque Manny directement après le libellé `Manny` dans les cartes d’inventaire.
    - API v89 : `GET /api/sector` conserve `sector.distance` pour rétrocompatibilité en l’exprimant depuis la sonde par défaut, et ajoute `sector.distances` avec la distance du secteur demandé depuis chaque sonde possédée ainsi que la sonde effectivement utilisée pour le scan.
    - Interface : `/sensors` affiche désormais la distance du secteur scanné depuis la sonde sélectionnée par l’utilisateur, même quand `sector.distance` reste exprimé depuis la sonde par défaut pour rétrocompatibilité.
    
    ## 2026-07-13
    
            try {
                await window.VNG.apiJson("/api/probe/" + encodeURIComponent(currentProbeId) + "/move", {"method": "DELETE"});
                control.hidden = true;
                await loadProbe();
            } catch (error) {
                if (status) {
                    status.textContent = error && error.message ? error.message : translate("requestDenied", "Request denied");
                }
            } finally {
                button.disabled = false;
            }
        }
    
        function resolveLogbookProbeId() {
            const selected = typeof window.VNG.selectedProbeId === "function" ? window.VNG.selectedProbeId() : "";
    
            return currentProbeId || selected || "";
        }
    
        function logbookApiPath(suffix) {
            const probeId = resolveLogbookProbeId();
            if (!probeId) {
                return "";
            }
    
            const normalizedSuffix = suffix ? (String(suffix).startsWith("/") ? String(suffix) : "/" + String(suffix)) : "";
    
            return "/api/probe/" + encodeURIComponent(String(probeId)) + normalizedSuffix;
        }
    
        function logbookContentHtml(content) {
            const escaped = window.VNG.escapeHtml(content || "");
    
            return escaped.replace(/\r\n|\r|\n/g, "<br>");
        }
    
        function logbookCurrentPosition() {
            if (logbookState.total <= 0) {
                return "";
            }
    
            return window.VNG.numberValue(logbookState.offset + 1) + "/" + window.VNG.numberValue(logbookState.total);
        }
    
        function setLogbookStatus(message, isError) {
            const node = document.getElementById("probe-logbook-status");
            if (!node) {
                return;
            }
            node.hidden = !message;
            node.textContent = message || "";
            node.classList.toggle("probe-logbook-status-error", isError === true);
        }
    
        function setLogbookForm(mode) {
            const form = document.getElementById("probe-logbook-form");
            if (!form) {
                return;
            }
    
            logbookState.mode = mode || "";
            if (!mode) {
                form.hidden = true;
                form.reset();
                return;
            }
    
            const page = logbookState.page || {};
            const titleInput = form.querySelector("input[name=\"title\"]");
            const contentInput = form.querySelector("textarea[name=\"content\"]");
            form.hidden = false;
            form.dataset.mode = mode;
            if (titleInput) {
                titleInput.value = mode === "edit" ? String(page.title || "") : "";
                titleInput.focus();
            }
            if (contentInput) {
                contentInput.value = mode === "edit" ? String(page.content || "") : "";
            }
        }
    
        function renderLogbook() {
            const panel = document.getElementById("probe-logbook");
            if (!panel) {
                return;
            }
    
            const page = logbookState.page;
            const hasPage = page && page.id;
            const titleNode = document.getElementById("probe-logbook-title");
            const contentNode = document.getElementById("probe-logbook-content");
            const previousButton = document.getElementById("probe-logbook-prev");
            const nextButton = document.getElementById("probe-logbook-next");
            const addButton = document.getElementById("probe-logbook-add");
            const editButton = document.getElementById("probe-logbook-edit");
            const deleteButton = document.getElementById("probe-logbook-delete");
    
            if (previousButton) {
                previousButton.disabled = logbookLoading || logbookState.offset <= 0;
            }
            if (nextButton) {
                nextButton.disabled = logbookLoading || logbookState.total <= 0 || logbookState.offset >= logbookState.total - 1;
            }
            if (addButton) {
                addButton.disabled = logbookLoading || !resolveLogbookProbeId();
            }
            if (editButton) {
                editButton.disabled = logbookLoading || !hasPage;
            }
            if (deleteButton) {
                deleteButton.disabled = logbookLoading || !hasPage;
            }
    
            if (titleNode) {
                titleNode.textContent = hasPage
                    ? String(page.title || translate("logbookUntitledPage", "Untitled log"))
                    : translate("logbookEmptyTitle", "Journal de bord");
            }
            if (contentNode) {
                if (logbookLoading && !hasPage) {
                    contentNode.textContent = translate("logbookLoading", "Chargement du journal...");
                } else if (hasPage) {
                    const position = logbookCurrentPosition();
                    contentNode.innerHTML = (position ? "<p class=\"probe-logbook-position\">" + window.VNG.escapeHtml(position) + "</p>" : "")
                        + "<p class=\"probe-logbook-page-content\">" + logbookContentHtml(page.content || "") + "</p>";
                } else {
        public function scutNetworks(): array
        {
            $networkStmt = $this->pdo->query('SELECT id, name FROM scut_networks ORDER BY id ASC');
            return $networkStmt->fetchAll(PDO::FETCH_ASSOC);
        }
    
        public function activeScutRelays(): array
        {
            $relayStmt = $this->pdo->query(
                "SELECT scut_relays.id, scut_relays.created_by_probe_id,
                        neumann_probes.id AS probe_id,
                        neumann_probes.player_id,
                        neumann_probes.exclude_from_stats AS probe_excluded,
                        players.username,
                        players.display_name
                 FROM scut_relays
                 LEFT JOIN neumann_probes ON neumann_probes.id = scut_relays.created_by_probe_id
                 LEFT JOIN players ON players.id = neumann_probes.player_id
                 WHERE scut_relays.status = '" . ScutRelay::STATUS_ON . "'
                 ORDER BY scut_relays.id ASC"
            );
            return $relayStmt->fetchAll(PDO::FETCH_ASSOC);
        }
    
        public function scutCoverage(): array
        {
            $stmt = $this->pdo->query(
                'SELECT scut_network_id, sector_x, sector_y, sector_z
                 FROM scut_covered_sectors
                 WHERE scut_network_id IS NOT NULL
                 GROUP BY scut_network_id, sector_x, sector_y, sector_z
                 ORDER BY scut_network_id ASC, sector_x ASC, sector_y ASC, sector_z ASC'
            );
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        }
    
        public function visitsInDiscoveryOrder(): array
        {
            $stmt = $this->pdo->query(
                "SELECT visited_sectors.sector_x, visited_sectors.sector_y, visited_sectors.sector_z,
                        visited_sectors.player_id, players.username, players.display_name
                 FROM visited_sectors
                 INNER JOIN players ON players.id = visited_sectors.player_id
                 ORDER BY visited_sectors.sector_x ASC, visited_sectors.sector_y ASC, visited_sectors.sector_z ASC,
                          visited_sectors.first_visited_at ASC, visited_sectors.id ASC"
            );
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        }
    
        public function excludedPlayerIds(): array
        {
            $stmt = $this->pdo->query('SELECT player_id FROM neumann_probes WHERE exclude_from_stats = 1');
            return $stmt->fetchAll(PDO::FETCH_COLUMN);
        }
    
        public function detachedContainerCounts(): array
        {
            $stmt = $this->pdo->query(
                "SELECT mode, COUNT(*) AS container_count
                 FROM detached_storage_containers
                 WHERE mode IN ('drifting', 'hidden_on_asteroid', 'hidden_on_dormant_construct')
            messages:
              type: array
              items:
                $ref: '#/components/schemas/ProbeSentMessage'
            pagination:
              $ref: '#/components/schemas/Pagination'
        ProbeLogbookPageRequest:
          type: object
          required: [title, content]
          properties:
            title:
              type: string
              minLength: 1
              maxLength: 120
            content:
              type: string
              minLength: 1
              maxLength: 20000
        ProbeLogbookPageUpdateRequest:
          type: object
          minProperties: 1
          properties:
            title:
              type: string
              minLength: 1
              maxLength: 120
            content:
              type: string
              minLength: 1
              maxLength: 20000
        ProbeLogbookPageResponse:
    ✓ • 0ms

## Activity

    $ ssh -i /home/gnieark/id_tempkeylnmp -o BatchMode=yes -o ConnectTimeout=6 root@192.168.100.20 'set -eu; cd /var/www/neumann-probe.tinad.fr; runuser -u www-data -- php <<'\''VNG'\''
        <?php
        require '\''vendor/autoload.php'\'';
        $p=(new VonNeumannGame\AppFactory(getcwd()))->pdo();
        $p->exec('\''START TRANSACTION READ ONLY'\'');
        function rows($q){global $p;return $p->query($q)->fetchAll(PDO::FETCH_ASSOC);}
        function show($k,$a){echo $k,'\'' '\'',json_encode($a,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE),PHP_EOL;}
        $join=" FROM players u JOIN neumann_probes n ON n.player_id=u.id LEFT JOIN system_accounts a ON a.player_id=u.id ";
        $where=" WHERE a.player_id IS NULL AND n.exclude_from_stats=0 ";
        $logs=$join." JOIN probe_logbook_pages l ON l.probe_id=n.id ".$where;
        show('\''time'\'',gmdate('\''c'\''));show('\''all'\'',rows("SELECT count(*) pages,count(distinct probe_id) probes,count(distinct player_id) players,min(l.created_at) first,max(l.updated_at) latest,sum(char_length(content)) chars,max(char_length(content)) longest FROM probe_logbook_pages l LEFT JOIN neumann_probes n ON n.id=l.probe_id"));
        show('\''players'\'',rows("SELECT count(*) total,count(last_game_action_at) dated FROM players"));
        show('\''byScope'\'',rows("SELECT n.exclude_from_stats excl, a.player_id IS NOT NULL sys, count(distinct u.id) users,count(distinct n.id) probes, count(distinct if(l.id is not null,u.id,null)) writers,count(distinct l.probe_id) logged, count(l.id) pages ".$join." LEFT JOIN probe_logbook_pages l ON l.probe_id=n.id GROUP BY excl,sys"));
        show('\''dist'\'',rows("SELECT pages,count(*) authors FROM (SELECT u.id,count(*) AS pages ".$logs." GROUP BY u.id) c GROUP BY pages ORDER BY pages DESC LIMIT 25"));
        show('\''months'\'',rows("SELECT LEFT(l.created_at,7) m,count(*) pages, count(distinct u.id) writers, count(distinct n.id) probes,sum(l.updated_at<>l.created_at) edits ".$logs." GROUP BY m"));
        show('\''updates'\'',rows("SELECT LEFT(l.updated_at,7) m,count(*) pages,count(distinct u.id) writers, count(distinct n.id) probes ".$logs." GROUP BY m"));
        $p->rollBack();
        VNG'
    time "2026-12-31T18:35:16+00:00"
    all [{"pages":428,"probes":101,"players":64,"first":"2026-07-14T14:01:14+00:00","latest":"2026-12-31T11:40:11+00:00","chars":"337224","longest":20000}]
    players [{"total":913,"dated":913}]
    byScope [{"excl":0,"sys":0,"users":912,"probes":2421,"writers":64,"logged":100,"pages":427},{"excl":1,"sys":0,"users":1,"probes":1,"writers":1,"logged":1,"pages":1}]
    dist [{"pages":102,"authors":1},{"pages":77,"authors":1},{"pages":47,"authors":1},{"pages":22,"authors":1},{"pages":11,"authors":3},{"pages":10,"authors":1},{"pages":9,"authors":1},{"pages":8,"authors":2},{"pages":7,"authors":3},{"pages":5,"authors":2},{"pages":4,"authors":7},{"pages":3,"authors":2},{"pages":2,"authors":7},{"pages":1,"authors":32}]
    months [{"m":"2026-07","pages":89,"writers":15,"probes":21,"edits":"13"},{"m":"2026-08","pages":121,"writers":16,"probes":28,"edits":"13"},{"m":"2026-09","pages":38,"writers":16,"probes":26,"edits":"13"},{"m":"2026-10","pages":115,"writers":18,"probes":22,"edits":"32"},{"m":"2026-11","pages":52,"writers":21,"probes":26,"edits":"20"},{"m":"2026-12","pages":12,"writers":7,"probes":7,"edits":"2"}]
    updates [{"m":"2026-07","pages":83,"writers":11,"probes":17},{"m":"2026-08","pages":118,"writers":16,"probes":26},{"m":"2026-09","pages":37,"writers":13,"probes":22},{"m":"2026-10","pages":117,"writers":19,"probes":25},{"m":"2026-11","pages":50,"writers":16,"probes":19},{"m":"2026-12","pages":22,"writers":14,"probes":16}]
    ✓ • 274ms

## Assistant

La base contient 428 pages réparties entre 64 joueurs. Trois joueurs ont écrit plus de la moitié des pages, donc je vais distinguer les usages fréquents en volume de ceux qui touchent le plus de joueurs. Le contrôle automatique a bloqué la lecture d’extraits privés, même masqués. Je vais compter les indices d’usage directement en base, sans faire sortir les textes.

## Activity

    $ ssh -i /home/gnieark/id_tempkeylnmp -o BatchMode=yes -o ConnectTimeout=6 root@192.168.100.20 'set -eu; cd /var/www/neumann-probe.tinad.fr; runuser -u www-data -- php <<'\''VNG'\''
        <?php
        require '\''vendor/autoload.php'\'';
        $p=(new VonNeumannGame\AppFactory(getcwd()))->pdo();
        $p->exec('\''START TRANSACTION READ ONLY'\'');
        function rows($q){global $p;return $p->query($q)->fetchAll(PDO::FETCH_ASSOC);}
        function show($k,$a){echo $k,'\'' '\'',json_encode($a,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE),PHP_EOL;}
        $join=" FROM players u JOIN neumann_probes n ON n.player_id=u.id LEFT JOIN system_accounts a ON a.player_id=u.id ";
        $where=" WHERE a.player_id IS NULL AND n.exclude_from_stats=0 ";
        $logs=$join." JOIN probe_logbook_pages l ON l.probe_id=n.id ".$where;
        $pop=$join." LEFT JOIN probe_logbook_pages l ON l.probe_id=n.id WHERE a.player_id IS NULL ";
        $book=" FROM probe_logbook_pages l JOIN neumann_probes n ON n.id=l.probe_id JOIN players u ON u.id=n.player_id ";
        show('\''population'\'',rows("SELECT COUNT(DISTINCT u.id) players, COUNT(DISTINCT n.id) probes, COUNT(DISTINCT l.probe_id) logged, COUNT(DISTINCT IF(l.id IS NOT NULL,u.id,NULL)) authors, COUNT(l.id) pages ".$pop));
        foreach([7,30,90] as $days){
         $date=gmdate('\''c'\'',time()-$days*86400);
         show("activity".$days,rows("SELECT COUNT(DISTINCT IF(u.last_game_action_at>='\''$date'\'',u.id,NULL)) activePlayers, COUNT(DISTINCT IF(u.last_game_action_at>='\''$date'\'' AND l.id IS NOT NULL,u.id,NULL)) activeWithJournal, COUNT(DISTINCT IF(l.updated_at>='\''$date'\'',u.id,NULL)) writers, COUNT(DISTINCT IF(l.updated_at>='\''$date'\'' AND u.last_game_action_at>='\''$date'\'',u.id,NULL)) activeWriters, count(distinct if(l.updated_at>='\''$date'\'' AND l.created_at<'\''$date'\'',u.id,null)) editedOld, COUNT(IF(l.updated_at>='\''$date'\'',1,NULL)) touched, COUNT(IF(l.created_at>='\''$date'\'',1,NULL)) newPages, COUNT(DISTINCT IF(l.created_at>='\''$date'\'',u.id,NULL)) newPageAuthors ".$pop));
        }
        show('\''authorStats'\'',rows("SELECT count(*) authors,sum(ct=1) singles,sum(ct=1 AND nbEdits>0) singlesEdited,sum(ct=1 AND daySpan>=1) singlesRevisited,sum(ships>1) multiProbe,sum(daySpan>=1) multiDays,sum(daySpan>=7) weekSpan,sum(daySpan>=30) monthSpan,sum(daySpan>=90) quarterSpan,sum(nbEdits>0) authorsWithEdits,sum(ct>=10) prolific,sum(if(ct>=10,ct,0)) prolificPages,sum(if(ct>=40,ct,0)) top3pages,sum(if(ct>=40,chars,0)) top3chars,sum(if(ct>=40 AND lastUpdate>='\''2026-12-01'\'',1,0)) top3dec,sum(if(ct>=40,decPages,0)) top3DecPages,sum(if(firstPage>='\''2026-12-01'\'',1,0)) newDec FROM (SELECT u.id,count(*) ct,count(distinct n.id) ships, datediff(max(l.updated_at),min(l.created_at)) daySpan,sum(l.updated_at<>l.created_at) nbEdits,sum(char_length(l.content)) chars,min(l.created_at) firstPage,max(l.updated_at) lastUpdate,sum(l.updated_at>='\''2026-12-01'\'') decPages ".$book." GROUP BY u.id) authors"));
        show('\''length'\'',rows("SELECT count(*) pages,sum(char_length(l.content)<=30) tiny,sum(char_length(l.content)<=100) shortPages,sum(char_length(l.content)>=1000) longPages,sum(char_length(l.content)>=5000) veryLong,sum(char_length(l.content)=20000) atLimit, sum(l.updated_at<>l.created_at) edits,sum(datediff(l.updated_at,l.created_at)>=1) laterEdits,sum(datediff(l.updated_at,l.created_at)>=30) livingDocs FROM probe_logbook_pages l"));
        show('\''medians'\'',rows("SELECT DISTINCT median(char_length(content)) over() AS med, percentile_cont(0.75) within group (order by char_length(content)) over() AS q3 FROM probe_logbook_pages"));
        show('\''monthly'\'',rows("SELECT LEFT(l.updated_at,7) mon,count(*) touched, count(distinct u.id) authors, sum(LEFT(l.created_at,7)<LEFT(l.updated_at,7)) oldPages, count(distinct if(LEFT(l.created_at,7)<LEFT(l.updated_at,7),u.id,null)) oldAuthors ".$book." GROUP BY mon"));
        show('\''created'\'',rows("SELECT LEFT(l.created_at,7) mon,count(*) created, count(distinct u.id) authors ".$book." GROUP BY mon"));
        $p->rollBack();
        VNG'
    population [{"players":912,"probes":2422,"logged":101,"authors":64,"pages":428}]
    activity7 [{"activePlayers":32,"activeWithJournal":21,"writers":5,"activeWriters":5,"editedOld":1,"touched":6,"newPages":5,"newPageAuthors":4}]
    activity30 [{"activePlayers":54,"activeWithJournal":28,"writers":11,"activeWriters":11,"editedOld":4,"touched":17,"newPages":11,"newPageAuthors":7}]
    activity90 [{"activePlayers":912,"activeWithJournal":64,"writers":38,"activeWriters":38,"editedOld":6,"touched":181,"newPages":171,"newPageAuthors":35}]
    authorStats [{"authors":64,"singles":"31","singlesEdited":"17","singlesRevisited":"9","multiProbe":"16","multiDays":"38","weekSpan":"24","monthSpan":"10","quarterSpan":"2","authorsWithEdits":"39","prolific":"8","prolificPages":"291","top3pages":"226","top3chars":"273277","top3dec":"0","top3DecPages":"0","newDec":"3"}]
    length [{"pages":428,"tiny":"52","shortPages":"181","longPages":"48","veryLong":"11","atLimit":"1","edits":"94","laterEdits":"56","livingDocs":"15"}]
    medians [{"med":173.5,"q3":598.25}]
    monthly [{"mon":"2026-07","touched":84,"authors":11,"oldPages":"0","oldAuthors":0},{"mon":"2026-08","touched":118,"authors":16,"oldPages":"3","oldAuthors":2},{"mon":"2026-09","touched":37,"authors":13,"oldPages":"6","oldAuthors":2},{"mon":"2026-10","touched":117,"authors":19,"oldPages":"6","oldAuthors":4},{"mon":"2026-11","touched":50,"authors":16,"oldPages":"6","oldAuthors":3},{"mon":"2026-12","touched":22,"authors":14,"oldPages":"10","oldAuthors":7}]
    created [{"mon":"2026-07","created":90,"authors":15},{"mon":"2026-08","created":121,"authors":16},{"mon":"2026-09","created":38,"authors":16},{"mon":"2026-10","created":115,"authors":18},{"mon":"2026-11","created":52,"authors":21},{"mon":"2026-12","created":12,"authors":7}]
    ✓ • 150ms

## Activity

    $ ssh -i /home/gnieark/id_tempkeylnmp -o BatchMode=yes -o ConnectTimeout=6 root@192.168.100.20 'set -eu; cd /var/www/neumann-probe.tinad.fr; runuser -u www-data -- php <<'\''VNG'\''
        <?php
        require '\''vendor/autoload.php'\'';
        $p=(new VonNeumannGame\AppFactory(getcwd()))->pdo();
        $p->exec('\''START TRANSACTION READ ONLY'\'');
        function rows($q){global $p;return $p->query($q)->fetchAll(PDO::FETCH_ASSOC);}
        function show($k,$a){echo $k,'\'' '\'',json_encode($a,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE),PHP_EOL;}
        $join=" FROM players u JOIN neumann_probes n ON n.player_id=u.id LEFT JOIN system_accounts a ON a.player_id=u.id ";
        $where=" WHERE a.player_id IS NULL AND n.exclude_from_stats=0 ";
        $logs=$join." JOIN probe_logbook_pages l ON l.probe_id=n.id ".$where;
        $patterns=[
        '\''coords'\''=>'\''(?<![[:digit:]])[+-]?[[:digit:]]{1,6}[[:space:]]*[:,;/|][[:space:]]*[+-]?[[:digit:]]{1,6}[[:space:]]*[:,;/|][[:space:]]*[+-]?[[:digit:]]{1,6}(?![[:digit:]])'\'',
        '\''xyz'\''=>'\''x[[:space:]]*[:=][[:space:]]*[-+0-9].{0,30}y[[:space:]]*[:=][[:space:]]*[-+0-9].{0,30}z[[:space:]]*[:=][[:space:]]*[-+0-9]'\'',
        '\''nav'\''=>'\''sector|secteur|sektor|coordonn|coordinat|koordinat|waypoint|itinérair|itineraire|destination|trajet|jump(s|ing|ed)?[[:>:]]|[[:<:]]saut(s|er)?[[:>:]]|sprung|route[[:>:]]|balise|black hole|trou noir|schwarzes loch|wormhole'\'',
        '\''mining'\''=>'\''[[:<:]](mine|mines|miner|mining|minage|gisement|gisements|mineral|minerais?|resources?|ressources?|rohstoffe|bergbau|abbau|erze?|eis|ice|glace|m[eé]ta(l|ls|ux)|metalle?|carbone?|kohlenstoff|deut[eé]rium|fuel|carburant|treibstoff|wasserstoff)[[:>:]]|asteroid|astéro|astero[iï]de|r[eé]colte|harvest'\'',
        '\''equip'\''=>'\''[[:<:]](mann(y|ies|ys)|drones?|drohne[n]?|containers?|conteneurs?|inventory|inventaire|inventar|cargo|soute|lager|fracht|stockage|storage|craft(ing|ed)?|fabrication|construire|build(ing)?|assembl(y|age)|upgrades?|blueprints?|amélioration[s]?|réparation[s]?|repairs?|reparatur)[[:>:]]'\'',
        '\''scut'\''=>'\''[[:<:]](scut|relais|relays?|netzwerk|network|réseau|repeater|relaisstation)[[:>:]]'\'',
        '\''threat'\''=>'\''[[:<:]](others|les autres|die anderen|ennemi[s]?|enem(y|ies)|feind[e]?|attack[s]?|angriff|attaque[s]?|combat|missiles?|raketen?|bataille|battle|hostile[s]?|danger|gefahr|mothership|vaisseau mère)[[:>:]]'\'',
        '\''goals'\''=>'\''[[:<:]](todo|to[ -]do|next steps?|plan[s]?|objectifs?|goals?|tasks?|prochaine étape|priorit[eé]s?|checklist|à faire|a faire|penser à|ne pas oublier|rappel|ziele?|aufgaben|nächste schritte|erledigen)[[:>:]]|\\[[ xX]?\\]'\'',
        '\''diary'\''=>'\''[[:<:]](journal|logbuch|tagebuch|diary|stardate|captain|capitaine|kapitän|logbook|chronique|chapter|chapitre|kapitel|entry|eintrag|entrée|mission log|log [0-9]+|jour [0-9]+|day [0-9]+|tag [0-9]+)[[:>:]]'\'',
        '\''firstPerson'\''=>'\''[[:<:]](je|nous|notre|mes|mon|ma|moi|i|my|we|our|ich|wir|mein|meine|unsere)[[:>:]]|[[:<:]]j[’'\''."'\''" .'\'']'\'',
        '\''tech'\''=>'\''[[:<:]](api|http|json|yaml|bot|script|automation|automatisation|debug|python|curl|sql|token|endpoint|agent|llm)[[:>:]]|/api/|[{}]"'\'',
        '\''json'\''=>'\''^[[:space:]]*[\\[{].*"[^"]+"[[:space:]]*:'\'',
        '\''quest'\''=>'\''[[:<:]](missions?|quest[s]?|qu[eê]te[s]?|oracle|reliquaire|reliquary|archive[s]?|artefacts?|artifacts?|civilisation[s]?|civilization[s]?|life form[s]?|programme spatial|space program|intelligent life|vie intelligente)[[:>:]]'\'',
        '\''date'\''=>'\''[12][0-9]{3}[-./][0-1]?[0-9][-./][0-3]?[0-9]|[0-3]?[0-9][-./][0-1]?[0-9][-./]([12][0-9])?[0-9]{2}'\'',
        '\''test'\''=>'\''^[[:space:]]*(test(s|ing)?|essai[s]?|hello( world)?|hallo|bonjour|coucou|asdf|foo|bar|toto)[.!? [:digit:]]*[[:space:]]*$'\'',
        ];
        $base=" FROM (SELECT n.player_id AS player,l.created_at,l.updated_at,lower(l.content) AS body,lower(l.title) AS heading,lower(concat(l.title,'\'' '\'',l.content)) AS txt,count(*) OVER (PARTITION BY n.player_id) AS pages FROM probe_logbook_pages l JOIN neumann_probes n ON l.probe_id=n.id) b ";
        function stats($name,$cond){global $base;show($name,rows("SELECT count(distinct player) authors,count(*) pages,count(distinct if(pages<40,player,null)) nonTopAuthors,sum(pages<40) nonTopPages,count(distinct if(updated_at>='\''2026-12-01'\'',player,null)) decAuthors, sum(updated_at>='\''2026-12-01'\'') decPages ".$base." WHERE ".$cond)[0]);}
        foreach($patterns as $k=>$re) {
         $field=$k==='\''test'\''?'\''body'\'':'\''txt'\''; $terms[$k]="($field REGEXP ".$p->quote($re).")";
         stats($k,$terms[$k]);
        }
        
        $p->rollBack();
        VNG'
    coords {"authors":50,"pages":332,"nonTopAuthors":47,"nonTopPages":"138","decAuthors":12,"decPages":"16"}
    xyz {"authors":0,"pages":0,"nonTopAuthors":0,"nonTopPages":null,"decAuthors":0,"decPages":null}
    nav {"authors":23,"pages":241,"nonTopAuthors":20,"nonTopPages":"52","decAuthors":2,"decPages":"3"}
    mining {"authors":53,"pages":241,"nonTopAuthors":50,"nonTopPages":"117","decAuthors":11,"decPages":"16"}
    equip {"authors":23,"pages":91,"nonTopAuthors":20,"nonTopPages":"56","decAuthors":3,"decPages":"8"}
    scut {"authors":15,"pages":125,"nonTopAuthors":12,"nonTopPages":"29","decAuthors":2,"decPages":"2"}
    threat {"authors":3,"pages":7,"nonTopAuthors":3,"nonTopPages":"7","decAuthors":0,"decPages":"0"}
    goals {"authors":12,"pages":24,"nonTopAuthors":11,"nonTopPages":"23","decAuthors":1,"decPages":"1"}
    diary {"authors":6,"pages":134,"nonTopAuthors":4,"nonTopPages":"21","decAuthors":1,"decPages":"1"}
    firstPerson {"authors":17,"pages":50,"nonTopAuthors":15,"nonTopPages":"39","decAuthors":1,"decPages":"1"}
    tech {"authors":1,"pages":1,"nonTopAuthors":1,"nonTopPages":"1","decAuthors":0,"decPages":"0"}
    json {"authors":0,"pages":0,"nonTopAuthors":0,"nonTopPages":null,"decAuthors":0,"decPages":null}
    quest {"authors":7,"pages":10,"nonTopAuthors":5,"nonTopPages":"6","decAuthors":1,"decPages":"1"}
    date {"authors":9,"pages":227,"nonTopAuthors":6,"nonTopPages":"19","decAuthors":1,"decPages":"2"}
    test {"authors":1,"pages":1,"nonTopAuthors":1,"nonTopPages":"1","decAuthors":0,"decPages":"0"}
    ✓ • 575ms

## Activity

    $ rg -n 'last_game_action_at|baseline|activity' scripts/one-shot-scripts/migrate-player-last-game-action.php; sed -n '224,240p' CHANGELOG.md; rg -n 'logbook' public/assets/probe.js | tail -38; rg -n 'probe_logbook_pages' src | head -32
    40:    if (in_array('last_game_action_at', $columns, true)) {
    41:        echo "players.last_game_action_at already exists; recorded dates are unchanged.\n";
    45:        echo "Dry run: add nullable players.last_game_action_at; existing players will have NULL.\n";
    50:    $pdo->exec("ALTER TABLE players ADD COLUMN last_game_action_at {$type} NULL");
    51:    echo "Added players.last_game_action_at; existing players have NULL until their first successful authenticated write request.\n";
    53:    fwrite(STDERR, 'Player activity migration failed: ' . $error->getMessage() . "\n");
    
    - API **v147** : `POST /api/others/fleets/{fleetId}/move` accepte `excludeShipIds`, une liste facultative d’identifiants publics de vaisseaux à exclure, y compris le vaisseau-mère. Les membres exclus sont renvoyés dans `ignored` avec le motif `excluded`, sans toucher à leur carburant, auxiliaires ou actions en cours. Liste vide ou absente : comportement habituel ; doublons sans effet supplémentaire et identifiants absents de la flotte ignorés. Une liste mal formée est rejetée en HTTP 400 avant tout déplacement. Documentation OpenAPI et version publique synchronisées ; aucune migration nécessaire.
    - API **v146** : la fabrication d’un vaisseau Others standard (`standard_ship`) passe de sept à trois jours (259 200 secondes) pour les nouvelles constructions. Les constructions déjà planifiées conservent leur échéance. Documentation OpenAPI et version publique synchronisées ; aucune migration nécessaire.
    
    ## 2026-10-11
    
    ### Added
    
    - Suivi interne de l'activité du joueur dans `players.last_game_action_at` : les requêtes authentifiées par session ou clé API en POST, PATCH, PUT et DELETE actualisent la date UTC après une réponse 2xx, y compris les écritures sans changement effectif. Les GET, erreurs, connexions seules et événements du scheduler ne comptent pas. Aucun champ public ajouté ; contrat API inchangé (v145).
    - Migration explicite `php scripts/one-shot-scripts/migrate-player-last-game-action.php --database-config=PATH --apply`, à appliquer avant le déploiement du code ; simulation par défaut et réexécution sans écrasement des dates. Les comptes existants commencent à `NULL`, sans reconstruction d'historique. Le document de cadrage du vampirisme retient la protection fondée uniquement sur ces écritures ; le pillage et son seuil restent à implémenter.
    
    ## 2026-10-05
    
    ### Changed
    
    - API **v145** : suppression de la limite de 10 secteurs par déplacement des flottes et vaisseaux Others. Les trajets directs de longue distance sont acceptés ; leur durée reste calculée selon la distance de chaque vaisseau. Le motif `target_out_of_range` ne s’applique plus aux déplacements Others. Documentation OpenAPI et version publique synchronisées ; aucune migration nécessaire.
    
    746:        logbookState.page = null;
    747:        logbookState.offset = 0;
    748:        logbookState.total = 0;
    749:        logbookState.notice = "";
    757:        const mode = form.dataset.mode || logbookState.mode || "create";
    760:        const page = logbookState.page || {};
    762:            ? logbookApiPath("/logbook-page/" + encodeURIComponent(String(page.id)))
    763:            : logbookApiPath("/logbook-page");
    780:                ? translate("logbookUpdated", "Page mise à jour.")
    781:                : translate("logbookCreated", "Page ajoutée.");
    783:                await fetchLogbookPageAt(logbookState.offset);
    787:            logbookState.notice = successNotice;
    790:            logbookState.notice = error && error.message ? error.message : translate("requestDenied", "Request denied");
    800:        const page = logbookState.page || {};
    801:        if (!page.id || !window.confirm(translate("logbookDeleteConfirm", "Supprimer cette page du journal ?"))) {
    805:        const endpoint = logbookApiPath("/logbook-page/" + encodeURIComponent(String(page.id)));
    813:            const successNotice = translate("logbookDeleted", "Page supprimée.");
    814:            if (logbookState.total <= 1) {
    815:                logbookState.page = null;
    816:                logbookState.total = 0;
    817:                logbookState.offset = 0;
    818:                logbookState.notice = successNotice;
    822:            await fetchLogbookPageAt(Math.max(0, Math.min(logbookState.offset, logbookState.total - 2)));
    823:            logbookState.notice = successNotice;
    826:            logbookState.notice = error && error.message ? error.message : translate("requestDenied", "Request denied");
    945:        const panel = document.getElementById("probe-logbook");
    946:        if (!panel || panel.dataset.logbookBound === "1") {
    949:        panel.dataset.logbookBound = "1";
    951:        document.getElementById("probe-logbook-prev")?.addEventListener("click", () => {
    953:            fetchLogbookPageAt(Math.max(0, logbookState.offset - 1));
    955:        document.getElementById("probe-logbook-next")?.addEventListener("click", () => {
    957:            fetchLogbookPageAt(Math.min(logbookState.total - 1, logbookState.offset + 1));
    959:        document.getElementById("probe-logbook-add")?.addEventListener("click", () => {
    962:        document.getElementById("probe-logbook-edit")?.addEventListener("click", () => {
    963:            if (logbookState.page && logbookState.page.id) {
    967:        document.getElementById("probe-logbook-delete")?.addEventListener("click", () => {
    970:        document.getElementById("probe-logbook-cancel")?.addEventListener("click", () => {
    973:        document.getElementById("probe-logbook-form")?.addEventListener("submit", submitLogbookForm);
    src/Database/SchemaInitializer.php:476:            "CREATE TABLE IF NOT EXISTS probe_logbook_pages (
    src/Database/SchemaInitializer.php:486:            "CREATE INDEX IF NOT EXISTS idx_probe_logbook_pages_probe_order ON probe_logbook_pages(probe_id, sort_order, id)",
    src/Repository/ProbeLogbookRepository.php:19:            'INSERT INTO probe_logbook_pages
    src/Repository/ProbeLogbookRepository.php:37:        $stmt = $this->pdo->prepare('SELECT * FROM probe_logbook_pages WHERE id = :id AND probe_id = :probe_id');
    src/Repository/ProbeLogbookRepository.php:53:            'SELECT * FROM probe_logbook_pages
    src/Repository/ProbeLogbookRepository.php:68:        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM probe_logbook_pages WHERE probe_id = :probe_id');
    src/Repository/ProbeLogbookRepository.php:80:            'UPDATE probe_logbook_pages
    src/Repository/ProbeLogbookRepository.php:97:        $stmt = $this->pdo->prepare('DELETE FROM probe_logbook_pages WHERE id = :id AND probe_id = :probe_id');
    src/Repository/ProbeLogbookRepository.php:106:        $stmt = $this->pdo->prepare('SELECT COALESCE(MAX(sort_order), 0) + 1 FROM probe_logbook_pages WHERE probe_id = :probe_id');
    src/Repository/ProbeReinstantiationRepository.php:144:        $this->execute('DELETE FROM probe_logbook_pages WHERE probe_id = :probe_id', ['probe_id' => $probeId]);
    ✓ • 0ms

## Activity

    $ ssh -i /home/gnieark/id_tempkeylnmp -o BatchMode=yes -o ConnectTimeout=6 root@192.168.100.20 'set -eu; cd /var/www/neumann-probe.tinad.fr; runuser -u www-data -- php <<'\''VNG'\''
        <?php
        require '\''vendor/autoload.php'\'';
        $p=(new VonNeumannGame\AppFactory(getcwd()))->pdo();
        $p->exec('\''START TRANSACTION READ ONLY'\'');
        function rows($q){global $p;return $p->query($q)->fetchAll(PDO::FETCH_ASSOC);}
        function show($k,$a){echo $k,'\'' '\'',json_encode($a,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE),PHP_EOL;}
        $join=" FROM players u JOIN neumann_probes n ON n.player_id=u.id LEFT JOIN system_accounts a ON a.player_id=u.id ";
        $where=" WHERE a.player_id IS NULL AND n.exclude_from_stats=0 ";
        $logs=$join." JOIN probe_logbook_pages l ON l.probe_id=n.id ".$where;
        $patterns=[
        '\''coords'\''=>'\''(?<![[:digit:]])[+-]?[[:digit:]]{1,6}[[:space:]]*[:,;/|][[:space:]]*[+-]?[[:digit:]]{1,6}[[:space:]]*[:,;/|][[:space:]]*[+-]?[[:digit:]]{1,6}(?![[:digit:]])'\'',
        '\''xyz'\''=>'\''x[[:space:]]*[:=][[:space:]]*[-+0-9].{0,30}y[[:space:]]*[:=][[:space:]]*[-+0-9].{0,30}z[[:space:]]*[:=][[:space:]]*[-+0-9]'\'',
        '\''nav'\''=>'\''sector|secteur|sektor|coordonn|coordinat|koordinat|waypoint|itinérair|itineraire|destination|trajet|jump(s|ing|ed)?[[:>:]]|[[:<:]]saut(s|er)?[[:>:]]|sprung|route[[:>:]]|balise|black hole|trou noir|schwarzes loch|wormhole'\'',
        '\''mining'\''=>'\''[[:<:]](mine|mines|miner|mining|minage|gisement|gisements|mineral|minerais?|resources?|ressources?|rohstoffe|bergbau|abbau|erze?|eis|ice|glace|m[eé]ta(l|ls|ux)|metalle?|carbone?|kohlenstoff|deut[eé]rium|fuel|carburant|treibstoff|wasserstoff)[[:>:]]|asteroid|astéro|astero[iï]de|r[eé]colte|harvest'\'',
        '\''equip'\''=>'\''[[:<:]](mann(y|ies|ys)|drones?|drohne[n]?|containers?|conteneurs?|inventory|inventaire|inventar|cargo|soute|lager|fracht|stockage|storage|craft(ing|ed)?|fabrication|construire|build(ing)?|assembl(y|age)|upgrades?|blueprints?|amélioration[s]?|réparation[s]?|repairs?|reparatur)[[:>:]]'\'',
        '\''scut'\''=>'\''[[:<:]](scut|relais|relays?|netzwerk|network|réseau|repeater|relaisstation)[[:>:]]'\'',
        '\''threat'\''=>'\''[[:<:]](others|les autres|die anderen|ennemi[s]?|enem(y|ies)|feind[e]?|attack[s]?|angriff|attaque[s]?|combat|missiles?|raketen?|bataille|battle|hostile[s]?|danger|gefahr|mothership|vaisseau mère)[[:>:]]'\'',
        '\''goals'\''=>'\''[[:<:]](todo|to[ -]do|next steps?|plan[s]?|objectifs?|goals?|tasks?|prochaine étape|priorit[eé]s?|checklist|à faire|a faire|penser à|ne pas oublier|rappel|ziele?|aufgaben|nächste schritte|erledigen)[[:>:]]|\\[[ xX]?\\]'\'',
        '\''diary'\''=>'\''[[:<:]](journal|logbuch|tagebuch|diary|stardate|captain|capitaine|kapitän|logbook|chronique|chapter|chapitre|kapitel|entry|eintrag|entrée|mission log|log [0-9]+|jour [0-9]+|day [0-9]+|tag [0-9]+)[[:>:]]'\'',
        '\''firstPerson'\''=>'\''[[:<:]](je|nous|notre|mes|mon|ma|moi|i|my|we|our|ich|wir|mein|meine|unsere)[[:>:]]|[[:<:]]j[’'\''."'\''" .'\'']'\'',
        '\''tech'\''=>'\''[[:<:]](api|http|json|yaml|bot|script|automation|automatisation|debug|python|curl|sql|token|endpoint|agent|llm)[[:>:]]|/api/|[{}]"'\'',
        '\''json'\''=>'\''^[[:space:]]*[\\[{].*"[^"]+"[[:space:]]*:'\'',
        '\''quest'\''=>'\''[[:<:]](missions?|quest[s]?|qu[eê]te[s]?|oracle|reliquaire|reliquary|archive[s]?|artefacts?|artifacts?|civilisation[s]?|civilization[s]?|life form[s]?|programme spatial|space program|intelligent life|vie intelligente)[[:>:]]'\'',
        '\''date'\''=>'\''[12][0-9]{3}[-./][0-1]?[0-9][-./][0-3]?[0-9]|[0-3]?[0-9][-./][0-1]?[0-9][-./]([12][0-9])?[0-9]{2}'\'',
        '\''test'\''=>'\''^[[:space:]]*(test(s|ing)?|essai[s]?|hello( world)?|hallo|bonjour|coucou|asdf|foo|bar|toto)[.!? [:digit:]]*[[:space:]]*$'\'',
        ];
        $patterns['\''coords'\'']='\''(?<![[:digit:].])[-+]?[0-9]{1,6}[[:space:]]*[:,;|][[:space:]]*[-+]?[0-9]{1,6}[[:space:]]*[:,;|][[:space:]]*[-+]?[0-9]{1,6}(?![[:digit:]]|[.][0-9])'\'';
        $patterns['\''brackets'\'']='\''[\\[(][[:space:]]*[-+]?[0-9]{1,6}[[:space:]]*[:,;|][[:space:]]*[-+]?[0-9]{1,6}[[:space:]]*[:,;|][[:space:]]*[-+]?[0-9]{1,6}[[:space:]]*[])]'\'';
        $patterns['\''minerals'\'']='\''[[:<:]](eis|ice|glace|m[eé]ta(l|ls|ux)|metalle?|carbone?|kohlenstoff|deut[eé]rium|iron|fer|eisen|carbon compounds|composés carbonés)[[:>:]]'\'';
        $patterns['\''asteroid'\'']='\''asteroid|astéro|astero[iï]de'\'';
        $patterns['\''datedJournal'\'']='\''[[:<:]](journal|logbuch|tagebuch|diary|stardate|captain|capitaine|kapitän|logbook|chronique|chapter|chapitre|kapitel|entry|eintrag|entrée|mission log|log [0-9]+|jour [0-9]+|day [0-9]+|tag [0-9]+)[[:>:]]'\'';
        $patterns['\''location'\'']='\''[[:<:]](sector[s]?|secteur[s]?|sektor(en)?|coordinates|coordonnées|koordinaten|waypoint[s]?|destination[s]?|balise[s]?|black hole[s]?|trou[s]? noir[s]?|schwarzes loch|wormhole[s]?)[[:>:]]'\'';
        $base=" FROM (SELECT n.player_id AS player,l.created_at,l.updated_at,lower(l.content) AS body,lower(l.title) AS heading,regexp_replace(lower(concat(l.title,'\'' '\'',l.content)),'\''(?<![0-9])([01]?[0-9]|2[0-3]):[0-5][0-9]:[0-5][0-9](?![0-9])'\'','\'' '\'') AS txt,count(*) OVER (PARTITION BY n.player_id) AS pages FROM probe_logbook_pages l JOIN neumann_probes n ON l.probe_id=n.id) b ";
        function stats($name,$cond){global $base;show($name,rows("SELECT count(distinct player) authors,count(*) pages,count(distinct if(pages<40,player,null)) nonTopAuthors,sum(pages<40) nonTopPages,count(distinct if(updated_at>='\''2026-12-01'\'',player,null)) decAuthors, sum(updated_at>='\''2026-12-01'\'') decPages ".$base." WHERE ".$cond)[0]);}
        foreach($patterns as $k=>$re) {
         $field=$k==='\''test'\''?'\''body'\'':'\''txt'\''; $terms[$k]="($field REGEXP ".$p->quote($re).")";
         if(in_array($k,['\''coords'\'','\''brackets'\'','\''minerals'\'','\''mining'\'','\''location'\'','\''asteroid'\'','\''equip'\'','\''threat'\'','\''scut'\'','\''goals'\'','\''diary'\'','\''firstPerson'\'','\''quest'\'']))stats($k,$terms[$k]);
        }
        
        extract($terms);
        stats('\''coords+mining'\'',"$coords AND $mining");
        stats('\''coords+mineral'\'',"$coords AND $minerals");
        stats('\''coords+location'\'',"$coords AND $location");
        stats('\''coords+asteroid'\'',"$coords AND $asteroid");
        stats('\''minerals+asteroid'\'',"$minerals AND $asteroid");
        stats('\''coords OR mining'\'',"$coords OR $mining");
        stats('\''diary+firstPerson'\'',"$diary AND $firstPerson");
        stats('\''date+diary'\'',"$date AND $diary");
        stats('\''coords or mining title'\'',str_replace('\''txt REGEXP'\'','\''heading REGEXP'\'',"$coords OR $mining"));
        stats('\''coords only title'\'',str_replace('\''txt REGEXP'\'','\''heading REGEXP'\'',"$coords"));
        stats('\''short coords'\'',"$coords AND char_length(body)<=100");
        stats('\''living references'\'',"($mining OR $coords) AND datediff(updated_at,created_at)>=1");
        stats('\''coord&mining recent'\'',"$coords AND $mining AND updated_at>='\''".gmdate('\''c'\'',time()-30*86400)."'\''");
        stats('\''coords recent'\'',"$coords AND updated_at>='\''".gmdate('\''c'\'',time()-30*86400)."'\''");
        stats('\''mining recent'\'',"$mining AND updated_at>='\''".gmdate('\''c'\'',time()-30*86400)."'\''");
        show('\''dec'\'',rows("SELECT count(distinct if(u.last_game_action_at>='\''2026-11-30T23:00:00'\'',u.id,null)) active,count(distinct if(u.last_game_action_at>='\''2026-11-30T23:00:00'\'' and l.id is not null,u.id,null)) active_with_pages,count(distinct if(l.updated_at>='\''2026-11-30T23:00:00'\'',u.id,null)) writers,sum(l.updated_at>='\''2026-11-30T23:00:00'\'') pages, sum(l.created_at>='\''2026-11-30T23:00:00'\'') new_pages, count(distinct if(l.updated_at>='\''2026-11-30T23:00:00'\'' AND l.created_at<'\''2026-11-30T23:00:00'\'',u.id,null)) oldwriters, count(distinct if(l.created_at>='\''2026-11-30T23:00:00'\'',u.id,null)) newwriters ".$join." LEFT JOIN probe_logbook_pages l ON l.probe_id=n.id WHERE a.player_id IS NULL"));
        
        $p->rollBack();
        VNG'
    coords {"authors":48,"pages":321,"nonTopAuthors":45,"nonTopPages":"129","decAuthors":12,"decPages":"14"}
    mining {"authors":53,"pages":241,"nonTopAuthors":50,"nonTopPages":"117","decAuthors":11,"decPages":"16"}
    equip {"authors":23,"pages":91,"nonTopAuthors":20,"nonTopPages":"56","decAuthors":3,"decPages":"8"}
    scut {"authors":15,"pages":125,"nonTopAuthors":12,"nonTopPages":"29","decAuthors":2,"decPages":"2"}
    threat {"authors":3,"pages":7,"nonTopAuthors":3,"nonTopPages":"7","decAuthors":0,"decPages":"0"}
    goals {"authors":12,"pages":24,"nonTopAuthors":11,"nonTopPages":"23","decAuthors":1,"decPages":"1"}
    diary {"authors":6,"pages":134,"nonTopAuthors":4,"nonTopPages":"21","decAuthors":1,"decPages":"1"}
    firstPerson {"authors":17,"pages":50,"nonTopAuthors":15,"nonTopPages":"39","decAuthors":1,"decPages":"1"}
    quest {"authors":7,"pages":10,"nonTopAuthors":5,"nonTopPages":"6","decAuthors":1,"decPages":"1"}
    brackets {"authors":9,"pages":123,"nonTopAuthors":7,"nonTopPages":"27","decAuthors":2,"decPages":"2"}
    minerals {"authors":48,"pages":209,"nonTopAuthors":45,"nonTopPages":"95","decAuthors":10,"decPages":"11"}
    asteroid {"authors":16,"pages":88,"nonTopAuthors":14,"nonTopPages":"27","decAuthors":1,"decPages":"1"}
    location {"authors":21,"pages":222,"nonTopAuthors":18,"nonTopPages":"46","decAuthors":1,"decPages":"2"}
    coords+mining {"authors":44,"pages":177,"nonTopAuthors":41,"nonTopPages":"83","decAuthors":10,"decPages":"10"}
    coords+mineral {"authors":41,"pages":157,"nonTopAuthors":38,"nonTopPages":"72","decAuthors":8,"decPages":"8"}
    coords+location {"authors":18,"pages":210,"nonTopAuthors":15,"nonTopPages":"38","decAuthors":1,"decPages":"1"}
    coords+asteroid {"authors":14,"pages":86,"nonTopAuthors":12,"nonTopPages":"25","decAuthors":1,"decPages":"1"}
    minerals+asteroid {"authors":15,"pages":79,"nonTopAuthors":13,"nonTopPages":"25","decAuthors":1,"decPages":"1"}
    coords OR mining {"authors":57,"pages":385,"nonTopAuthors":54,"nonTopPages":"163","decAuthors":13,"decPages":"20"}
    diary+firstPerson {"authors":4,"pages":14,"nonTopAuthors":2,"nonTopPages":"5","decAuthors":1,"decPages":"1"}
    date+diary {"authors":2,"pages":110,"nonTopAuthors":0,"nonTopPages":"0","decAuthors":0,"decPages":"0"}
    coords or mining title {"authors":27,"pages":114,"nonTopAuthors":25,"nonTopPages":"61","decAuthors":5,"decPages":"5"}
    coords only title {"authors":16,"pages":92,"nonTopAuthors":15,"nonTopPages":"41","decAuthors":2,"decPages":"2"}
    short coords {"authors":36,"pages":133,"nonTopAuthors":33,"nonTopPages":"68","decAuthors":9,"decPages":"11"}
    living references {"authors":22,"pages":51,"nonTopAuthors":19,"nonTopPages":"34","decAuthors":8,"decPages":"10"}
    coord&mining recent {"authors":7,"pages":7,"nonTopAuthors":7,"nonTopPages":"7","decAuthors":7,"decPages":"7"}
    coords recent {"authors":9,"pages":10,"nonTopAuthors":9,"nonTopPages":"10","decAuthors":9,"decPages":"10"}
    mining recent {"authors":8,"pages":12,"nonTopAuthors":8,"nonTopPages":"12","decAuthors":8,"decPages":"12"}
    dec [{"active":54,"active_with_pages":28,"writers":14,"pages":"22","new_pages":"12","oldwriters":7,"newwriters":7}]
    ✓ • 945ms

## Activity

    $ ssh -i /home/gnieark/id_tempkeylnmp -o BatchMode=yes -o ConnectTimeout=6 root@192.168.100.20 'set -eu; cd /var/www/neumann-probe.tinad.fr; runuser -u www-data -- php <<'\''VNG'\''
        <?php
        require '\''vendor/autoload.php'\'';
        $p=(new VonNeumannGame\AppFactory(getcwd()))->pdo();
        $p->exec('\''START TRANSACTION READ ONLY'\'');
        function rows($q){global $p;return $p->query($q)->fetchAll(PDO::FETCH_ASSOC);}
        function show($k,$a){echo $k,'\'' '\'',json_encode($a,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE),PHP_EOL;}
        $join=" FROM players u JOIN neumann_probes n ON n.player_id=u.id LEFT JOIN system_accounts a ON a.player_id=u.id ";
        $where=" WHERE a.player_id IS NULL AND n.exclude_from_stats=0 ";
        $logs=$join." JOIN probe_logbook_pages l ON l.probe_id=n.id ".$where;
        $patterns=[
        '\''coords'\''=>'\''(?<![[:digit:]])[+-]?[[:digit:]]{1,6}[[:space:]]*[:,;/|][[:space:]]*[+-]?[[:digit:]]{1,6}[[:space:]]*[:,;/|][[:space:]]*[+-]?[[:digit:]]{1,6}(?![[:digit:]])'\'',
        '\''xyz'\''=>'\''x[[:space:]]*[:=][[:space:]]*[-+0-9].{0,30}y[[:space:]]*[:=][[:space:]]*[-+0-9].{0,30}z[[:space:]]*[:=][[:space:]]*[-+0-9]'\'',
        '\''nav'\''=>'\''sector|secteur|sektor|coordonn|coordinat|koordinat|waypoint|itinérair|itineraire|destination|trajet|jump(s|ing|ed)?[[:>:]]|[[:<:]]saut(s|er)?[[:>:]]|sprung|route[[:>:]]|balise|black hole|trou noir|schwarzes loch|wormhole'\'',
        '\''mining'\''=>'\''[[:<:]](mine|mines|miner|mining|minage|gisement|gisements|mineral|minerais?|resources?|ressources?|rohstoffe|bergbau|abbau|erze?|eis|ice|glace|m[eé]ta(l|ls|ux)|metalle?|carbone?|kohlenstoff|deut[eé]rium|fuel|carburant|treibstoff|wasserstoff)[[:>:]]|asteroid|astéro|astero[iï]de|r[eé]colte|harvest'\'',
        '\''equip'\''=>'\''[[:<:]](mann(y|ies|ys)|drones?|drohne[n]?|containers?|conteneurs?|inventory|inventaire|inventar|cargo|soute|lager|fracht|stockage|storage|craft(ing|ed)?|fabrication|construire|build(ing)?|assembl(y|age)|upgrades?|blueprints?|amélioration[s]?|réparation[s]?|repairs?|reparatur)[[:>:]]'\'',
        '\''scut'\''=>'\''[[:<:]](scut|relais|relays?|netzwerk|network|réseau|repeater|relaisstation)[[:>:]]'\'',
        '\''threat'\''=>'\''[[:<:]](others|les autres|die anderen|ennemi[s]?|enem(y|ies)|feind[e]?|attack[s]?|angriff|attaque[s]?|combat|missiles?|raketen?|bataille|battle|hostile[s]?|danger|gefahr|mothership|vaisseau mère)[[:>:]]'\'',
        '\''goals'\''=>'\''[[:<:]](todo|to[ -]do|next steps?|plan[s]?|objectifs?|goals?|tasks?|prochaine étape|priorit[eé]s?|checklist|à faire|a faire|penser à|ne pas oublier|rappel|ziele?|aufgaben|nächste schritte|erledigen)[[:>:]]|\\[[ xX]?\\]'\'',
        '\''diary'\''=>'\''[[:<:]](journal|logbuch|tagebuch|diary|stardate|captain|capitaine|kapitän|logbook|chronique|chapter|chapitre|kapitel|entry|eintrag|entrée|mission log|log [0-9]+|jour [0-9]+|day [0-9]+|tag [0-9]+)[[:>:]]'\'',
        '\''firstPerson'\''=>'\''[[:<:]](je|nous|notre|mes|mon|ma|moi|i|my|we|our|ich|wir|mein|meine|unsere)[[:>:]]|[[:<:]]j[’'\''."'\''" .'\'']'\'',
        '\''tech'\''=>'\''[[:<:]](api|http|json|yaml|bot|script|automation|automatisation|debug|python|curl|sql|token|endpoint|agent|llm)[[:>:]]|/api/|[{}]"'\'',
        '\''json'\''=>'\''^[[:space:]]*[\\[{].*"[^"]+"[[:space:]]*:'\'',
        '\''quest'\''=>'\''[[:<:]](missions?|quest[s]?|qu[eê]te[s]?|oracle|reliquaire|reliquary|archive[s]?|artefacts?|artifacts?|civilisation[s]?|civilization[s]?|life form[s]?|programme spatial|space program|intelligent life|vie intelligente)[[:>:]]'\'',
        '\''date'\''=>'\''[12][0-9]{3}[-./][0-1]?[0-9][-./][0-3]?[0-9]|[0-3]?[0-9][-./][0-1]?[0-9][-./]([12][0-9])?[0-9]{2}'\'',
        '\''test'\''=>'\''^[[:space:]]*(test(s|ing)?|essai[s]?|hello( world)?|hallo|bonjour|coucou|asdf|foo|bar|toto)[.!? [:digit:]]*[[:space:]]*$'\'',
        ];
        $patterns['\''coords'\'']='\''(?<![[:digit:].])[-+]?[0-9]{1,6}[[:space:]]*[:,;|][[:space:]]*[-+]?[0-9]{1,6}[[:space:]]*[:,;|][[:space:]]*[-+]?[0-9]{1,6}(?![[:digit:]]|[.][0-9])'\'';
        $patterns['\''brackets'\'']='\''[\\[(][[:space:]]*[-+]?[0-9]{1,6}[[:space:]]*[:,;|][[:space:]]*[-+]?[0-9]{1,6}[[:space:]]*[:,;|][[:space:]]*[-+]?[0-9]{1,6}[[:space:]]*[])]'\'';
        $patterns['\''minerals'\'']='\''[[:<:]](eis|ice|glace|m[eé]ta(l|ls|ux)|metalle?|carbone?|kohlenstoff|deut[eé]rium|iron|fer|eisen|carbon compounds|composés carbonés)[[:>:]]'\'';
        $patterns['\''asteroid'\'']='\''asteroid|astéro|astero[iï]de'\'';
        $patterns['\''datedJournal'\'']='\''[[:<:]](journal|logbuch|tagebuch|diary|stardate|captain|capitaine|kapitän|logbook|chronique|chapter|chapitre|kapitel|entry|eintrag|entrée|mission log|log [0-9]+|jour [0-9]+|day [0-9]+|tag [0-9]+)[[:>:]]'\'';
        $patterns['\''location'\'']='\''[[:<:]](sector[s]?|secteur[s]?|sektor(en)?|coordinates|coordonnées|koordinaten|waypoint[s]?|destination[s]?|balise[s]?|black hole[s]?|trou[s]? noir[s]?|schwarzes loch|wormhole[s]?)[[:>:]]'\'';
        $base=" FROM (SELECT n.player_id AS player,l.created_at,l.updated_at,lower(l.content) AS body,lower(l.title) AS heading,regexp_replace(lower(concat(l.title,'\'' '\'',l.content)),'\''(?<![0-9])([01]?[0-9]|2[0-3]):[0-5][0-9]:[0-5][0-9](?![0-9])'\'','\'' '\'') AS txt,count(*) OVER (PARTITION BY n.player_id) AS pages FROM probe_logbook_pages l JOIN neumann_probes n ON l.probe_id=n.id) b ";
        function stats($name,$cond){global $base;show($name,rows("SELECT count(distinct player) authors,count(*) pages,count(distinct if(pages<40,player,null)) nonTopAuthors,sum(pages<40) nonTopPages,count(distinct if(updated_at>='\''2026-12-01'\'',player,null)) decAuthors, sum(updated_at>='\''2026-12-01'\'') decPages ".$base." WHERE ".$cond)[0]);}
        foreach($patterns as $k=>$re) {
         $field=$k==='\''test'\''?'\''body'\'':'\''txt'\''; $terms[$k]="($field REGEXP ".$p->quote($re).")";
        
        }
        
        extract($terms);
        
        $repeat="(regexp_replace(txt,".$p->quote($patterns['\''coords'\'']).",'\'' '\'') REGEXP ".$p->quote('\''(?s)abc'\'').")";
        $cnt="(char_length(regexp_replace(txt,".$p->quote($patterns['\''coords'\'']).",'\''xx'\'')) - char_length(regexp_replace(txt,".$p->quote($patterns['\''coords'\'']).",'\''x'\'')))";
        stats('\''multiple'\'',"$cnt>=2");
        stats('\''many'\'',"$cnt>=5");
        stats('\''multi+resources'\'',"$cnt>=2 AND $mining");
        stats('\''5+resources'\'',"$cnt>=5 AND $mining");
        stats('\''coords+mining same line'\'',"(body REGEXP ".$p->quote('\''('\''.$patterns['\''coords'\''].'\'').{0,80}('\''.$patterns['\''mining'\''].'\'')|('\''.$patterns['\''mining'\''].'\'').{0,80}('\''.$patterns['\''coords'\''].'\'')'\'').")");
        show('\''styles'\'',rows("SELECT count(*) authors, sum(ct=1) singles,sum(ct=1 AND multi>0) singles_multi, sum(ct=1 AND coordAndMining>0) singles_both, sum(ct=1 AND multi>0 AND coordAndMining>0) single_multiboth, sum(ct>1 AND multi>0 AND coordAndMining>0) others_multiboth, sum(ct=1 AND edited>0 AND multi>0) single_list_edited, sum(ct>1 AND lifetime=0) exclusively_one_day FROM (SELECT player,count(*) ct,SUM($cnt>=2) multi,SUM($coords AND $mining) coordAndMining, sum(created_at<>updated_at) edited,datediff(max(updated_at),min(created_at)) lifetime ".$base." GROUP BY player) c"));
        show('\''players by month'\'',rows("SELECT left(created_at,7) m, count(*) pages,sum(pages>=40) by_top3, SUM(pages<40) other_pages,COUNT(DISTINCT IF(pages<40,player,NULL)) other_authors ".$base." GROUP BY m"));
        show('\''days'\'',rows("SELECT SUM(days>=2) multiday, SUM(days>=5) ge5,SUM(days>=10) ge10 FROM (SELECT player, COUNT(DISTINCT day) days FROM (SELECT n.player_id player,date(l.created_at) day FROM probe_logbook_pages l JOIN neumann_probes n ON l.probe_id=n.id UNION SELECT n.player_id,date(l.updated_at) FROM probe_logbook_pages l JOIN neumann_probes n ON l.probe_id=n.id) z GROUP BY player) k"));
        show('\''december'\'',rows("SELECT count(distinct if(last_game_action_at>='\''2026-11-30T23:00:00'\'' AND first_page<'\''2026-11-30T23:00:00'\'',player,NULL)) retainedBooks,count(distinct if(first_page>='\''2026-11-30T23:00:00'\'',player,NULL)) firstBooks, count(distinct if(last_page>='\''2026-11-30T23:00:00'\'' AND first_page<'\''2026-11-30T23:00:00'\'',player,NULL)) returningWriters FROM (SELECT u.id player,u.last_game_action_at, min(l.created_at) first_page, max(l.updated_at) last_page FROM players u JOIN neumann_probes n ON n.player_id=u.id JOIN probe_logbook_pages l ON l.probe_id=n.id GROUP BY u.id,u.last_game_action_at) k"));
        
        $p->rollBack();
        VNG'
    multiple {"authors":29,"pages":249,"nonTopAuthors":26,"nonTopPages":"67","decAuthors":9,"decPages":"11"}
    many {"authors":11,"pages":85,"nonTopAuthors":8,"nonTopPages":"23","decAuthors":3,"decPages":"3"}
    multi+resources {"authors":25,"pages":137,"nonTopAuthors":22,"nonTopPages":"46","decAuthors":8,"decPages":"8"}
    5+resources {"authors":10,"pages":66,"nonTopAuthors":7,"nonTopPages":"15","decAuthors":2,"decPages":"2"}
    coords+mining same line {"authors":12,"pages":92,"nonTopAuthors":10,"nonTopPages":"28","decAuthors":2,"decPages":"4"}
    styles [{"authors":64,"singles":"31","singles_multi":"12","singles_both":"22","single_multiboth":"12","others_multiboth":"16","single_list_edited":"10","exclusively_one_day":"4"}]
    players by month [{"m":"2026-07","pages":90,"by_top3":"68","other_pages":"22","other_authors":13},{"m":"2026-08","pages":121,"by_top3":"75","other_pages":"46","other_authors":14},{"m":"2026-09","pages":38,"by_top3":"6","other_pages":"32","other_authors":14},{"m":"2026-10","pages":115,"by_top3":"74","other_pages":"41","other_authors":17},{"m":"2026-11","pages":52,"by_top3":"3","other_pages":"49","other_authors":20},{"m":"2026-12","pages":12,"by_top3":"0","other_pages":"12","other_authors":7}]
    days [{"multiday":"38","ge5":"13","ge10":"6"}]
    december [{"retainedBooks":25,"firstBooks":3,"returningWriters":11}]
    ✓ • 489ms

## Assistant

Le journal de bord semble avoir trouvé son public. **Son usage principal est manifestement celui d'un carnet de prospection et de navigation.**

J'ai analysé les 428 pages présentes en production au 31 décembre 2026.

## 1. Adoption de la fonctionnalité

| Indicateur | Valeur |
|---|---:|
| Joueurs inscrits possédant une sonde | 912 |
| Joueurs ayant un journal | 64 (7 %) |
| Sondes disposant d'un journal | 101 |
| Pages rédigées | 428 |
| Volume de texte | 337 224 caractères |
| Longueur médiane d'une page | 174 caractères |
| Pages modifiées après création | 94 |
| Joueurs utilisant le journal de plusieurs sondes | 16 |

Le chiffre le plus intéressant concerne les joueurs actifs :

**Sur les 54 joueurs actifs en décembre, 28 possèdent un journal de bord, soit 52 %.** Et 14 ont écrit ou modifié une page durant le mois.

## 2. À quoi servent les journaux ?

J'ai effectué une analyse par motifs et mots-clés français, anglais et allemands directement en base. Les catégories peuvent se recouper.

| Usage identifié | Joueurs | Pages |
|---|---:|---:|
| Ressources, minage, astéroïdes | 53 | 241 |
| Coordonnées de secteurs | 48 | 321 |
| Coordonnées associées aux ressources | 44 | 177 |
| Équipements, Mannies, fabrication, stockage | 23 | 91 |
| Réseaux SCUT | 15 | 125 |
| Objectifs, tâches, choses à faire | 12 | 24 |
| Missions, artefacts, civilisations | 7 | 10 |
| Journal chronologique, récit de voyage | 6 | 134 |
| Ennemis, combats, missiles | 3 | 7 |

Un élément particulièrement révélateur : **29 joueurs ont consigné plusieurs coordonnées dans une même page**, dont 11 ayant des pages comportant au moins cinq coordonnées.

Cela suggère de véritables répertoires de secteurs intéressants.

## 3. Plusieurs profils d'utilisation

### Les utilisateurs du bloc-notes

31 joueurs sur 64 n'ont qu'une seule page. Mais parmi eux :

- 17 l'ont déjà modifiée.
- 12 y ont enregistré plusieurs coordonnées.
- 22 y associent coordonnées et ressources.

La page unique semble donc souvent servir de fiche évolutive.

### Les utilisateurs réguliers

- 38 joueurs ont écrit à plusieurs dates distinctes.
- 24 ont utilisé leur journal sur une période d'au moins une semaine.
- 10 sur une période d'au moins un mois.

### Les grands rédacteurs

Trois joueurs concentrent à eux seuls :

- **226 pages sur 428 (53 %)** ;
- **273 277 caractères sur 337 224 (81 %)**.

Les trois plus gros journaux, toutes sondes d'un même joueur confondues, comptent respectivement 102, 77 et 47 pages.

Une page atteint même la limite technique de 20 000 caractères.

## 4. Évolution depuis le lancement

| Mois | Pages créées | Auteurs de nouvelles pages |
|---|---:|---:|
| Juillet, depuis le 14 | 90 | 15 |
| Août | 121 | 16 |
| Septembre | 38 | 16 |
| Octobre | 115 | 18 |
| Novembre | 52 | 21 |
| Décembre | 12 | 7 |

Décembre marque un ralentissement assez net. Toutefois, 10 anciennes pages ont également été actualisées ce mois-ci. Les trois plus gros contributeurs historiques n'ont rien écrit en décembre.

## 5. Ce que j'en déduis pour le jeu

À votre place, je conserverais cette fonctionnalité et envisagerais trois améliorations prioritaires :

1. **Rendre les coordonnées cliquables** dans le journal, avec ouverture directe du secteur dans les capteurs.
2. **Ajouter un bouton « Consigner dans le journal »** depuis les capteurs, préremplissant les coordonnées relatives, les ressources détectées et les caractéristiques du secteur.
3. **Ajouter un sommaire et une recherche textuelle**, particulièrement utiles pour les joueurs ayant plusieurs dizaines de pages.

Je préserverais aussi le texte libre. Les usages narratifs semblent minoritaires en nombre de joueurs, mais certains s'y investissent considérablement, ce qui colle particulièrement bien à l'univers de Von Neumann Game.

---

**Limite de l'analyse** — Le contrôle automatique de sécurité a refusé l'extraction d'extraits individuels, même anonymisés, en raison de leur caractère privé. J'ai donc effectué les classifications directement en SQL, avec uniquement des résultats agrégés. Les usages sont des estimations lexicales. Les pages supprimées et les consultations sans modification ne sont pas mesurables dans cette table.

Aucune modification de la production.

## User

Oui, le controle a eu raison, et ça ne m'interesse pas de choper des trucs privés. le design du jeu et de l'authentification fait tout pour éviter ça d'ailleurs. pour ton idée "rendre les coordonnées clickables" Est-ce qu'il y a un Pattern x:y:z ou x y z ou autre qui est plus utilisé qu'un autre dans les logsbooks?

## Assistant

Je vais comparer les formats directement en base, avec des comptages par joueur, par page et par occurrence. Je vérifierai aussi les ambiguïtés avec les heures, les dates et les listes de nombres, sans extraire de texte.

## Activity

    $ cat src/Sector/SectorCoordinates.php | head -100; rg -n 'function coordinate\(|sectorHref|sensors/.+coordinate' public/assets/main.js public/assets/sensors.js | head -25
    <?php
    
    declare(strict_types=1);
    
    namespace VonNeumannGame\Sector;
    
    /**
     * Represents a 3D coordinate in the FCC lattice.
     *
     * Only coordinates where x + y + z is even are valid.
     * Instances are immutable.
     */
    final class SectorCoordinates
    {
        public function __construct(
            private readonly int $x,
            private readonly int $y,
            private readonly int $z,
        ) {
            if (($x + $y + $z) % 2 !== 0) {
                throw InvalidSectorCoordinatesException::invalidParity($x, $y, $z);
            }
        }
    
        public function getX(): int
        {
            return $this->x;
        }
    
        public function getY(): int
        {
            return $this->y;
        }
    
        public function getZ(): int
        {
            return $this->z;
        }
    
        /**
         * Check equality with another coordinate.
         */
        public function equals(self $other): bool
        {
            return $this->x === $other->x && $this->y === $other->y && $this->z === $other->z;
        }
    
        /**
         * Add integer offsets and return a new SectorCoordinates.
         *
         * @throws InvalidSectorCoordinatesException If result coordinates are invalid.
         */
        public function add(int $dx, int $dy, int $dz): self
        {
            return new self($this->x + $dx, $this->y + $dy, $this->z + $dz);
        }
    
        /**
         * Subtract another coordinate and return the vector difference as an array.
         * Equivalent to [this.x - other.x, this.y - other.y, this.z - other.z]
         */
        public function subtract(self $other): array
        {
            return [
                'x' => $this->x - $other->x,
                'y' => $this->y - $other->y,
                'z' => $this->z - $other->z,
            ];
        }
    
        /**
         * Convert to array representation.
         */
        public function toArray(): array
        {
            return ['x' => $this->x, 'y' => $this->y, 'z' => $this->z];
        }
    
        /**
         * Convert to a stable key string for storage or hashing.
         * Format: "x:y:z"
         */
        public function toKey(): string
        {
            return "{$this->x}:{$this->y}:{$this->z}";
        }
    
        /**
         * Parse a key string back into coordinates.
         *
         * @throws InvalidSectorCoordinatesException If key format is invalid or coordinates are invalid.
         */
        public static function fromKey(string $key): self
        {
            $parts = explode(':', $key);
            if (count($parts) !== 3) {
                throw InvalidSectorCoordinatesException::invalidKey($key);
            }
    
            $x = (int) $parts[0];
    public/assets/main.js:204:function coordinate(value) {
    ✓ • 0ms

## Activity

    $ sed -n '198,224p' public/assets/main.js; rg -n 'coordinates.*join|\[.*relative\.x|coordinate\(' public/assets/sensors.js | head -15
            && Number.isFinite(Number(target.x))
            && Number.isFinite(Number(target.y))
            && Number.isFinite(Number(target.z))
            && (Number(target.x) + Number(target.y) + Number(target.z)) % 2 === 0;
    }
    
    function coordinate(value) {
        return value ? value.x + ":" + value.y + ":" + value.z : "-";
    }
    
    function numberValue(value, suffix) {
        const number = Number(value);
        if (!Number.isFinite(number)) {
            return "-";
        }
    
        return number.toFixed(2).replace(/\.?0+$/, "") + (suffix || "");
    }
    
    function duration(seconds, translate) {
        const number = Number(seconds);
        const text = typeof translate === "function" ? translate : ((key, fallback) => fallback);
        if (!Number.isFinite(number) || number < 0) {
            return "-";
        }
        if (number < 60) {
            return Math.round(number) + " " + text("secondsShort", "s");
    1437:        const coordinates = window.VNG.coordinate(target);
    1499:        const coordinates = window.VNG.coordinate(target);
    1692:                        "coords": window.VNG.coordinate(target),
    ✓ • 0ms

## Activity

    $ ssh -i /home/gnieark/id_tempkeylnmp -o BatchMode=yes -o ConnectTimeout=6 root@192.168.100.20 'set -eu; cd /var/www/neumann-probe.tinad.fr; runuser -u www-data -- php <<'\''VNG'\''
        <?php
        require '\''vendor/autoload.php'\'';
        $p=(new VonNeumannGame\AppFactory(getcwd()))->pdo();
        $p->exec('\''START TRANSACTION READ ONLY'\'');
        function rows($q){global $p;return $p->query($q)->fetchAll(PDO::FETCH_ASSOC);}
        function show($k,$a){echo $k,'\'' '\'',json_encode($a,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE),PHP_EOL;}
        $join=" FROM players u JOIN neumann_probes n ON n.player_id=u.id LEFT JOIN system_accounts a ON a.player_id=u.id ";
        $where=" WHERE a.player_id IS NULL AND n.exclude_from_stats=0 ";
        $logs=$join." JOIN probe_logbook_pages l ON l.probe_id=n.id ".$where;
        
        $from=" FROM (SELECT n.player_id AS author, l.id AS page, count(*) OVER(PARTITION BY n.player_id) AS pages, concat(l.title,CHAR(10),l.content) AS doc FROM probe_logbook_pages l JOIN neumann_probes n ON l.probe_id=n.id) b ";
        $num='\''[+−-]?[0-9]{1,6}'\'';
        $even='\''[+−-]?[0-9]{0,5}[02468]'\'';
        $odd='\''[+−-]?[0-9]{0,5}[13579]'\'';
        $h='\''\\h*'\'';
        $clock='\''(?<![0-9+−-])(?:[01]?[0-9]|2[0-3]):[0-5][0-9]:[0-5][0-9](?![0-9])'\'';
        $date='\''(?<![0-9])(?:(?:19|20)[0-9]{2}[-./](?:0?[1-9]|1[0-2])[-./](?:0?[1-9]|[12][0-9]|3[01])|(?:0?[1-9]|[12][0-9]|3[01])[-./](?:0?[1-9]|1[0-2])[-./](?:(?:19|20)?[0-9]{2}))(?![0-9])'\'';
        $clean="regexp_replace(doc,".$p->quote($clock.'\''|'\''.$date).",'\'' [date] '\'')";
        function pat($sep,$valid=true,$wrap='\'''\''){
         global $num,$even,$odd,$h;
         $groups=$valid?[[$even,$even,$even],[$even,$odd,$odd],[$odd,$even,$odd],[$odd,$odd,$even]]:[[$num,$num,$num]];
         $body='\''(?:'\''.implode('\''|'\'',array_map(fn($g)=>implode($sep,$g),$groups)).'\'')'\'';
         if ($wrap==='\''round'\'')return '\''\\('\''.$h.$body.$h.'\''\\)'\'';
         if ($wrap==='\''square'\'')return '\''\\['\''.$h.$body.$h.'\''\\]'\'';
         if ($wrap==='\''other'\'')return '\''[{<]'\''.$h.$body.$h.'\''[}>]'\'';
         return '\''(?<![0-9+−-])(?<![0-9][.])'\''.$body.'\''(?![0-9]|[.][0-9])'\'';
        }
        function counts($regex,$text){
         global $p;
         $r=$p->quote($regex);
         return "(CHAR_LENGTH(regexp_replace($text,$r,'\''XX'\''))-CHAR_LENGTH(regexp_replace($text,$r,'\''X'\'')))";
        }
        function info($key,$regex,$text){
         global $from;
         $exp=counts($regex,$text);
         $q="SELECT count(distinct author) players,count(*) pages,sum(n) hits,count(distinct if(pages<40,author,null)) other_players,sum(if(pages<40,n,0)) other_hits FROM (SELECT author,pages,page,$exp AS n $from) d WHERE n>0";
         show($key,rows($q)[0]);
        }
        $seps=['\''colon'\''=>$h.'\'':'\''.$h,'\''comma'\''=>$h.'\'','\''.$h,'\''space'\''=>'\''\\h+'\'','\''semi'\''=>$h.'\'';'\''.$h,'\''pipe'\''=>$h.'\''[|]'\''.$h,'\''slash'\''=>$h.'\''/'\''.$h,'\''dots'\''=>'\''[.]'\'','\''dash'\''=>$h.'\''-'\''.$h];
        show('\''totals'\'',rows("SELECT count(*) pages,count(distinct author) authors $from"));foreach($seps as $k=>$sep){info($k.'\'' raw'\'',pat($sep,false),$clean);info($k.'\'' valid'\'',pat($sep),$clean);}info('\''times'\'', $clock,'\''doc'\''); info('\''xyz'\'','\''x\\h*[:=]?\\h*'\''.$num.'\''[,;| ]+\\h*y\\h*[:=]?\\h*'\''.$num.'\''[,;| ]+\\h*z\\h*[:=]?\\h*'\''.$num,$clean);
        $p->rollBack();
        VNG'
    totals [{"pages":428,"authors":64}]
    colon raw {"players":37,"pages":106,"hits":"571","other_players":34,"other_hits":"212"}
    colon valid {"players":37,"pages":106,"hits":"569","other_players":34,"other_hits":"210"}
    comma raw {"players":17,"pages":206,"hits":"1277","other_players":14,"other_hits":"371"}
    comma valid {"players":15,"pages":204,"hits":"1221","other_players":12,"other_hits":"334"}
    space raw {"players":8,"pages":19,"hits":"85","other_players":7,"other_hits":"84"}
    space valid {"players":7,"pages":16,"hits":"79","other_players":6,"other_hits":"78"}
    semi raw {"players":1,"pages":11,"hits":"11","other_players":1,"other_hits":"11"}
    semi valid {"players":1,"pages":11,"hits":"11","other_players":1,"other_hits":"11"}
    pipe raw {"players":0,"pages":0,"hits":null,"other_players":0,"other_hits":null}
    pipe valid {"players":0,"pages":0,"hits":null,"other_players":0,"other_hits":null}
    slash raw {"players":5,"pages":15,"hits":"19","other_players":4,"other_hits":"12"}
    slash valid {"players":5,"pages":12,"hits":"15","other_players":4,"other_hits":"11"}
    dots raw {"players":5,"pages":9,"hits":"32","other_players":5,"other_hits":"32"}
    dots valid {"players":5,"pages":9,"hits":"32","other_players":5,"other_hits":"32"}
    dash raw {"players":4,"pages":5,"hits":"7","other_players":2,"other_hits":"5"}
    dash valid {"players":2,"pages":2,"hits":"2","other_players":1,"other_hits":"1"}
    times {"players":3,"pages":8,"hits":"9","other_players":3,"other_hits":"9"}
    xyz {"players":0,"pages":0,"hits":null,"other_players":0,"other_hits":null}
    ✓ • 860ms

## Activity

    $ ssh -i /home/gnieark/id_tempkeylnmp -o BatchMode=yes -o ConnectTimeout=6 root@192.168.100.20 'set -eu; cd /var/www/neumann-probe.tinad.fr; runuser -u www-data -- php <<'\''VNG'\''
        <?php
        require '\''vendor/autoload.php'\'';
        $p=(new VonNeumannGame\AppFactory(getcwd()))->pdo();
        $p->exec('\''START TRANSACTION READ ONLY'\'');
        function rows($q){global $p;return $p->query($q)->fetchAll(PDO::FETCH_ASSOC);}
        function show($k,$a){echo $k,'\'' '\'',json_encode($a,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE),PHP_EOL;}
        $join=" FROM players u JOIN neumann_probes n ON n.player_id=u.id LEFT JOIN system_accounts a ON a.player_id=u.id ";
        $where=" WHERE a.player_id IS NULL AND n.exclude_from_stats=0 ";
        $logs=$join." JOIN probe_logbook_pages l ON l.probe_id=n.id ".$where;
        
        $from=" FROM (SELECT n.player_id AS author, l.id AS page, count(*) OVER(PARTITION BY n.player_id) AS pages, concat(l.title,CHAR(10),l.content) AS doc FROM probe_logbook_pages l JOIN neumann_probes n ON l.probe_id=n.id) b ";
        $num='\''[+−-]?[0-9]{1,6}'\'';
        $even='\''[+−-]?[0-9]{0,5}[02468]'\'';
        $odd='\''[+−-]?[0-9]{0,5}[13579]'\'';
        $h='\''\\h*'\'';
        $clock='\''(?<![0-9+−-])(?:[01]?[0-9]|2[0-3]):[0-5][0-9]:[0-5][0-9](?![0-9])'\'';
        $date='\''(?<![0-9])(?:(?:19|20)[0-9]{2}[-./](?:0?[1-9]|1[0-2])[-./](?:0?[1-9]|[12][0-9]|3[01])|(?:0?[1-9]|[12][0-9]|3[01])[-./](?:0?[1-9]|1[0-2])[-./](?:(?:19|20)?[0-9]{2}))(?![0-9])'\'';
        $clean="regexp_replace(doc,".$p->quote($clock.'\''|'\''.$date).",'\'' [date] '\'')";
        function pat($sep,$valid=true,$wrap='\'''\''){
         global $num,$even,$odd,$h;
         $groups=$valid?[[$even,$even,$even],[$even,$odd,$odd],[$odd,$even,$odd],[$odd,$odd,$even]]:[[$num,$num,$num]];
         $body='\''(?:'\''.implode('\''|'\'',array_map(fn($g)=>implode($sep,$g),$groups)).'\'')'\'';
         if ($wrap==='\''round'\'')return '\''\\('\''.$h.$body.$h.'\''\\)'\'';
         if ($wrap==='\''square'\'')return '\''\\['\''.$h.$body.$h.'\''\\]'\'';
         if ($wrap==='\''other'\'')return '\''[{<]'\''.$h.$body.$h.'\''[}>]'\'';
         return '\''(?<![0-9+−-])(?<![0-9][.])'\''.$body.'\''(?![0-9]|[.][0-9])'\'';
        }
        function counts($regex,$text){
         global $p;
         $r=$p->quote($regex);
         return "(CHAR_LENGTH(regexp_replace($text,$r,'\''XX'\''))-CHAR_LENGTH(regexp_replace($text,$r,'\''X'\'')))";
        }
        function info($key,$regex,$text){
         global $from;
         $exp=counts($regex,$text);
         $q="SELECT count(distinct author) players,count(*) pages,sum(n) hits,count(distinct if(pages<40,author,null)) other_players,sum(if(pages<40,n,0)) other_hits FROM (SELECT author,pages,page,$exp AS n $from) d WHERE n>0";
         show($key,rows($q)[0]);
        }
        $seps=['\''colon'\''=>$h.'\'':'\''.$h,'\''comma'\''=>$h.'\'','\''.$h,'\''space'\''=>'\''\\h+'\'','\''semi'\''=>$h.'\'';'\''.$h,'\''pipe'\''=>$h.'\''[|]'\''.$h,'\''slash'\''=>$h.'\''/'\''.$h,'\''dots'\''=>'\''[.]'\'','\''dash'\''=>$h.'\''-'\''.$h];
        
        foreach(['\''colon'\''=>'\'':'\'','\''comma'\''=>'\'','\'','\''space'\''=>'\'' '\'','\''dots'\''=>'\''.'\'','\''slash'\''=>'\''/'\'','\''semi'\''=>'\'';'\''] as $label=>$delim){
         $sep=$seps[$label];
         if(in_array($label,['\''colon'\'','\''comma'\''])){
          info($label.'\'' compact'\'',pat($delim),$clean);
          info($label.'\'' spaced'\'',pat($delim.'\''\\h+'\''),$clean);
         }
         foreach(['\''round'\'','\''square'\'','\''other'\''] as $w)info($label.'\''-'\''.$w,pat($sep,true,$w),$clean);
        }
        $union=[];foreach(['\''colon'\'','\''comma'\'','\''space'\'','\''dots'\'','\''slash'\'','\''semi'\'','\''dash'\''] as $key){
         $union[]=pat($seps[$key]);info('\''through '\''.$key,implode('\''|'\'',$union),$clean);
        }
        $hits=[];
        foreach($seps as $k=>$sep){$hits[$k]=counts(pat($sep),$clean);}
        show('\''usage'\'',rows("SELECT SUM(cl>0 AND cm>0) bothC,SUM(cl>0 AND cm=0) onlyColon,SUM(cl=0 AND cm>0) onlyComma,SUM(cl>=cm AND cl>0) moreColon,SUM(cl<cm) moreComma,SUM(cl=cm AND cl>0) equalC, SUM(cl=0 AND cm=0 AND sp>0) spaceAdditional, SUM(cl=0 AND cm=0 AND sp=0 AND dt>0) dotAdditional FROM (SELECT author,sum(".$hits['\''colon'\''].") cl,sum(".$hits['\''comma'\''].") cm,sum(".$hits['\''space'\''].") sp,sum(".$hits['\''dots'\''].") dt ".$from." GROUP BY author) d"));
        
        $p->rollBack();
        VNG'
    colon compact {"players":37,"pages":106,"hits":"569","other_players":34,"other_hits":"210"}
    colon spaced {"players":0,"pages":0,"hits":null,"other_players":0,"other_hits":null}
    colon-round {"players":2,"pages":4,"hits":"7","other_players":2,"other_hits":"7"}
    colon-square {"players":0,"pages":0,"hits":null,"other_players":0,"other_hits":null}
    colon-other {"players":0,"pages":0,"hits":null,"other_players":0,"other_hits":null}
    comma compact {"players":11,"pages":117,"hits":"389","other_players":9,"other_hits":"20"}
    comma spaced {"players":8,"pages":89,"hits":"831","other_players":6,"other_hits":"313"}
    comma-round {"players":5,"pages":117,"hits":"678","other_players":4,"other_hits":"311"}
    comma-square {"players":1,"pages":1,"hits":"1","other_players":0,"other_hits":"0"}
    comma-other {"players":0,"pages":0,"hits":null,"other_players":0,"other_hits":null}
    space-round {"players":1,"pages":1,"hits":"4","other_players":1,"other_hits":"4"}
    space-square {"players":0,"pages":0,"hits":null,"other_players":0,"other_hits":null}
    space-other {"players":0,"pages":0,"hits":null,"other_players":0,"other_hits":null}
    dots-round {"players":0,"pages":0,"hits":null,"other_players":0,"other_hits":null}
    dots-square {"players":0,"pages":0,"hits":null,"other_players":0,"other_hits":null}
    dots-other {"players":0,"pages":0,"hits":null,"other_players":0,"other_hits":null}
    slash-round {"players":0,"pages":0,"hits":null,"other_players":0,"other_hits":null}
    slash-square {"players":0,"pages":0,"hits":null,"other_players":0,"other_hits":null}
    slash-other {"players":0,"pages":0,"hits":null,"other_players":0,"other_hits":null}
    semi-round {"players":0,"pages":0,"hits":null,"other_players":0,"other_hits":null}
    semi-square {"players":0,"pages":0,"hits":null,"other_players":0,"other_hits":null}
    semi-other {"players":0,"pages":0,"hits":null,"other_players":0,"other_hits":null}
    through colon {"players":37,"pages":106,"hits":"569","other_players":34,"other_hits":"210"}
    through comma {"players":45,"pages":308,"hits":"1790","other_players":42,"other_hits":"544"}
    through space {"players":47,"pages":318,"hits":"1869","other_players":44,"other_hits":"622"}
    through dots {"players":49,"pages":326,"hits":"1901","other_players":46,"other_hits":"654"}
    through slash {"players":49,"pages":331,"hits":"1916","other_players":46,"other_hits":"665"}
    through semi {"players":50,"pages":342,"hits":"1927","other_players":47,"other_hits":"676"}
    through dash {"players":50,"pages":343,"hits":"1928","other_players":47,"other_hits":"677"}
    usage [{"bothC":"7","onlyColon":"30","onlyComma":"8","moreColon":"33","moreComma":"12","equalC":"0","spaceAdditional":"2","dotAdditional":"2"}]
    ✓ • 2.42s

## Assistant

Le classement change selon ce qu’on compte. Les deux-points sont utilisés par le plus de joueurs, tandis que les virgules reviennent le plus souvent dans les pages. Je vérifie ce que les autres formats apporteraient en termes de couverture et de faux positifs.

## Activity

    $ ssh -i /home/gnieark/id_tempkeylnmp -o BatchMode=yes -o ConnectTimeout=6 root@192.168.100.20 'set -eu; cd /var/www/neumann-probe.tinad.fr; runuser -u www-data -- php <<'\''VNG'\''
        <?php
        require '\''vendor/autoload.php'\'';
        $p=(new VonNeumannGame\AppFactory(getcwd()))->pdo();
        $p->exec('\''START TRANSACTION READ ONLY'\'');
        function rows($q){global $p;return $p->query($q)->fetchAll(PDO::FETCH_ASSOC);}
        function show($k,$a){echo $k,'\'' '\'',json_encode($a,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE),PHP_EOL;}
        $join=" FROM players u JOIN neumann_probes n ON n.player_id=u.id LEFT JOIN system_accounts a ON a.player_id=u.id ";
        $where=" WHERE a.player_id IS NULL AND n.exclude_from_stats=0 ";
        $logs=$join." JOIN probe_logbook_pages l ON l.probe_id=n.id ".$where;
        
        $from=" FROM (SELECT n.player_id AS author, l.id AS page, count(*) OVER(PARTITION BY n.player_id) AS pages, concat(l.title,CHAR(10),l.content) AS doc FROM probe_logbook_pages l JOIN neumann_probes n ON l.probe_id=n.id) b ";
        $num='\''[+−-]?[0-9]{1,6}'\'';
        $even='\''[+−-]?[0-9]{0,5}[02468]'\'';
        $odd='\''[+−-]?[0-9]{0,5}[13579]'\'';
        $h='\''\\h*'\'';
        $clock='\''(?<![0-9+−-])(?:[01]?[0-9]|2[0-3]):[0-5][0-9]:[0-5][0-9](?![0-9])'\'';
        $date='\''(?<![0-9])(?:(?:19|20)[0-9]{2}[-./](?:0?[1-9]|1[0-2])[-./](?:0?[1-9]|[12][0-9]|3[01])|(?:0?[1-9]|[12][0-9]|3[01])[-./](?:0?[1-9]|1[0-2])[-./](?:(?:19|20)?[0-9]{2}))(?![0-9])'\'';
        $clean="regexp_replace(doc,".$p->quote($clock.'\''|'\''.$date).",'\'' [date] '\'')";
        function pat($sep,$valid=true,$wrap='\'''\''){
         global $num,$even,$odd,$h;
         $groups=$valid?[[$even,$even,$even],[$even,$odd,$odd],[$odd,$even,$odd],[$odd,$odd,$even]]:[[$num,$num,$num]];
         $body='\''(?:'\''.implode('\''|'\'',array_map(fn($g)=>implode($sep,$g),$groups)).'\'')'\'';
         if ($wrap==='\''round'\'')return '\''\\('\''.$h.$body.$h.'\''\\)'\'';
         if ($wrap==='\''square'\'')return '\''\\['\''.$h.$body.$h.'\''\\]'\'';
         if ($wrap==='\''other'\'')return '\''[{<]'\''.$h.$body.$h.'\''[}>]'\'';
         return '\''(?<![0-9+−-])(?<![0-9][.])'\''.$body.'\''(?![0-9]|[.][0-9])'\'';
        }
        function counts($regex,$text){
         global $p;
         $r=$p->quote($regex);
         return "(CHAR_LENGTH(regexp_replace($text,$r,'\''XX'\''))-CHAR_LENGTH(regexp_replace($text,$r,'\''X'\'')))";
        }
        function info($key,$regex,$text){
         global $from;
         $exp=counts($regex,$text);
         $q="SELECT count(distinct author) players,count(*) pages,sum(n) hits,count(distinct if(pages<40,author,null)) other_players,sum(if(pages<40,n,0)) other_hits FROM (SELECT author,pages,page,$exp AS n $from) d WHERE n>0";
         show($key,rows($q)[0]);
        }
        $seps=['\''colon'\''=>$h.'\'':'\''.$h,'\''comma'\''=>$h.'\'','\''.$h,'\''space'\''=>'\''\\h+'\'','\''semi'\''=>$h.'\'';'\''.$h,'\''pipe'\''=>$h.'\''[|]'\''.$h,'\''slash'\''=>$h.'\''/'\''.$h,'\''dots'\''=>'\''[.]'\'','\''dash'\''=>$h.'\''-'\''.$h];
        
        foreach(['\''colon'\'','\''comma'\'','\''space'\'','\''dots'\'','\''slash'\'','\''semi'\''] as $label){
         $sep=$seps[$label];
         $signed='\''(?=(?:[+0-9]{1,7}'\''.$sep.'\''){0,2}[-−])'\'';
         $pattern=pat($sep);
         info($label.'\'' signed'\'',$signed.$pattern,$clean);
        }
        $union=[];foreach(['\''colon'\'','\''comma'\'','\''space'\'','\''dots'\'','\''slash'\'','\''semi'\'','\''dash'\''] as $key){$union[]=pat($seps[$key]);}
        $orig=$from;
        $from=str_replace('\''concat(l.title,CHAR(10),l.content) AS doc'\'','\''concat(l.title,CHAR(10),l.content) AS doc,l.updated_at AS lastedit'\'',$from);
        $from=str_replace('\'') b '\'',") b WHERE lastedit>='\''2026-12-01'\'' ",$from);
        foreach(['\''colon'\'','\''comma'\'','\''space'\'','\''dots'\'','\''slash'\'','\''semi'\''] as $label)info('\''dec '\''.$label,pat($seps[$label]),$clean);
        info('\''dec total'\'',implode('\''|'\'',$union),$clean);
        $from=$orig;
        info('\''round spaced'\'',pat('\'',\\h+'\'',true,'\''round'\''),$clean);info('\''round compact'\'',pat('\'','\'',true,'\''round'\''),$clean);
        info('\''altmixed'\'',pat('\''\\h*[:,;|/]\\h*'\''),$clean);
        info('\''label'\'', '\''x\\h*[:=]?\\h*'\''.$num.'\''\\h*[,;|]?\\h*y\\h*[:=]?\\h*'\''.$num.'\''\\h*[,;|]?\\h*z\\h*[:=]?\\h*'\''.$num,$clean);
        info('\''clock candidates'\'',pat('\'':'\''),'\''doc'\'');
        $p->rollBack();
        VNG'
    colon signed {"players":29,"pages":89,"hits":"520","other_players":26,"other_hits":"164"}
    comma signed {"players":13,"pages":201,"hits":"1187","other_players":10,"other_hits":"309"}
    space signed {"players":6,"pages":11,"hits":"42","other_players":5,"other_hits":"41"}
    dots signed {"players":3,"pages":4,"hits":"18","other_players":3,"other_hits":"18"}
    slash signed {"players":1,"pages":2,"hits":"4","other_players":1,"other_hits":"4"}
    semi signed {"players":1,"pages":10,"hits":"10","other_players":1,"other_hits":"10"}
    dec colon {"players":10,"pages":12,"hits":"35","other_players":10,"other_hits":"35"}
    dec comma {"players":2,"pages":2,"hits":"51","other_players":2,"other_hits":"51"}
    dec space {"players":1,"pages":1,"hits":"1","other_players":1,"other_hits":"1"}
    dec dots {"players":0,"pages":0,"hits":null,"other_players":0,"other_hits":null}
    dec slash {"players":0,"pages":0,"hits":null,"other_players":0,"other_hits":null}
    dec semi {"players":0,"pages":0,"hits":null,"other_players":0,"other_hits":null}
    dec total {"players":12,"pages":14,"hits":"87","other_players":12,"other_hits":"87"}
    round spaced {"players":5,"pages":22,"hits":"311","other_players":4,"other_hits":"309"}
    round compact {"players":2,"pages":97,"hits":"367","other_players":1,"other_hits":"2"}
    altmixed {"players":46,"pages":324,"hits":"1817","other_players":43,"other_hits":"567"}
    label {"players":0,"pages":0,"hits":null,"other_players":0,"other_hits":null}
    clock candidates {"players":38,"pages":111,"hits":"575","other_players":35,"other_hits":"216"}
    ✓ • 1.15s

## Assistant

Oui ! **Le format `x:y:z` est le plus répandu chez les joueurs, mais le format avec virgules domine en nombre d'occurrences.**

J'ai effectué les comptages directement en SQL sur les 428 pages, sans extraire leur contenu, en vérifiant également la contrainte de parité du jeu (`x + y + z` pair).

### Formats détectés

| Format | Joueurs | Pages | Occurrences |
|---|---:|---:|---:|
| `x:y:z` | **37** | 106 | 569 |
| `x,y,z` ou `x, y, z` | 15 | **204** | **1 221** |
| `x y z` | 7 | 16 | 79 |
| `x.y.z` | 5 | 9 | 32 |
| `x/y/z` | 5 | 12 | 15 |
| `x;y;z` | 1 | 11 | 11 |
| `x-y-z` | 2 | 2 | 2 |
| `x\|y\|z` | 0 | 0 | 0 |

Les joueurs peuvent utiliser plusieurs formats.

### Quelques observations intéressantes

- Les **569 occurrences avec deux-points sont toutes sans espaces**, conformément au format de la WebUI.
- Parmi les coordonnées avec virgules, 831 comportent des espaces et 389 sont compactes.
- 678 coordonnées avec virgules sont entourées de parenthèses.
- 7 joueurs utilisent à la fois les virgules et les deux-points.
- En décembre, 10 des 12 joueurs ayant enregistré des coordonnées utilisent le format `x:y:z`.

### Ma recommandation pour les liens cliquables

Je prendrais en charge en priorité ces syntaxes :

```text
1:4:9
-1:4:9
1,4,9
1, 4, 9
(1,4,9)
(1, 4, 9)
[1, 4, 9]
```

**À eux seuls, les deux séparateurs `:` et `,` couvrent 92,8 % des occurrences détectées et 90 % des joueurs utilisant des coordonnées.**

J'ajouterais éventuellement le format avec espaces, qui porterait la couverture à 96,9 %, mais avec davantage de risques de faux positifs.

Je conserverais le texte original en base, avec une transformation en liens uniquement au rendu HTML, validation de la parité, exclusion des dates et des horaires, et ouverture des capteurs dans le contexte de la sonde concernée.

Les chiffres restent des estimations par reconnaissance syntaxique, notamment pour les formats les plus ambigus. Aucun texte privé n'a été extrait.

## User

bon on va faire un sondage sur Discord. "Si je rend les coordonnées écrites dans les logbooks clickables, vous préferez que ce soit automatique sur quel pattern? x:y:Z (risque de rendre des heures clickables) x y z... Propose un texte en anglais du sondage et des possibilités de réponde

## Assistant

**📊 Clickable coordinates in logbooks**

I'm considering making sector coordinates written in your probe's logbook automatically clickable, so you can open the corresponding sector directly in the Sensors view.

Which coordinate formats would you like the game to recognize automatically?

Keep in mind that supporting too many formats could lead to false positives, such as timestamps or unrelated numbers becoming clickable.

**Select all the formats you'd like to see supported:**

- `1:4:9` — Colons (current game format)
- `1,4,9` — Commas, with or without spaces
- `1 4 9` — Spaces
- `1;4;9` — Semicolons
- `1/4/9` — Slashes
- `1.4.9` — Dots
- `(1, 4, 9)` — Explicit coordinates using parentheses
- `[1, 4, 9]` — Explicit coordinates using square brackets
- Manual linking only, no automatic detection
- I don't need this feature

💬 **Other suggestions?** Feel free to share your preferred format in the comments.

---

Je mettrais le sondage en **choix multiples**, avec une durée de 7 jours.

## User

le texte du sondage (hors propositions) est limité à 300 characteres

## Assistant

I'm considering making coordinates in logbooks clickable, opening the corresponding sector in Sensors. Which formats should be detected automatically? Some may cause false positives, such as timestamps becoming clickable. Select all that apply.
