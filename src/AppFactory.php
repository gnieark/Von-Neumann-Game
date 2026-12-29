<?php

declare(strict_types=1);

namespace VonNeumannGame;

use PDO;
use VonNeumannGame\Auth\AuthService;
use VonNeumannGame\Auth\OAuthConfig;
use VonNeumannGame\Auth\OAuthService;
use VonNeumannGame\Config\Config;
use VonNeumannGame\Config\JsonConfigLoader;
use VonNeumannGame\Database\DatabaseConfig;
use VonNeumannGame\Database\DatabaseConnectionFactory;
use VonNeumannGame\Forum\ForumRepository;
use VonNeumannGame\Http\ApiKernel;
use VonNeumannGame\Repository\ApiKeyRepository;
use VonNeumannGame\Repository\AsteroidTrajectoryRepository;
use VonNeumannGame\Repository\DetachedStorageContainerRepository;
use VonNeumannGame\Repository\MannyRepository;
use VonNeumannGame\Repository\MissionRepository;
use VonNeumannGame\Repository\OthersAuditRepository;
use VonNeumannGame\Repository\OthersIdempotencyRepository;
use VonNeumannGame\Repository\OthersRepository;
use VonNeumannGame\Repository\NeumannProbeRepository;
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
use VonNeumannGame\RateLimit\PhpRedisScriptExecutor;
use VonNeumannGame\RateLimit\RedisTokenRateLimiter;
use VonNeumannGame\Service\MannyService;
use VonNeumannGame\Service\MissionService;
use VonNeumannGame\Service\MovementDurationCalculator;
use VonNeumannGame\Service\OthersService;
use VonNeumannGame\Service\ProbeMovementService;
use VonNeumannGame\Service\ProbeReinstantiationService;
use VonNeumannGame\Service\ProbeStorageService;
use VonNeumannGame\Service\SchedulerService;
use VonNeumannGame\Service\ScutNetworkService;
use VonNeumannGame\Service\SectorObservationService;
use VonNeumannGame\Service\WaypointBookmarkService;
use VonNeumannGame\Service\AsteroidTrajectory\AsteroidTrajectoryService;
use VonNeumannGame\Service\AutonomousUnitObservationService;
use VonNeumannGame\Service\AsteroidTrajectory\AccelerationPhaseHandler;
use VonNeumannGame\Service\AsteroidTrajectory\AsteroidTrajectoryPhaseProcessor;
use VonNeumannGame\Service\AsteroidTrajectory\ImpactDamageResolver;
use VonNeumannGame\Service\AsteroidTrajectory\PhaseHandlerRegistry;
use VonNeumannGame\Service\AsteroidTrajectory\SystemImpactPhaseHandler;
use VonNeumannGame\Service\AsteroidTrajectory\SectorTransferPhaseHandler;
use VonNeumannGame\Service\AsteroidTrajectory\BlackHoleOrbitPhaseHandler;
use VonNeumannGame\Service\AsteroidTrajectory\CaptureCalculator;
use VonNeumannGame\Sector\SectorContentGenerator;
use VonNeumannGame\Sector\SectorFileRepository;
use VonNeumannGame\Sector\SectorService;

final class AppFactory
{
    public function __construct(private readonly string $projectRoot) {}

    /** Administrative deletion uses the same cancellation handlers as API/scheduler losses. */
    public function mannyServiceForCleanup(PDO $pdo, SectorService $sectors): MannyService
    {
        $config = $this->gameplayConfig();
        $events = new ScheduledEventRepository($pdo);
        $probes = new NeumannProbeRepository($pdo, $config);
        $mannies = new MannyRepository($pdo, $config, scheduledEvents: $events);
        $items = new ProbeItemRepository($pdo);
        $containers = new StorageContainerRepository($pdo, $config);
        $improvements = new ProbeImprovementRepository($pdo);
        $storage = new ProbeStorageService($containers, $items, $mannies, $probes, $config, $improvements);
        $transfers = new \VonNeumannGame\Service\MannyStorageTransferService(
            new \VonNeumannGame\Database\StorageTransaction($pdo), new \VonNeumannGame\Repository\Storage\StorageLockRepository($pdo),
            new \VonNeumannGame\Repository\Storage\SectorStorageTransferRepository($pdo), new \VonNeumannGame\Repository\Storage\StorageReservationRepository($pdo),
            new \VonNeumannGame\Repository\Storage\InventoryTransferRepositoryFactory($pdo), new \VonNeumannGame\Repository\GerminationDepotRepository($pdo),
            new \VonNeumannGame\Repository\DetachedStorageContainerRepository($pdo), $containers, $mannies, $probes, $storage, probeLootingStorage: $this->probeLootingStorageService($pdo),
        );
        $scut = new ScutNetworkService(new ScutRelayRepository($pdo), new ScutNetworkRepository($pdo), $probes, new ProbeDamageWarningRepository($pdo));
        return new MannyService($mannies, $probes, $sectors, $items, $storage, $config, scut: $scut, improvements: $improvements, scheduledEvents: $events, sectorStorageTransfers: $transfers);
    }

    public function probeLootingTransferService(PDO $pdo): \VonNeumannGame\Service\ProbeLootingTransferService
    {
        $probes = new NeumannProbeRepository($pdo);
        $players = new PlayerRepository($pdo);
        $access = new \VonNeumannGame\Service\ProbeLootingAccessService($probes, $players,
            new \VonNeumannGame\Repository\PlayerProbeInspectionRepository($pdo), new StorageContainerRepository($pdo));
        $deliveries = new \VonNeumannGame\Repository\ProbeLootingAlertDeliveryRepository($pdo);
        $alerts = new ProbeDamageWarningRepository($pdo);
        $transaction = new \VonNeumannGame\Database\StorageTransaction($pdo, readCommitted: true);
        return new \VonNeumannGame\Service\ProbeLootingTransferService($access,
            new \VonNeumannGame\Service\ProbeInspectionService($access, $deliveries, $alerts, new ProbeMovementRepository($pdo), $transaction),
            $probes, $players, $transaction, new \VonNeumannGame\Repository\Storage\StorageLockRepository($pdo),
            new \VonNeumannGame\Repository\Storage\SectorStorageTransferRepository($pdo),
            new \VonNeumannGame\Repository\Storage\InventoryTransferRepositoryFactory($pdo), $deliveries, $alerts);
    }

    public function probeLootingStorageService(PDO $pdo): \VonNeumannGame\Service\ProbeLootingStorageService
    {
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
        $storageContainers = new StorageContainerRepository($pdo, $gameplayConfig);
        $logbook = new ProbeLogbookRepository($pdo);
        $messages = new ProbeMessageRepository($pdo);
        $scutRelays = new ScutRelayRepository($pdo);
        $scutNetworks = new ScutNetworkRepository($pdo);
        $damageWarnings = new ProbeDamageWarningRepository($pdo);
        $missions = new MissionRepository($pdo);
        $scut = new ScutNetworkService($scutRelays, $scutNetworks, $probes, $damageWarnings);
        $forum = new ForumRepository($pdo);
        $movements = new ProbeMovementRepository($pdo);
        $asteroidTrajectoryRepository = new AsteroidTrajectoryRepository($pdo);
        $sessions = new SessionRepository($pdo);
        $apiKeys = new ApiKeyRepository($pdo);
        $visitedSectors = new VisitedSectorRepository($pdo);
        $others = new OthersRepository($pdo);
        $sectorRepository = new SectorFileRepository($this->absolutePath((string) ($appConfig['universePath'] ?? 'data/universe')));
        $detachedContainers = new DetachedStorageContainerRepository($pdo);
        $depotRepository = new \VonNeumannGame\Repository\GerminationDepotRepository($pdo);
        $sectorService = new SectorService($sectorRepository, new SectorContentGenerator($universeConfig), (string) ($appConfig['worldSeed'] ?? 'default-world'), pdo: $pdo, detachedContainers: $detachedContainers, germinationDepots: $depotRepository, effects: new \VonNeumannGame\Repository\Storage\SectorEffectRepository($pdo), mannies: new MannyRepository($pdo, $gameplayConfig));
        $storage = new ProbeStorageService($storageContainers, $items, $mannies, $probes, $gameplayConfig, $improvements);
        $auth = new AuthService($players, $authMethods, $probes, $sessions, $visitedSectors, $storage, (int) ($appConfig['sessionTtlDays'] ?? 7), $mannies, $apiKeys, $sectorService, gameplayConfig: $gameplayConfig, universeConfig: $universeConfig);
        $durations = new MovementDurationCalculator(Config::getArray($gameplayConfig, 'movement'));
        $missionService = new MissionService($missions, $messages, $gameplayConfig, (string) ($appConfig['worldSeed'] ?? 'default-world'), $sectorService, $probes, $players, $damageWarnings,
            new \VonNeumannGame\Service\ReliquaryService(new \VonNeumannGame\Repository\ReliquaryRepository($pdo), $messages, $players, $damageWarnings, $sectorService, $gameplayConfig));
        $storageTransaction = new \VonNeumannGame\Database\StorageTransaction($pdo);
        $storageLocks = new \VonNeumannGame\Repository\Storage\StorageLockRepository($pdo);
        $transferRepository = new \VonNeumannGame\Repository\Storage\SectorStorageTransferRepository($pdo);
        $storageReservations = new \VonNeumannGame\Repository\Storage\StorageReservationRepository($pdo);
        $inventoryTransfers = new \VonNeumannGame\Repository\Storage\InventoryTransferRepositoryFactory($pdo);
        $storageActors = new \VonNeumannGame\Repository\Storage\StorageActorRepository($pdo);
        $sectorEffects = new \VonNeumannGame\Service\SectorEffectService(new \VonNeumannGame\Repository\Storage\SectorEffectRepository($pdo), $scheduledEvents, $sectorService);
        $anomalyBroadcasts = new \VonNeumannGame\Service\AnomalyBroadcastService(new \VonNeumannGame\Repository\Storage\AnomalyBroadcastRepository($pdo), $storageTransaction, $storageLocks, $scheduledEvents, new OthersAuditRepository($pdo));
        $mannyStorageTransfers = new \VonNeumannGame\Service\MannyStorageTransferService($storageTransaction, $storageLocks, $transferRepository, $storageReservations, $inventoryTransfers, $depotRepository, $detachedContainers, $storageContainers, $mannies, $probes, $storage, $gameplayConfig, probeLootingStorage: $this->probeLootingStorageService($pdo));
        $germinationDepots = new \VonNeumannGame\Service\GerminationDepotService($others, $scheduledEvents, $sectorService, $sectorEffects, $anomalyBroadcasts, $storageTransaction, $storageLocks, $storageActors, $depotRepository, $detachedContainers, mannyStorageTransfers: $mannyStorageTransfers);
        $storageTransfers = new \VonNeumannGame\Service\SectorStorageTransferService($storageTransaction, $storageLocks, $transferRepository, $inventoryTransfers, $depotRepository, $germinationDepots);
        $probeInspections = new \VonNeumannGame\Service\ProbeInspectionService(
            new \VonNeumannGame\Service\ProbeLootingAccessService($probes, $players, new \VonNeumannGame\Repository\PlayerProbeInspectionRepository($pdo), $storageContainers),
            new \VonNeumannGame\Repository\ProbeLootingAlertDeliveryRepository($pdo), $damageWarnings, $movements, $storageTransaction,
        );
        $bookmarks = new WaypointBookmarkService($items, $sectorService);
        $mannyService = new MannyService($mannies, $probes, $sectorService, $items, $storage, $gameplayConfig, $bookmarks, $missionService, $scut, $damageWarnings, $improvements, scheduledEvents: $scheduledEvents, movements: $movements, asteroidTrajectories: $asteroidTrajectoryRepository, germinationDepots: $germinationDepots, sectorStorageTransfers: $mannyStorageTransfers, probeInspections: $probeInspections);
        $asteroidTrajectoryService = new AsteroidTrajectoryService($asteroidTrajectoryRepository, $probes, $scheduledEvents, $sectorService, $gameplayConfig, $universeConfig, $damageWarnings, $others, $mannyService, $germinationDepots, $mannyStorageTransfers);
        $observations = new SectorObservationService($sectorService, $visitedSectors, config: $gameplayConfig, mannies: $mannies, asteroidTrajectories: $asteroidTrajectoryRepository, asteroidTrajectoryService: $asteroidTrajectoryService, language: $language);
        $reinstantiation = new ProbeReinstantiationService(new \VonNeumannGame\Repository\ProbeReinstantiationRepository($pdo), $players, $probes, $mannies, $visitedSectors, $storage, $sectorService, $damageWarnings, gameplayConfig: $gameplayConfig, universeConfig: $universeConfig, sectorChanges: new \VonNeumannGame\Service\OthersSectorService(new \VonNeumannGame\Repository\Storage\SectorEffectRepository($pdo), $sectorEffects, $sectorService), mannyService: $mannyService);
        $movementService = new ProbeMovementService($probes, $movements, $visitedSectors, $scheduledEvents, $sectorService, mannies: $mannies, storage: $storage, damageWarnings: $damageWarnings, missions: $missionService, improvements: $improvements, reinstantiation: $reinstantiation, scut: $scut, durations: $durations, worldSeed: (string) ($appConfig['worldSeed'] ?? 'default-world'), gameplayConfig: $gameplayConfig, others: $others, sectorStorageTransfers: $mannyStorageTransfers);
        $redisConfig = $this->redisConfig();
        $rateLimitConfig = Config::getArray($redisConfig, 'rateLimit');
        $rateLimiter = Config::bool($redisConfig, 'rateLimit.enabled', true)
            ? new RedisTokenRateLimiter(
                new PhpRedisScriptExecutor($redisConfig),
                Config::int($rateLimitConfig, 'maxRequests', 60),
                Config::int($rateLimitConfig, 'windowSeconds', 60),
                (string) ($redisConfig['keyPrefix'] ?? 'vng:'),
            )
            : null;

        $othersService = new OthersService($others, $scheduledEvents, $reinstantiation, new \VonNeumannGame\Repository\Others\OthersPersistence($pdo), $gameplayConfig, sectors: $sectorService, probes: $probes, alerts: $damageWarnings, mannies: $mannies, items: $items, scut: $scut, players: $players, germinationDepots: $germinationDepots, storageTransfers: $storageTransfers, mannyStorageTransfers: $mannyStorageTransfers);
        return new ApiKernel($auth, $players, $probes, $observations, $movementService, $visitedSectors, $mannyService, $items, $storage, $messages, $logbook, $damageWarnings, $forum, $missionService, $reinstantiation, $scut, $gameplayConfig, $improvements, $rateLimiter, $asteroidTrajectoryService, $others, new \VonNeumannGame\Service\OthersCommandService($storageTransaction, new OthersIdempotencyRepository($pdo), new OthersAuditRepository($pdo)), $othersService, new AutonomousUnitObservationService($mannies, $others), sectorStorageTransfers: $mannyStorageTransfers, probeCommands: new \VonNeumannGame\Repository\ProbeCommandRepository($pdo), probeLootingStorage: $this->probeLootingStorageService($pdo), language: $language);
    }

    public function schedulerService(?PDO $pdo = null): SchedulerService
    {
        return $this->schedulerComponents($pdo)[0];
    }

    public function interventionWorker(PDO $pdo, ?\Closure $request = null, ?array $config = null): \VonNeumannGame\Service\InterventionWorker
    {
        [, $service, $sectors] = $this->schedulerComponents($pdo);
        $config ??= $this->configLoader()->load('others-control-api');
        return new \VonNeumannGame\Service\InterventionWorker(
            new \VonNeumannGame\Repository\DispatchRepository($pdo), $service, $sectors,
            $this->gameplayConfig()['intelligentLife']['scenarios']['ancestral_reliquary']['transport'] ?? [],
            $config, $request ?? new \VonNeumannGame\Service\OthersControlClient($config));
    }

    private function schedulerComponents(?PDO $pdo): array
    {
        $pdo ??= $this->pdo();
        (new \VonNeumannGame\Repository\StorageMigrationRepository($pdo))->assertReady();
        $appConfig = $this->appConfig();
        $gameplayConfig = $this->gameplayConfig();
        $universeConfig = $this->universeConfig();
        $probes = new NeumannProbeRepository($pdo, $gameplayConfig);
        $scheduledEvents = new ScheduledEventRepository($pdo);
        $mannies = new MannyRepository($pdo, $gameplayConfig, $scheduledEvents);
        $items = new ProbeItemRepository($pdo);
        $storageContainers = new StorageContainerRepository($pdo, $gameplayConfig);
        $messages = new ProbeMessageRepository($pdo);
        $missions = new MissionRepository($pdo);
        $movements = new ProbeMovementRepository($pdo);
        $asteroidTrajectories = new AsteroidTrajectoryRepository($pdo);
        $others = new OthersRepository($pdo);
        $visitedSectors = new VisitedSectorRepository($pdo);
        $damageWarnings = new ProbeDamageWarningRepository($pdo);
        $sectorRepository = new SectorFileRepository($this->absolutePath((string) ($appConfig['universePath'] ?? 'data/universe')));
        $detachedContainers = new DetachedStorageContainerRepository($pdo);
        $depotRepository = new \VonNeumannGame\Repository\GerminationDepotRepository($pdo);
        $sectorService = new SectorService($sectorRepository, new SectorContentGenerator($universeConfig), (string) ($appConfig['worldSeed'] ?? 'default-world'), pdo: $pdo, detachedContainers: $detachedContainers, germinationDepots: $depotRepository, effects: new \VonNeumannGame\Repository\Storage\SectorEffectRepository($pdo), mannies: new MannyRepository($pdo, $gameplayConfig));
        $durations = new MovementDurationCalculator(Config::getArray($gameplayConfig, 'movement'));
        $improvements = new ProbeImprovementRepository($pdo);
        $storage = new ProbeStorageService($storageContainers, $items, $mannies, $probes, $gameplayConfig, $improvements);
        $players = new PlayerRepository($pdo);
        $scutRelays = new ScutRelayRepository($pdo);
        $scutNetworks = new ScutNetworkRepository($pdo);
        $scut = new ScutNetworkService($scutRelays, $scutNetworks, $probes, $damageWarnings);
        $missionService = new MissionService($missions, $messages, $gameplayConfig, (string) ($appConfig['worldSeed'] ?? 'default-world'), $sectorService, $probes, $players, $damageWarnings,
            new \VonNeumannGame\Service\ReliquaryService(new \VonNeumannGame\Repository\ReliquaryRepository($pdo), $messages, $players, $damageWarnings, $sectorService, $gameplayConfig));
        $storageTransaction = new \VonNeumannGame\Database\StorageTransaction($pdo);
        $storageLocks = new \VonNeumannGame\Repository\Storage\StorageLockRepository($pdo);
        $transferRepository = new \VonNeumannGame\Repository\Storage\SectorStorageTransferRepository($pdo);
        $storageReservations = new \VonNeumannGame\Repository\Storage\StorageReservationRepository($pdo);
        $inventoryTransfers = new \VonNeumannGame\Repository\Storage\InventoryTransferRepositoryFactory($pdo);
        $storageActors = new \VonNeumannGame\Repository\Storage\StorageActorRepository($pdo);
        $sectorEffects = new \VonNeumannGame\Service\SectorEffectService(new \VonNeumannGame\Repository\Storage\SectorEffectRepository($pdo), $scheduledEvents, $sectorService);
        $anomalyBroadcasts = new \VonNeumannGame\Service\AnomalyBroadcastService(new \VonNeumannGame\Repository\Storage\AnomalyBroadcastRepository($pdo), $storageTransaction, $storageLocks, $scheduledEvents, new OthersAuditRepository($pdo));
        $mannyStorageTransfers = new \VonNeumannGame\Service\MannyStorageTransferService($storageTransaction, $storageLocks, $transferRepository, $storageReservations, $inventoryTransfers, $depotRepository, $detachedContainers, $storageContainers, $mannies, $probes, $storage, $gameplayConfig, probeLootingStorage: $this->probeLootingStorageService($pdo));
        $germinationDepots = new \VonNeumannGame\Service\GerminationDepotService($others, $scheduledEvents, $sectorService, $sectorEffects, $anomalyBroadcasts, $storageTransaction, $storageLocks, $storageActors, $depotRepository, $detachedContainers, mannyStorageTransfers: $mannyStorageTransfers);
        $storageTransfers = new \VonNeumannGame\Service\SectorStorageTransferService($storageTransaction, $storageLocks, $transferRepository, $inventoryTransfers, $depotRepository, $germinationDepots);
        $probeInspections = new \VonNeumannGame\Service\ProbeInspectionService(
            new \VonNeumannGame\Service\ProbeLootingAccessService($probes, $players, new \VonNeumannGame\Repository\PlayerProbeInspectionRepository($pdo), $storageContainers),
            new \VonNeumannGame\Repository\ProbeLootingAlertDeliveryRepository($pdo), $damageWarnings, $movements, $storageTransaction,
        );
        $bookmarks = new WaypointBookmarkService($items, $sectorService);
        $mannyService = new MannyService($mannies, $probes, $sectorService, $items, $storage, $gameplayConfig, $bookmarks, $missionService, $scut, $damageWarnings, $improvements, scheduledEvents: $scheduledEvents, movements: $movements, asteroidTrajectories: $asteroidTrajectories, germinationDepots: $germinationDepots, sectorStorageTransfers: $mannyStorageTransfers, probeInspections: $probeInspections);
        $reinstantiation = new ProbeReinstantiationService(new \VonNeumannGame\Repository\ProbeReinstantiationRepository($pdo), $players, $probes, $mannies, $visitedSectors, $storage, $sectorService, $damageWarnings, gameplayConfig: $gameplayConfig, universeConfig: $universeConfig, sectorChanges: new \VonNeumannGame\Service\OthersSectorService(new \VonNeumannGame\Repository\Storage\SectorEffectRepository($pdo), $sectorEffects, $sectorService), mannyService: $mannyService);
        $movementService = new ProbeMovementService($probes, $movements, $visitedSectors, $scheduledEvents, $sectorService, mannies: $mannies, storage: $storage, damageWarnings: $damageWarnings, missions: $missionService, improvements: $improvements, reinstantiation: $reinstantiation, scut: $scut, durations: $durations, worldSeed: (string) ($appConfig['worldSeed'] ?? 'default-world'), gameplayConfig: $gameplayConfig, others: $others, sectorStorageTransfers: $mannyStorageTransfers);
        $trajectoryConfig = Config::getArray($gameplayConfig, 'asteroidTrajectories');
        $impactConfig = Config::getArray($trajectoryConfig, 'impact');
        $impactDamage = new ImpactDamageResolver(
            probeAutomaticDestructionSpeedC: Config::float($impactConfig, 'probeAutomaticDestructionSpeedC', 0.05),
            probeReferenceMassEarth: Config::float($impactConfig, 'probeReferenceAsteroidMassEarth', 0.00005),
            factorMinimum: Config::float($impactConfig, 'deterministicFactorMinimum', 0.9),
            factorMaximum: Config::float($impactConfig, 'deterministicFactorMaximum', 1.1),
            fragmentCountMinimum: Config::int($impactConfig, 'fragmentCountMinimum', 3),
            fragmentCountMaximum: Config::int($impactConfig, 'fragmentCountMaximum', 10),
            planetaryLossMinimum: Config::float($impactConfig, 'planetaryMassLossMinimumFraction', 0.01),
            planetaryLossMaximum: Config::float($impactConfig, 'planetaryMassLossMaximumFraction', 0.3),
        );
        $othersService = new OthersService($others, $scheduledEvents, $reinstantiation, new \VonNeumannGame\Repository\Others\OthersPersistence($pdo), $gameplayConfig, sectors: $sectorService, probes: $probes, alerts: $damageWarnings, mannies: $mannies, items: $items, scut: $scut, players: $players, germinationDepots: $germinationDepots, storageTransfers: $storageTransfers, mannyStorageTransfers: $mannyStorageTransfers);
        $trajectoryProcessor = new AsteroidTrajectoryPhaseProcessor(
            $asteroidTrajectories,
            new PhaseHandlerRegistry([
                new AccelerationPhaseHandler($asteroidTrajectories, $scheduledEvents, Config::int($trajectoryConfig, 'coastingDurationSeconds', 600)),
                new SystemImpactPhaseHandler($asteroidTrajectories, $sectorService, $probes, $movements, $impactDamage, $reinstantiation, $others, $othersService, $damageWarnings),
                new SectorTransferPhaseHandler(
                    $asteroidTrajectories,
                    $scheduledEvents,
                    $sectorService,
                    new CaptureCalculator(
                        Config::int(Config::getArray($trajectoryConfig, 'capture'), 'penaltyPercentPerStep', 10),
                        Config::float(Config::getArray($trajectoryConfig, 'capture'), 'minimumPlanetMassEarth', 3.0),
                    ),
                    Config::int($trajectoryConfig, 'sectorCrossingDurationSeconds', 86400),
                    Config::int(Config::getArray($gameplayConfig, 'movement.blackHoleTrap'), 'minDelaySeconds', 5400),
                    Config::int(Config::getArray($gameplayConfig, 'movement.blackHoleTrap'), 'maxDelaySeconds', 10800),
                    Config::float(Config::getArray($gameplayConfig, 'movement.blackHoleTrap'), 'minMass', 3.0),
                    Config::float(Config::getArray($gameplayConfig, 'movement.blackHoleTrap'), 'maxMass', 30.0),
                ),
                new BlackHoleOrbitPhaseHandler($asteroidTrajectories, $sectorService),
            ]),
        );

        return [new SchedulerService($scheduledEvents, $probes, $movements, $movementService, $mannyService, $trajectoryProcessor, $othersService, $sectorEffects, $anomalyBroadcasts,
            new \VonNeumannGame\Database\SchedulerRetryPolicy($appConfig['schedulerMiningRetryDelays'] ?? [1, 5, 15, 60, 300], $appConfig['schedulerMiningConflictAlertSeconds'] ?? 900),
            craftingRetries: new \VonNeumannGame\Database\SchedulerRetryPolicy($appConfig['schedulerCraftingRetryDelays'] ?? [1, 5, 15, 60, 300], $appConfig['schedulerCraftingConflictAlertSeconds'] ?? 900),
            storageRetries: new \VonNeumannGame\Database\SchedulerRetryPolicy($appConfig['schedulerStorageRetryDelays'] ?? [1, 5, 15, 60, 300], $appConfig['schedulerStorageConflictAlertSeconds'] ?? 900),
            transportRisk: fn($event) => (new \VonNeumannGame\Repository\TransportRepository($pdo))->process(
                $event, $gameplayConfig['intelligentLife']['scenarios']['ancestral_reliquary']['transport'] ?? [], $sectorService, time())), $othersService, $sectorService];
    }

    public function authService(PDO $pdo): AuthService
    {
        $appConfig = $this->appConfig();
        $gameplayConfig = $this->gameplayConfig();
        $universeConfig = $this->universeConfig();
        $sectorRepository = new SectorFileRepository($this->absolutePath((string) ($appConfig['universePath'] ?? 'data/universe')));
        $sectorService = new SectorService($sectorRepository, new SectorContentGenerator($universeConfig), (string) ($appConfig['worldSeed'] ?? 'default-world'), pdo: $pdo, detachedContainers: new DetachedStorageContainerRepository($pdo), germinationDepots: new \VonNeumannGame\Repository\GerminationDepotRepository($pdo), effects: new \VonNeumannGame\Repository\Storage\SectorEffectRepository($pdo), mannies: new MannyRepository($pdo, $gameplayConfig));
        $probes = new NeumannProbeRepository($pdo, $gameplayConfig);
        $mannies = new MannyRepository($pdo, $gameplayConfig);
        $storage = new ProbeStorageService(
            new StorageContainerRepository($pdo, $gameplayConfig),
            new ProbeItemRepository($pdo),
            $mannies,
            $probes,
            $gameplayConfig,
            new ProbeImprovementRepository($pdo),
        );

        return new AuthService(
            new PlayerRepository($pdo),
            new PlayerAuthRepository($pdo),
            $probes,
            new SessionRepository($pdo),
            new VisitedSectorRepository($pdo),
            $storage,
            (int) ($appConfig['sessionTtlDays'] ?? 7),
            $mannies,
            new ApiKeyRepository($pdo),
            $sectorService,
            gameplayConfig: $gameplayConfig,
            universeConfig: $universeConfig,
        );
    }

    public function oauthService(): OAuthService
    {
        return new OAuthService(OAuthConfig::fromFile($this->projectRoot . '/config/oauth.json'));
    }

    public function appConfig(): array
    {
        return $this->configLoader()->load('app');
    }

    public function gameplayConfig(): array
    {
        return $this->configLoader()->load('gameplay');
    }

    public function universeConfig(): array
    {
        return $this->configLoader()->load('universe');
    }

    public function redisConfig(): array
    {
        return $this->configLoader()->load('redis');
    }

    private function absolutePath(string $path): string
    {
        if (str_starts_with($path, DIRECTORY_SEPARATOR)) {
            return $path;
        }

        return rtrim($this->projectRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $path;
    }

    private function configLoader(): JsonConfigLoader
    {
        return new JsonConfigLoader($this->projectRoot);
    }
}
