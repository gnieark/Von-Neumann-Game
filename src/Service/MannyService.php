<?php

declare(strict_types=1);

namespace VonNeumannGame\Service;

use VonNeumannGame\Config\Config;
use VonNeumannGame\Domain\CraftingRecipeCatalog;
use VonNeumannGame\Domain\Manny;
use VonNeumannGame\Domain\NeumannProbe;
use VonNeumannGame\Domain\Player;
use VonNeumannGame\Domain\ProbeItem;
use VonNeumannGame\Domain\ProbeInventory;
use VonNeumannGame\Domain\ProbeStatus;
use VonNeumannGame\Domain\ProbeImprovementCatalog;
use VonNeumannGame\Domain\ProbeModel;
use VonNeumannGame\Domain\ResourceComposition;
use VonNeumannGame\Domain\ScutRelay;
use VonNeumannGame\Domain\ScheduledEvent;
use VonNeumannGame\Repository\MannyRepository;
use VonNeumannGame\Repository\NeumannProbeRepository;
use VonNeumannGame\Repository\ProbeDamageWarningRepository;
use VonNeumannGame\Repository\ProbeImprovementRepository;
use VonNeumannGame\Repository\ProbeItemRepository;
use VonNeumannGame\Repository\ProbeMovementRepository;
use VonNeumannGame\Repository\ScheduledEventRepository;
use VonNeumannGame\Repository\AsteroidTrajectoryRepository;
use VonNeumannGame\Service\Manny\DetachStorageContainerTaskHandler;
use VonNeumannGame\Service\Manny\DeuteriumTankRefillTaskHandler;
use VonNeumannGame\Service\Manny\DeuteriumTransferTaskHandler;
use VonNeumannGame\Service\Manny\DropStorageContainerTaskHandler;
use VonNeumannGame\Service\Manny\InspectSectorObjectTaskHandler;
use VonNeumannGame\Service\Manny\MannyPublicPresenter;
use VonNeumannGame\Service\Manny\MannyTaskRefresher;
use VonNeumannGame\Service\Manny\MannyTaskRuntime;
use VonNeumannGame\Service\Manny\MiningTaskHandler;
use VonNeumannGame\Service\Manny\MotorizeAsteroidTaskHandler;
use VonNeumannGame\Service\Manny\RefuelMotorizedAsteroidTaskHandler;
use VonNeumannGame\Service\Manny\SculptDuckAsteroidTaskHandler;
use VonNeumannGame\Service\Manny\ProbeAssemblyTaskHandler;
use VonNeumannGame\Service\Manny\ProbeImprovementTaskHandler;
use VonNeumannGame\Service\Manny\ProbeTransferTaskHandler;
use VonNeumannGame\Service\Manny\RepairTaskHandler;
use VonNeumannGame\Service\Manny\ReturningTaskHandler;
use VonNeumannGame\Service\Manny\SalvageTaskHandler;
use VonNeumannGame\Service\Manny\ScutRelayTurnOnTaskHandler;
use VonNeumannGame\Service\Manny\ScutTransitBeaconInstallationTaskHandler;
use VonNeumannGame\Service\Manny\StorageMoveTaskHandler;
use VonNeumannGame\Service\Manny\TaskHandlerRegistry;
use VonNeumannGame\Service\Manny\WaypointBookmarkInstallationTaskHandler;
use VonNeumannGame\Sector\Asteroid;
use VonNeumannGame\Sector\DeuteriumRefuelStation;
use VonNeumannGame\Sector\DormantConstruct;
use VonNeumannGame\Sector\Planet;
use VonNeumannGame\Sector\SectorCoordinates;
use VonNeumannGame\Sector\SectorContent;
use VonNeumannGame\Sector\SectorDetachedContainer;
use VonNeumannGame\Sector\SectorDriftingItem;
use VonNeumannGame\Sector\SectorManny;
use VonNeumannGame\Sector\SectorService;
use VonNeumannGame\Sector\UniverseObject;

final class MannyService implements MannyTaskRuntime
{
    public const REPAIR_SECONDS_PER_INTEGRITY_PERCENT = 600;
    public const REPAIR_METALS_PER_INTEGRITY_PERCENT = 0.01;
    public const MINING_TRAVEL_SECONDS = 900;
    public const WAITING_FOR_SPACE_TIMEOUT_SECONDS = 604800;
    public const MINING_AMOUNT_PER_TICK = 0.01;
    public const MINING_TICK_SECONDS = 300;
    public const SALVAGE_SECONDS = 300;
    public const STORAGE_MOVE_SECONDS_PER_UNIT = 10;
    public const STORAGE_MOVE_ECE_STEP = 0.05;
    public const WAYPOINT_BOOKMARK_INSTALL_SECONDS = 10;
    public const DEUTERIUM_TANK_REFILL_SECONDS = 60;
    public const SCUT_RELAY_TURN_ON_SECONDS = 300;
    public const PROBE_ASSEMBLY_SECONDS = 10800;
    public const DEUTERIUM_TRANSFER_SECONDS = 300;
    public const MANNY_CARGO_CAPACITY = Manny::CARGO_CAPACITY;
    public const MANNY_CONTAINER_SPACE = Manny::CONTAINER_SPACE;
    public const MOON_MASS_EARTH_UNITS = 0.0123;
    public const MAX_INTEGRITY_PERCENT = 100.0;
    public const WAYPOINT_BOOKMARK_METALS_COST = CraftingRecipeCatalog::WAYPOINT_BOOKMARK_METALS_COST;
    public const WAYPOINT_BOOKMARK_CONTAINER_SPACE = CraftingRecipeCatalog::WAYPOINT_BOOKMARK_CONTAINER_SPACE;
    public const WAYPOINT_BOOKMARK_CRAFTING_SECONDS = CraftingRecipeCatalog::WAYPOINT_BOOKMARK_CRAFTING_SECONDS;
    public const PUBLIC_TASK_UNKNOWN_TOO_FAR = 'unknown_too_far';
    public const TASK_VISIBILITY_LOCAL = 'local';
    public const TASK_VISIBILITY_SCUT_NETWORK = 'scut_network';
    public const TASK_VISIBILITY_TOO_FAR = 'too_far';

    private readonly WaypointBookmarkService $bookmarks;
    private readonly MannyCraftingService $crafting;
    private readonly MannyCargoService $cargo;
    private readonly MannyPublicPresenter $presenter;
    private readonly MannyTaskRefresher $taskRefresher;
    private readonly RepairTaskHandler $repairTaskHandler;
    private readonly MiningTaskHandler $miningTaskHandler;
    private readonly MotorizeAsteroidTaskHandler $motorizeAsteroidTaskHandler;
    private readonly RefuelMotorizedAsteroidTaskHandler $refuelMotorizedAsteroidTaskHandler;
    private readonly SculptDuckAsteroidTaskHandler $sculptDuckAsteroidTaskHandler;
    private readonly DetachStorageContainerTaskHandler $detachStorageContainerTaskHandler;
    private readonly DropStorageContainerTaskHandler $dropStorageContainerTaskHandler;
    private readonly InspectSectorObjectTaskHandler $inspectSectorObjectTaskHandler;
    private readonly ProbeAssemblyTaskHandler $probeAssemblyTaskHandler;
    private readonly ProbeImprovementTaskHandler $probeImprovementTaskHandler;
    private readonly ProbeTransferTaskHandler $probeTransferTaskHandler;
    private readonly DeuteriumTankRefillTaskHandler $deuteriumTankRefillTaskHandler;
    private readonly DeuteriumTransferTaskHandler $deuteriumTransferTaskHandler;
    private readonly ReturningTaskHandler $returningTaskHandler;
    private readonly SalvageTaskHandler $salvageTaskHandler;
    private readonly ScutRelayTurnOnTaskHandler $scutRelayTurnOnTaskHandler;
    private readonly ScutTransitBeaconInstallationTaskHandler $scutTransitBeaconInstallationTaskHandler;
    private readonly StorageMoveTaskHandler $storageMoveTaskHandler;
    private readonly WaypointBookmarkInstallationTaskHandler $waypointBookmarkInstallationTaskHandler;
    private ?int $preparedBatchProbeId = null;
    /** @var array<string, true> */
    private array $preparedMiningObjects = [];
    /** Only pure mining batches can reuse counts: mixed actions may release other miners. @var array<string, int>|null */
    private ?array $preparedMiningCounts = null;
    private ?CraftingBatchInventory $craftingBatch = null;
    /** @var array<string,Manny> */
    private array $preparedCraftingMannies = [];

    public function __construct(
        private readonly MannyRepository $mannies,
        private readonly NeumannProbeRepository $probes,
        private readonly SectorService $sectors,
        private readonly ProbeItemRepository $items,
        private readonly ProbeStorageService $storage,
        private readonly array $config = [],
        ?WaypointBookmarkService $bookmarks = null,
        private readonly ?MissionService $missions = null,
        private readonly ?ScutNetworkService $scut = null,
        private readonly ?ProbeDamageWarningRepository $alerts = null,
        private readonly ?ProbeImprovementRepository $improvements = null,
        ?array $taskHandlers = null,
        private readonly ?ScheduledEventRepository $scheduledEvents = null,
        ?MannyCraftingService $crafting = null,
        ?MannyCargoService $cargo = null,
        private readonly ?ProbeMovementRepository $movements = null,
        private readonly ?AsteroidTrajectoryRepository $asteroidTrajectories = null,
        private readonly ?GerminationDepotService $germinationDepots = null,
        private readonly ?MannyStorageTransferService $sectorStorageTransfers = null,
        private readonly ?ProbeInspectionService $probeInspections = null,
    ) {
        $this->bookmarks = $bookmarks ?? new WaypointBookmarkService($items, $sectors);
        $this->crafting = $crafting ?? new MannyCraftingService($mannies, $probes, $items, $storage, $config);
        $this->cargo = $cargo ?? new MannyCargoService($mannies, $sectors, $storage, $config, $scut);
        $this->presenter = new MannyPublicPresenter(
            $this->scut,
            fn(Manny $manny): array => $this->mannyCargoArray($manny),
        );
        $this->repairTaskHandler = new RepairTaskHandler(
            $this->mannies,
            $this->probes,
            $this->storage,
            $this->config,
            fn(Manny $manny, NeumannProbe $probe): Manny => $this->refreshMannyState($manny, $probe),
        );
        $this->miningTaskHandler = new MiningTaskHandler(
            function (NeumannProbe $probe): void {
                $this->ensureProbeAcceptsMannyOrders($probe);
            },
            fn(Manny $manny, NeumannProbe $probe): Manny => $this->refreshMannyState($manny, $probe),
            fn(NeumannProbe $probe, string $uid): Manny => $this->requiredManny($probe, $uid),
            function (Manny $manny): void {
                $this->ensureMannyIdle($manny);
            },
            function (NeumannProbe $probe, Manny $manny): void {
                $this->refreshOtherMannyStates($probe, $manny);
            },
            fn(Manny $manny, NeumannProbe $probe): bool => $this->canOrderRemoteMannyViaScut($probe, $manny),
            function (Manny $manny, NeumannProbe $probe): void {
                $this->ensureMannyInRange($manny, $probe);
            },
            fn(mixed $sectorCoordinates): SectorContent => $this->sectors->getOrCreateSector($sectorCoordinates),
            fn(UniverseObject $target): bool => $this->isMineableObject($target),
            function (string $objectId): void { $this->ensureMiningCapacity($objectId); },
            fn(NeumannProbe $probe, UniverseObject $object, mixed $sectorCoordinates): array => $this->availableAsteroidResourceAmountsForOrders($probe, $object, $sectorCoordinates),
            fn(UniverseObject $target): array => $this->resourceComposition($target),
            function (array $availableAmounts, array $resourceProfile, float $targetAmount): void {
                $this->ensureAsteroidHasResources($availableAmounts, $resourceProfile, $targetAmount);
            },
            fn(SectorContent $sector, string $objectId, ?int $discoveringPlayerId): ?array => $this->hiddenDetachedContainerDetection($sector, $objectId, $discoveringPlayerId),
            fn(SectorContent $sector, string $containerId, string $objectId): array => $this->miningTargetContainer($sector, $containerId, $objectId),
            fn(SectorDetachedContainer $container): float => $this->detachedContainerFreeCapacity($container),
            fn(float $amount, array $resourceProfile): array => $this->resourceAmountsForTotal($amount, $resourceProfile),
            fn(NeumannProbe $probe, array $incomingResources, Manny $manny): bool => $this->storage->canStoreIncoming($probe, $incomingResources, [['type' => 'manny', 'space' => $this->mannyContainerSpace()]], $manny->uid),
            fn(UniverseObject $target): array => $this->miningTargetArray($target),
            fn(SectorDetachedContainer $container, bool $sameObject): array => $this->miningTargetContainerPayload($container, $sameObject),
            fn(): int => $this->miningTravelSeconds(),
            fn(float $targetAmount, ?int $travelSeconds): int => $this->miningDurationSeconds($targetAmount, $travelSeconds),
            function (Manny $manny): void {
                $this->storage->releaseMannyFromStorage($manny);
            },
            function (Manny $manny): void {
                $this->removeMannyFromSector($manny);
            },
            function (Manny $manny): void {
                $this->mannies->save($manny);
            },
            fn(Manny $manny): ?string => $this->miningTaskTargetContainerId($manny),
            fn(Manny $manny, NeumannProbe $probe, bool $carrierInSector): ?array => $this->deliverMiningHarvest($manny, $probe, $carrierInSector),
            function (Manny $manny, array $payload): void {
                $this->cargo->waitForStorageSpace($manny, $payload);
            },
            function (Manny $manny): void {
                $this->cargo->clearMannyCargo($manny);
            },
            function (Manny $manny, array $payload): void {
                $this->clearTask($manny, $payload);
            },
            function (Manny $manny, string $state): void {
                $this->registerMannyInSector($manny, $state);
            },
            fn(NeumannProbe $probe, Manny $manny): bool => $this->storage->placeMannyOnProbe($probe, $manny),
            fn(int $mannyId): ?Manny => $this->mannies->findById($mannyId),
        );
        $this->detachStorageContainerTaskHandler = new DetachStorageContainerTaskHandler(
            function (NeumannProbe $probe): void {
                $this->ensureProbeAcceptsMannyOrders($probe);
            },
            fn(Manny $manny, NeumannProbe $probe): Manny => $this->refreshMannyState($manny, $probe),
            fn(NeumannProbe $probe, string $uid): Manny => $this->requiredManny($probe, $uid),
            function (Manny $manny, NeumannProbe $probe): void {
                $this->ensureMannyInRange($manny, $probe);
            },
            function (Manny $manny): void {
                $this->ensureMannyIdle($manny);
            },
            function (NeumannProbe $probe, Manny $manny): void {
                $this->refreshOtherMannyStates($probe, $manny);
            },
            fn(NeumannProbe $probe, string $objectId): ?UniverseObject => $this->findObjectInCurrentSector($probe, $objectId),
            fn(NeumannProbe $probe, string $containerId, int $ownerPlayerId): array => $this->storage->detachAdditionalContainerSnapshot($probe, $containerId, $ownerPlayerId),
            fn(): int => $this->detachStorageContainerSeconds(),
            fn(mixed $target): array => $target instanceof UniverseObject ? $this->bookmarkTargetArray($target) : [],
            fn(int $probeId): ?NeumannProbe => $this->probes->findById($probeId),
            fn(NeumannProbe $probe): bool => $this->probeAcceptsMannyOrders($probe),
            function (NeumannProbe $probe, array $snapshot): void {
                $this->storage->restoreDetachedContainerSnapshot($probe, $snapshot);
            },
            fn(string $objectId, ?string $targetObjectId, string $mode): array => $this->hiddenDetachedContainerDetectionPayload($objectId, $targetObjectId, $mode),
            function (Manny $manny): void {
                $this->mannies->save($manny);
            },
            fn(mixed $sectorCoordinates): SectorContent => $this->sectors->getOrCreateSector($sectorCoordinates),
            function (SectorContent $sector): void {
                $this->sectors->saveDetachedContainerChanges($sector);
            },
            fn(SectorDetachedContainer $container): array => $this->detachedContainerPublicArray($container),
            function (Manny $manny, array $payload): void {
                $this->clearTask($manny, $payload);
            },
            fn(int $mannyId): ?Manny => $this->mannies->findById($mannyId),
        );
        $this->dropStorageContainerTaskHandler = new DropStorageContainerTaskHandler(
            function (NeumannProbe $probe): void {
                $this->ensureProbeAcceptsMannyOrders($probe);
            },
            fn(Manny $manny, NeumannProbe $probe): Manny => $this->refreshMannyState($manny, $probe),
            fn(NeumannProbe $probe, string $uid): Manny => $this->requiredManny($probe, $uid),
            function (Manny $manny, NeumannProbe $probe): void {
                $this->ensureMannyInRange($manny, $probe);
            },
            function (Manny $manny): void {
                $this->ensureMannyIdle($manny);
            },
            function (NeumannProbe $probe, Manny $manny): void {
                $this->refreshOtherMannyStates($probe, $manny);
            },
            fn(NeumannProbe $probe, string $objectId): ?UniverseObject => $this->findObjectInCurrentSector($probe, $objectId),
            fn(NeumannProbe $probe): ?ProbeItem => $this->firstItemOfType($probe, ProbeItem::TYPE_ATMOSPHERIC_DROP_KIT),
            fn(ProbeItem $item): array => $this->crafting->consumedItemPayload($item),
            fn(NeumannProbe $probe, string $containerId, int $ownerPlayerId): array => $this->storage->detachAdditionalContainerSnapshot($probe, $containerId, $ownerPlayerId),
            function (ProbeItem $item): void {
                $this->items->delete($item);
            },
            fn(): int => $this->dropStorageContainerSeconds(),
            fn(mixed $target): array => $target instanceof UniverseObject ? $this->bookmarkTargetArray($target) : [],
            function (Manny $manny): void {
                $this->mannies->save($manny);
            },
            fn(mixed $sectorCoordinates): SectorContent => $this->sectors->getOrCreateSector($sectorCoordinates),
            function (SectorContent $sector): void {
                $this->sectors->saveSector($sector);
            },
            function (NeumannProbe $probe, SectorContent $sector, Planet $planet, int $playerId, string $containerObjectId, array $resources, array $items): void {
                $this->missions?->handleReturnToSpaceProgramMaterialDrop($probe, $sector, $planet->getId(), $playerId, $containerObjectId, $resources);
                $this->missions?->handleOracleBiologicalArchiveDrop($probe, $sector, $planet, $playerId, $containerObjectId, $items);
            },
            function (Manny $manny, array $payload): void {
                $this->clearTask($manny, $payload);
            },
            fn(int $mannyId): ?Manny => $this->mannies->findById($mannyId),
        );
        $this->inspectSectorObjectTaskHandler = new InspectSectorObjectTaskHandler(
            function (NeumannProbe $probe): void {
                $this->ensureProbeAcceptsMannyOrders($probe);
            },
            fn(Manny $manny, NeumannProbe $probe): Manny => $this->refreshMannyState($manny, $probe),
            fn(NeumannProbe $probe, string $uid): Manny => $this->requiredManny($probe, $uid),
            function (Manny $manny): void {
                $this->ensureMannyIdle($manny);
            },
            function (NeumannProbe $probe, Manny $manny): void {
                $this->refreshOtherMannyStates($probe, $manny);
            },
            fn(Manny $manny, NeumannProbe $probe): bool => $this->canOrderRemoteMannyViaScut($probe, $manny),
            function (Manny $manny, NeumannProbe $probe): void {
                $this->ensureMannyInRange($manny, $probe);
            },
            fn(mixed $sectorCoordinates): SectorContent => $this->sectors->getOrCreateSector($sectorCoordinates),
            fn(SectorContent $sector, string $objectId, int $playerId): ?UniverseObject => $this->findInspectableSectorObject($sector, $objectId, $playerId),
            fn(SectorContent $sector, string $objectId, ?int $discoveringPlayerId): ?array => $this->hiddenDetachedContainerDetection($sector, $objectId, $discoveringPlayerId),
            fn(): int => $this->miningTravelSeconds(),
            fn(UniverseObject $target): array => $this->bookmarkTargetArray($target),
            function (Manny $manny): void {
                $this->storage->releaseMannyFromStorage($manny);
            },
            function (Manny $manny): void {
                $this->removeMannyFromSector($manny);
            },
            function (Manny $manny): void {
                $this->mannies->save($manny);
            },
            fn(SectorDetachedContainer $container, int $playerId): array => $this->detachedContainerInspectionReport($container, $playerId),
            fn(NeumannProbe $probe, SectorContent $sector, DormantConstruct|\VonNeumannGame\Sector\SectorGerminationDepot $construct): array => $construct instanceof \VonNeumannGame\Sector\SectorGerminationDepot
                ? ($this->germinationDepots ?? throw new \RuntimeException('Depot inspection service required.'))->inspect($probe, $construct->getId(), gmdate('c'))
                : $this->dormantConstructInspectionReport($probe, $sector, $construct),
            function (int $probeId, SectorCoordinates $sectorCoordinates, string $objectId, string $objectLabel, string $message, string $objectType, ?string $scheduledAt, ?string $illustrationImageUrl = null): void {
                $this->alerts?->createMannyReportAlert($probeId, $sectorCoordinates, $objectId, $objectLabel, $message, $objectType, $scheduledAt, $illustrationImageUrl);
            },
            function (Manny $manny, array $payload): void {
                $this->clearTask($manny, $payload);
            },
            function (Manny $manny, string $state): void {
                $this->registerMannyInSector($manny, $state);
            },
            fn(NeumannProbe $probe, Manny $manny): bool => $this->storage->placeMannyOnProbe($probe, $manny),
            function (Manny $manny, array $payload): void {
                $this->cargo->waitForStorageSpace($manny, $payload);
            },
            fn(int $mannyId): ?Manny => $this->mannies->findById($mannyId),
            $this->probeInspections,
        );
        $this->motorizeAsteroidTaskHandler = new MotorizeAsteroidTaskHandler(
            fn(NeumannProbe $probe): mixed => $this->ensureProbeAcceptsMannyOrders($probe),
            fn(Manny $manny, NeumannProbe $probe): Manny => $this->refreshMannyState($manny, $probe),
            fn(NeumannProbe $probe, string $uid): Manny => $this->requiredManny($probe, $uid),
            fn(Manny $manny, NeumannProbe $probe): mixed => $this->ensureMannyInRange($manny, $probe),
            fn(Manny $manny): mixed => $this->ensureMannyIdle($manny),
            fn(NeumannProbe $probe, Manny $manny): mixed => $this->refreshOtherMannyStates($probe, $manny),
            fn(mixed $sectorCoordinates): SectorContent => $this->sectors->getOrCreateSector($sectorCoordinates),
            fn(NeumannProbe $probe): array => $this->items->findByProbeId($probe->id),
            fn(NeumannProbe $probe, string $objectId): bool => $this->hasScheduledAsteroidMotorization($probe, $objectId),
            fn(ProbeItem $item): mixed => $this->items->delete($item),
            fn(ProbeItem $item): array => $this->crafting->consumedItemPayload($item),
            fn(NeumannProbe $probe): mixed => $this->consumeAsteroidMotorFuel($probe),
            fn(): int => $this->miningTravelSeconds(),
            fn(Manny $manny): mixed => $this->storage->releaseMannyFromStorage($manny),
            fn(Manny $manny): mixed => $this->removeMannyFromSector($manny),
            fn(Manny $manny): mixed => $this->mannies->save($manny),
            fn(SectorCoordinates $coordinates, array $ids, callable $change): mixed => $this->sectors->changeMineablesAfterCommit($coordinates, $ids, $change),
            fn(Manny $manny, array $payload): mixed => $this->clearTask($manny, $payload),
            fn(Manny $manny, string $state): mixed => $this->registerMannyInSector($manny, $state),
            fn(int $mannyId): ?Manny => $this->mannies->findById($mannyId),
            fn(string $operation, string $oldId, string $newId): string => $this->sectors->replaceMineableIdentity($operation, $oldId, $newId),
        );
        $this->refuelMotorizedAsteroidTaskHandler = new RefuelMotorizedAsteroidTaskHandler(
            fn(NeumannProbe $probe): mixed => $this->ensureProbeAcceptsMannyOrders($probe),
            fn(Manny $manny, NeumannProbe $probe): Manny => $this->refreshMannyState($manny, $probe),
            fn(NeumannProbe $probe, string $uid): Manny => $this->requiredManny($probe, $uid),
            fn(Manny $manny, NeumannProbe $probe): mixed => $this->ensureMannyInRange($manny, $probe),
            fn(Manny $manny): mixed => $this->ensureMannyIdle($manny),
            fn(NeumannProbe $probe, Manny $manny): mixed => $this->refreshOtherMannyStates($probe, $manny),
            fn(mixed $sectorCoordinates): SectorContent => $this->sectors->getOrCreateSector($sectorCoordinates),
            fn(NeumannProbe $probe, string $objectId): bool => $this->hasScheduledAsteroidTask($probe, $objectId, Manny::TASK_REFUELING_MOTORIZED_ASTEROID),
            fn(string $objectId): bool => $this->asteroidTrajectories?->findActiveByAsteroidId($objectId) !== null,
            fn(NeumannProbe $probe): mixed => $this->consumeAsteroidMotorFuel($probe),
            fn(): int => $this->miningTravelSeconds(),
            fn(Manny $manny): mixed => $this->storage->releaseMannyFromStorage($manny),
            fn(Manny $manny): mixed => $this->removeMannyFromSector($manny),
            fn(Manny $manny): mixed => $this->mannies->save($manny),
            fn(SectorCoordinates $coordinates, array $ids, callable $change): mixed => $this->sectors->changeMineablesAfterCommit($coordinates, $ids, $change),
            fn(Manny $manny, array $payload): mixed => $this->clearTask($manny, $payload),
            fn(Manny $manny, string $state): mixed => $this->registerMannyInSector($manny, $state),
            fn(int $mannyId): ?Manny => $this->mannies->findById($mannyId),
        );
        $this->sculptDuckAsteroidTaskHandler = new SculptDuckAsteroidTaskHandler(
            fn(NeumannProbe $probe): mixed => $this->ensureProbeAcceptsMannyOrders($probe),
            fn(Manny $manny, NeumannProbe $probe): Manny => $this->refreshMannyState($manny, $probe),
            fn(NeumannProbe $probe, string $uid): Manny => $this->requiredManny($probe, $uid),
            fn(Manny $manny, NeumannProbe $probe): mixed => $this->ensureMannyInRange($manny, $probe),
            fn(Manny $manny): mixed => $this->ensureMannyIdle($manny),
            fn(NeumannProbe $probe, Manny $manny): mixed => $this->refreshOtherMannyStates($probe, $manny),
            fn(mixed $sectorCoordinates): SectorContent => $this->sectors->getOrCreateSector($sectorCoordinates),
            fn(NeumannProbe $probe, string $objectId): bool => $this->hasScheduledAsteroidTask($probe, $objectId, Manny::TASK_SCULPTING_DUCK_ASTEROID),
            fn(Manny $manny): mixed => $this->storage->releaseMannyFromStorage($manny),
            fn(Manny $manny): mixed => $this->removeMannyFromSector($manny),
            fn(Manny $manny): mixed => $this->mannies->save($manny),
            fn(SectorCoordinates $coordinates, array $ids, callable $change): mixed => $this->sectors->changeMineablesAfterCommit($coordinates, $ids, $change),
            fn(Manny $manny, array $payload): mixed => $this->clearTask($manny, $payload),
            fn(Manny $manny, string $state): mixed => $this->registerMannyInSector($manny, $state),
            fn(int $mannyId): ?Manny => $this->mannies->findById($mannyId),
            fn(): int => $this->miningTravelSeconds(),
        );
        $this->probeImprovementTaskHandler = new ProbeImprovementTaskHandler(
            function (): void {
                if ($this->improvements === null) {
                    throw new MannyActionException(500, 'internal_error', 'Probe improvement storage is unavailable.');
                }
            },
            function (NeumannProbe $probe): void {
                $this->ensureProbeAcceptsMannyOrders($probe);
            },
            fn(Manny $manny, NeumannProbe $probe): Manny => $this->refreshMannyState($manny, $probe),
            fn(NeumannProbe $probe, string $uid): Manny => $this->requiredManny($probe, $uid),
            function (Manny $manny, NeumannProbe $probe): void {
                $this->ensureMannyInRange($manny, $probe);
            },
            function (Manny $manny): void {
                $this->ensureMannyIdle($manny);
            },
            function (NeumannProbe $probe, Manny $manny): void {
                $this->refreshOtherMannyStates($probe, $manny);
            },
            fn(string $improvement): string => ProbeImprovementCatalog::normalizeId($improvement),
            fn(string $improvement): ?array => ProbeImprovementCatalog::find($improvement, $this->probeImprovementConfig()),
            fn(NeumannProbe $probe, string $improvement): ?\VonNeumannGame\Domain\ProbeImprovement => $this->improvements?->findForProbe($probe->id, $improvement),
            fn(NeumannProbe $probe, array $definition): array => $this->crafting->probeImprovementPlan($probe, $definition),
            function (NeumannProbe $probe, array $plan): void {
                $this->crafting->consumeProbeImprovementPlan($probe, $plan);
            },
            function (Manny $manny): void {
                $this->mannies->save($manny);
            },
            function (NeumannProbe $probe, string $improvement): void {
                $this->improvements?->markDone($probe->id, $improvement);
            },
            function (Manny $manny, array $payload): void {
                $this->clearTask($manny, $payload);
            },
            fn(int $mannyId): ?Manny => $this->mannies->findById($mannyId),
        );
        $this->probeAssemblyTaskHandler = new ProbeAssemblyTaskHandler(
            function (NeumannProbe $probe): void {
                $this->ensureProbeAcceptsMannyOrders($probe);
            },
            fn(Manny $manny, NeumannProbe $probe): Manny => $this->refreshMannyState($manny, $probe),
            fn(NeumannProbe $probe, string $uid): Manny => $this->requiredManny($probe, $uid),
            function (Manny $manny, NeumannProbe $probe): void {
                $this->ensureMannyInRange($manny, $probe);
            },
            function (Manny $manny): void {
                $this->ensureMannyIdle($manny);
            },
            function (NeumannProbe $probe, Manny $manny): void {
                $this->refreshOtherMannyStates($probe, $manny);
            },
            fn(NeumannProbe $probe, string $model): array => $this->crafting->probeAssemblyPlan($probe, $model),
            fn(NeumannProbe $probe, array $containerIds): array => $this->storage->consumeEmptyAdditionalContainers($probe, $containerIds),
            function (NeumannProbe $probe, array $plan): void {
                $this->crafting->consumeProbeAssemblyPlan($probe, $plan);
            },
            fn(): int => self::PROBE_ASSEMBLY_SECONDS,
            fn(string $model): array => $this->crafting->probeAssemblyComponentRequirements($model),
            function (Manny $manny): void {
                $this->storage->releaseMannyFromStorage($manny);
            },
            function (Manny $manny): void {
                $this->removeMannyFromSector($manny);
            },
            function (Manny $manny): void {
                $this->mannies->save($manny);
            },
            fn(int $playerId): string => $this->nextDroneProbeName($playerId),
            fn(int $playerId, string $name, SectorCoordinates $sector, string $model): NeumannProbe => $this->probes->createForPlayer($playerId, $name, $sector, $model),
            function (NeumannProbe $probe): void {
                $this->storage->initializeProbeStorage($probe);
            },
            fn(NeumannProbe $probe, Manny $manny): bool => $this->storage->placeMannyOnProbe($probe, $manny),
            function (Manny $manny, array $payload): void {
                $this->clearTask($manny, $payload);
            },
            fn(int $mannyId): ?Manny => $this->mannies->findById($mannyId),
        );
        $this->deuteriumTankRefillTaskHandler = new DeuteriumTankRefillTaskHandler(
            function (NeumannProbe $probe): void {
                $this->ensureProbeAcceptsMannyOrders($probe);
            },
            function (NeumannProbe $probe): void {
                $this->missions?->completeReadyReturnToSpacePrograms($probe);
            },
            fn(Manny $manny, NeumannProbe $probe): Manny => $this->refreshMannyState($manny, $probe),
            fn(NeumannProbe $probe, string $uid): Manny => $this->requiredManny($probe, $uid),
            function (Manny $manny, NeumannProbe $probe): void {
                $this->ensureMannyInRange($manny, $probe);
            },
            function (Manny $manny): void {
                $this->ensureMannyIdle($manny);
            },
            fn(NeumannProbe $probe): bool => $this->currentSectorHasDeuteriumRefuelStation($probe),
            fn(?NeumannProbe $probe): float => $this->maxDeuteriumPercent($probe),
            function (Manny $manny): void {
                $this->mannies->save($manny);
            },
            function (NeumannProbe $probe): void {
                $this->probes->save($probe);
            },
            function (Manny $manny, array $payload): void {
                $this->clearTask($manny, $payload);
            },
            fn(int $mannyId): ?Manny => $this->mannies->findById($mannyId),
        );
        $this->deuteriumTransferTaskHandler = new DeuteriumTransferTaskHandler(
            fn(Manny $manny, NeumannProbe $probe): Manny => $this->refreshMannyState($manny, $probe),
            fn(NeumannProbe $probe, string $uid): Manny => $this->requiredManny($probe, $uid),
            function (NeumannProbe $probe): void {
                $this->ensureProbeAcceptsMannyOrders($probe);
            },
            function (Manny $manny, NeumannProbe $probe): void {
                $this->ensureMannyInRange($manny, $probe);
            },
            function (Manny $manny): void {
                $this->ensureMannyIdle($manny);
            },
            fn(int $probeId): ?NeumannProbe => $this->probes->findById($probeId),
            function (NeumannProbe $probe): void {
                $this->probes->save($probe);
            },
            function (Manny $manny): void {
                $this->mannies->save($manny);
            },
            fn(int $mannyId): ?Manny => $this->mannies->findById($mannyId),
            function (Manny $manny, array $payload): void {
                $this->clearTask($manny, $payload);
            },
            fn(?NeumannProbe $probe): float => $this->maxDeuteriumPercent($probe),
            fn(NeumannProbe $probe): bool => $this->probeAcceptsMannyOrders($probe),
            fn(int $probeId, float $amount, float $maximum): array => $this->probes->addDeuteriumStock($probeId, $amount, $maximum),
            fn(int $probeId, float $amount): float => $this->probes->adjustDeuteriumStock($probeId, $amount),
        );
        $this->returningTaskHandler = new ReturningTaskHandler(
            fn(NeumannProbe $probe, Manny $manny, array $payload): bool => $this->cargo->canAcceptMannyDocking($probe, $manny, $payload),
            function (Manny $manny, array $payload): void {
                $this->cargo->waitForStorageSpace($manny, $payload);
            },
            function (Manny $manny, NeumannProbe $probe): void {
                $this->cargo->transferMannyCargoToProbe($manny, $probe);
            },
            function (NeumannProbe $probe, Manny $manny, array $payload): void {
                $this->cargo->deliverReservedSalvageItems($probe, $manny, $payload);
            },
            function (NeumannProbe $probe, Manny $manny, array $payload): void {
                $this->cargo->deliverReservedDetachedContainer($probe, $payload, $manny);
            },
            fn(Manny $manny): bool => $this->cargo->mannyCargoIsEmpty($manny),
            fn(Manny $manny): bool => $this->cargo->hasReservedDeliveryPayload($manny),
            fn(NeumannProbe $probe, Manny $manny): bool => $this->storage->placeMannyOnProbe($probe, $manny),
            function (Manny $manny): void {
                $this->removeMannyFromSector($manny);
            },
            function (Manny $manny, array $payload): void {
                $this->clearTask($manny, $payload);
            },
            function (Manny $manny): void {
                $this->mannies->save($manny);
            },
            fn(int $mannyId): ?Manny => $this->mannies->findById($mannyId),
        );
        $this->salvageTaskHandler = new SalvageTaskHandler(
            function (NeumannProbe $probe): void {
                $this->ensureProbeAcceptsMannyOrders($probe);
            },
            fn(Manny $manny, NeumannProbe $probe): Manny => $this->refreshMannyState($manny, $probe),
            fn(NeumannProbe $probe, string $uid): Manny => $this->requiredManny($probe, $uid),
            function (Manny $manny, NeumannProbe $probe): void {
                $this->ensureMannyInRange($manny, $probe);
            },
            function (Manny $manny): void {
                $this->ensureMannyIdle($manny);
            },
            function (NeumannProbe $probe, Manny $manny): void {
                $this->refreshOtherMannyStates($probe, $manny);
            },
            fn(NeumannProbe $probe, string $objectId): UniverseObject|ScutRelay|null => $this->findObjectInCurrentSector($probe, $objectId) ?? $this->findScutRelayInCurrentSector($probe, $objectId),
            fn(UniverseObject|ScutRelay $target): bool => $this->cargo->isSalvageableTarget($target),
            function (NeumannProbe $probe, ScutRelay $target, int $actorMannyId): void {
                $this->ensureScutRelayNotAlreadyBeingSalvaged($probe, $target, $actorMannyId);
            },
            fn(NeumannProbe $probe, SectorDriftingItem $target): array => $this->cargo->reserveDriftingItemForSalvage($probe, $target),
            fn(NeumannProbe $probe, Manny $manny, SectorDetachedContainer $target): array => $this->cargo->reserveDetachedContainerForSalvage($probe, $manny, $target),
            fn(UniverseObject|ScutRelay $target): array => $this->cargo->salvageTargetArray($target),
            fn(): int => $this->salvageSeconds(),
            function (Manny $manny): void {
                $this->storage->releaseMannyFromStorage($manny);
            },
            function (Manny $manny): void {
                $this->removeMannyFromSector($manny);
            },
            function (Manny $manny): void {
                $this->mannies->save($manny);
            },
            fn(mixed $sectorCoordinates): SectorContent => $this->sectors->getOrCreateSector($sectorCoordinates),
            fn(Manny $manny): ?array => $this->cargo->reservedSalvageItemPayload($manny),
            fn(Manny $manny): ?array => $this->cargo->reservedDetachedContainerPayload($manny),
            fn(SectorContent $sector, string $objectId): ?ScutRelay => $this->findScutRelayInSector($sector, $objectId),
            fn(NeumannProbe $probe, SectorContent $sector, UniverseObject|ScutRelay $target): array => $this->cargo->completeSalvageTarget($probe, $sector, $target),
            function (Manny $manny, NeumannProbe $probe, array $resultPayload): void {
                $this->cargo->finishSalvageActor($manny, $probe, $resultPayload);
            },
            function (NeumannProbe $probe): void {
                $this->probes->save($probe);
            },
            fn(int $mannyId): ?Manny => $this->mannies->findById($mannyId),
        );
        $this->scutRelayTurnOnTaskHandler = new ScutRelayTurnOnTaskHandler(
            function (): void {
                if ($this->scut === null) {
                    throw new MannyActionException(500, 'internal_error', 'SCUT relay service is unavailable.');
                }
            },
            function (NeumannProbe $probe): void {
                $this->ensureProbeAcceptsMannyOrders($probe);
            },
            fn(Manny $manny, NeumannProbe $probe): Manny => $this->refreshMannyState($manny, $probe),
            fn(NeumannProbe $probe, string $uid): Manny => $this->requiredManny($probe, $uid),
            function (Manny $manny, NeumannProbe $probe): void {
                $this->ensureMannyInRange($manny, $probe);
            },
            function (Manny $manny): void {
                $this->ensureMannyIdle($manny);
            },
            function (NeumannProbe $probe, Manny $manny): void {
                $this->refreshOtherMannyStates($probe, $manny);
            },
            fn(NeumannProbe $probe): bool => $this->currentSectorHasStar($probe),
            fn(int $relayId): ?ScutRelay => $this->scut?->relayById($relayId),
            fn(NeumannProbe $probe, string $type): ?ProbeItem => $this->firstItemOfType($probe, $type),
            fn(ProbeItem $item): array => $this->crafting->consumedItemPayload($item),
            function (ProbeItem $item): void {
                $this->items->delete($item);
            },
            fn(): int => $this->scutRelayTurnOnSeconds(),
            function (Manny $manny): void {
                $this->mannies->save($manny);
            },
            function (int $relayId, ?string $networkName): ScutRelay {
                if ($this->scut === null) {
                    throw new MannyActionException(500, 'internal_error', 'SCUT relay service is unavailable.');
                }

                return $this->scut->turnOnRelay($relayId, $networkName);
            },
            function (Manny $manny, array $payload): void {
                $this->clearTask($manny, $payload);
            },
            fn(int $mannyId): ?Manny => $this->mannies->findById($mannyId),
        );
        $this->scutTransitBeaconInstallationTaskHandler = new ScutTransitBeaconInstallationTaskHandler(
            function (): void {
                if ($this->scut === null) {
                    throw new MannyActionException(500, 'internal_error', 'SCUT relay service is unavailable.');
                }
            },
            function (NeumannProbe $probe): void {
                $this->ensureProbeAcceptsMannyOrders($probe);
            },
            fn(Manny $manny, NeumannProbe $probe): Manny => $this->refreshMannyState($manny, $probe),
            fn(NeumannProbe $probe, string $uid): Manny => $this->requiredManny($probe, $uid),
            function (Manny $manny, NeumannProbe $probe): void {
                $this->ensureMannyInRange($manny, $probe);
            },
            function (Manny $manny): void {
                $this->ensureMannyIdle($manny);
            },
            function (NeumannProbe $probe, Manny $manny): void {
                $this->refreshOtherMannyStates($probe, $manny);
            },
            fn(int $relayId): ?ScutRelay => $this->scut?->relayById($relayId),
            fn(NeumannProbe $probe, string $type): ?ProbeItem => $this->firstItemOfType($probe, $type),
            fn(ProbeItem $item): array => $this->crafting->consumedItemPayload($item),
            function (ProbeItem $item): void {
                $this->items->delete($item);
            },
            fn(): int => $this->scutRelayTurnOnSeconds(),
            function (Manny $manny): void {
                $this->mannies->save($manny);
            },
            function (int $relayId): ScutRelay {
                if ($this->scut === null) {
                    throw new MannyActionException(500, 'internal_error', 'SCUT relay service is unavailable.');
                }

                return $this->scut->installTransitBeacon($relayId);
            },
            function (Manny $manny, array $payload): void {
                $this->clearTask($manny, $payload);
            },
            fn(int $mannyId): ?Manny => $this->mannies->findById($mannyId),
        );
        $this->storageMoveTaskHandler = new StorageMoveTaskHandler(
            function (NeumannProbe $probe): void {
                $this->ensureProbeAcceptsMannyOrders($probe);
            },
            fn(Manny $manny, NeumannProbe $probe): Manny => $this->refreshMannyState($manny, $probe),
            fn(NeumannProbe $probe, string $uid): Manny => $this->requiredManny($probe, $uid),
            function (Manny $manny, NeumannProbe $probe): void {
                $this->ensureMannyInRange($manny, $probe);
            },
            function (Manny $manny): void {
                $this->ensureMannyIdle($manny);
            },
            fn(): int => $this->storageMoveSecondsPerUnit(),
            function (NeumannProbe $probe, string $resourceType, float $amount, string $fromContainerId, string $toContainerId): void {
                $this->storage->assertCanMoveResource($probe, $resourceType, $amount, $fromContainerId, $toContainerId);
            },
            function (NeumannProbe $probe, array $itemIds, string $toContainerId): void {
                $this->storage->assertCanMoveItems($probe, $itemIds, $toContainerId);
            },
            function (NeumannProbe $probe, array $mannyIds, string $toContainerId): void {
                $this->storage->assertCanMoveMannies($probe, $mannyIds, $toContainerId);
            },
            fn(string $kind, float $amount): int => $this->storage->storageMoveDurationSeconds($kind, $amount),
            function (Manny $manny): void {
                $this->mannies->save($manny);
            },
            function (NeumannProbe $probe, string $resourceType, float $amount, string $fromContainerId, string $toContainerId, int $mannyId): void {
                $this->storage->moveResource($probe, $resourceType, $amount, $fromContainerId, $toContainerId, $mannyId);
            },
            function (NeumannProbe $probe, array $itemIds, string $toContainerId, int $mannyId): void {
                $this->storage->moveItems($probe, $itemIds, $toContainerId, $mannyId);
            },
            function (NeumannProbe $probe, string $itemId, string $toContainerId, int $mannyId): void {
                $this->storage->moveItem($probe, $itemId, $toContainerId, $mannyId);
            },
            function (NeumannProbe $probe, array $mannyIds, string $toContainerId, int $mannyId): void {
                $this->storage->moveStoredMannies($probe, $mannyIds, $toContainerId, $mannyId);
            },
            function (NeumannProbe $probe, string $targetMannyId, string $toContainerId, int $mannyId): void {
                $this->storage->moveStoredManny($probe, $targetMannyId, $toContainerId, $mannyId);
            },
            function (Manny $manny, array $payload): void {
                $this->clearTask($manny, $payload);
            },
            fn(int $mannyId): ?Manny => $this->mannies->findById($mannyId),
        );
        $this->waypointBookmarkInstallationTaskHandler = new WaypointBookmarkInstallationTaskHandler(
            function (NeumannProbe $probe): void {
                $this->ensureProbeAcceptsMannyOrders($probe);
            },
            fn(Manny $manny, NeumannProbe $probe): Manny => $this->refreshMannyState($manny, $probe),
            fn(NeumannProbe $probe, string $uid): Manny => $this->requiredManny($probe, $uid),
            function (Manny $manny, NeumannProbe $probe): void {
                $this->ensureMannyInRange($manny, $probe);
            },
            function (Manny $manny): void {
                $this->ensureMannyIdle($manny);
            },
            function (NeumannProbe $probe, Manny $manny): void {
                $this->refreshOtherMannyStates($probe, $manny);
            },
            fn(NeumannProbe $probe): ?ProbeItem => $this->firstWaypointBookmarkItem($probe),
            fn(NeumannProbe $probe, string $objectId): UniverseObject => $this->bookmarks->deployableTarget($probe, $objectId),
            fn(UniverseObject $object): array => $this->bookmarkTargetArray($object),
            function (ProbeItem $item): void {
                $this->items->delete($item);
            },
            fn(): int => $this->waypointBookmarkInstallSeconds(),
            fn(ProbeItem $item): array => $this->crafting->consumedItemPayload($item),
            function (Manny $manny): void {
                $this->mannies->save($manny);
            },
            fn(mixed $value): ?SectorCoordinates => $this->taskSectorCoordinates($value),
            fn(NeumannProbe $probe, int $playerId, string $playerName, string $objectId, string $name, ?SectorCoordinates $sectorCoordinates): UniverseObject => $this->bookmarks->deployForPlayer($probe, $playerId, $playerName, $objectId, $name, $sectorCoordinates),
            function (Manny $manny, array $payload): void {
                $this->clearTask($manny, $payload);
            },
            fn(int $mannyId): ?Manny => $this->mannies->findById($mannyId),
        );
        $this->probeTransferTaskHandler = new ProbeTransferTaskHandler();
        $this->taskRefresher = new MannyTaskRefresher(
            $taskHandlers ?? TaskHandlerRegistry::defaultHandlers(
                $this->repairTaskHandler,
                $this->miningTaskHandler,
                $this->motorizeAsteroidTaskHandler,
                $this->refuelMotorizedAsteroidTaskHandler,
                $this->sculptDuckAsteroidTaskHandler,
                $this->detachStorageContainerTaskHandler,
                $this->dropStorageContainerTaskHandler,
                $this->inspectSectorObjectTaskHandler,
                $this->probeImprovementTaskHandler,
                $this->probeAssemblyTaskHandler,
                $this->deuteriumTankRefillTaskHandler,
                $this->deuteriumTransferTaskHandler,
                $this->probeTransferTaskHandler,
                $this->returningTaskHandler,
                $this->salvageTaskHandler,
                $this->scutRelayTurnOnTaskHandler,
                $this->scutTransitBeaconInstallationTaskHandler,
                $this->storageMoveTaskHandler,
                $this->waypointBookmarkInstallationTaskHandler,
                new \VonNeumannGame\Service\Manny\SectorStorageTransferTaskHandler(
                    $this->sectorStorageTransfers,
                    fn(NeumannProbe $probe, Manny $manny): bool => $this->storage->placeMannyOnProbe($probe, $manny),
                    fn(Manny $manny, array $payload) => $this->cargo->waitForStorageSpace($manny, $payload),
                    fn(Manny $manny, array $payload) => $this->clearTask($manny, $payload),
                    fn(Manny $manny) => $this->mannies->save($manny),
                    fn(int $id): ?Manny => $this->mannies->findById($id),
                ),
            ),
            $this,
            fn(Manny $manny, NeumannProbe $probe, callable $callback): mixed => $this->withTaskLock($manny, $probe, $callback),
            fn(NeumannProbe $probe, Manny $manny): bool => $this->canRefreshMannyTaskFromProbe($probe, $manny),
        );
    }

    /**
     * @template T
     * @param callable(NeumannProbe): T $callback
     * @return T
     */
    private function withProbeLock(NeumannProbe $probe, callable $callback): mixed
    {
        return $this->probes->withProbeLock($probe->id, function () use ($probe, $callback): mixed {
            return $callback($this->probes->findById($probe->id) ?? $probe);
        });
    }

    /** Historic orders keep their probe envelope but also fence the actual actor. */
    private function withMannyOrder(NeumannProbe $probe, string $uid, callable $callback): mixed
    {
        if ($this->craftingBatch !== null) {
            $this->craftingBatch->assertProbe($probe);
            $this->requiredManny($probe, $uid);
            // Probe, requested actors and inventory are already locked for the complete batch.
            return $callback($this->probes->findById($probe->id) ?? throw new \RuntimeException('Crafting probe disappeared.'));
        }
        return $this->withProbeLock($probe, function (NeumannProbe $currentProbe) use ($uid, $callback): mixed {
            $id = $this->requiredManny($currentProbe, $uid)->id;
            return $this->mannies->withMannyLock($id, function (Manny $current) use ($currentProbe, $callback): mixed {
                if ($current->probeId !== $currentProbe->id) { throw new MannyActionException(404, 'manny_not_found', 'Manny not found.'); }
                return $callback($currentProbe);
            });
        });
    }

    /**
     * Craft completion only serializes the Manny owning the persistent output
     * reservation. Other task families retain the probe lock until their shared
     * resource mutations can be isolated independently.
     */
    private function withTaskLock(Manny $manny, NeumannProbe $probe, callable $callback): mixed
    {
        if (in_array($manny->currentTask, [Manny::TASK_CRAFTING, Manny::TASK_ASSISTING_ATOMIC_PRINTER, Manny::TASK_RETURNING, Manny::TASK_WAITING_FOR_SPACE], true)) {
            return $this->mannies->withMannyLock($manny->id, function (Manny $lockedManny) use ($probe, $callback): mixed {
                if (in_array($lockedManny->currentTask, [Manny::TASK_RETURNING, Manny::TASK_WAITING_FOR_SPACE], true)) {
                    if (($lockedManny->cargoArray()['deuterium'] ?? 0) > 0) { $this->storage->miningTankCapacity($probe); }
                    $this->storage->lockMannyPlacement($probe);
                }
                return $callback($lockedManny, $this->probes->findById($probe->id) ?? $probe);
            });
        }

        return $this->withProbeLock($probe, function (NeumannProbe $lockedProbe) use ($manny, $callback): mixed {
            return $this->mannies->withMannyLock($manny->id, fn(Manny $current): mixed => $callback($current, $lockedProbe));
        });
    }

    /**
     * Admits a Manny task batch before its owning transaction. Pre-existing tasks remain
     * authoritative until their scheduled events are processed by the worker.
     * Declare all mining targets up front so batches cannot acquire roots in opposite orders.
     *
     * @template T
     * @param callable(NeumannProbe): T $callback
     * @param list<string> $miningObjectIds
     * @param bool $miningOnly True only when every member starts mining and none releases a task.
     * @param list<string> $craftingMannyUids Nonempty only when every member starts ordinary Manny crafting.
     * @return T
     */
    public function withPreparedBatch(NeumannProbe $probe, callable $callback, array $miningObjectIds, bool $miningOnly, array $craftingMannyUids = []): mixed
    {
        if ($this->preparedBatchProbeId !== null) {
            throw new \LogicException('A Manny task batch is already being prepared.');
        }

        if ($craftingMannyUids !== [] && ($miningOnly || $miningObjectIds !== [])) {
            throw new \LogicException('Crafting inventory cannot be shared with other batch actions.');
        }
        return $this->probes->withAdmittedOperation([$probe->id], function () use ($probe, $callback, $miningObjectIds, $miningOnly, $craftingMannyUids): mixed {
            $this->mannies->lockMiningAdmissions($miningObjectIds);
            $lockedProbe = $this->probes->findById($probe->id) ?? throw new \RuntimeException("Probe disappeared after admission.");
            $this->preparedBatchProbeId = $lockedProbe->id;
            $this->preparedMiningObjects = array_fill_keys($miningObjectIds, true);
            $this->preparedMiningCounts = $miningOnly ? [] : null;
            try {
                if ($craftingMannyUids !== []) {
                    return $this->withProbeLock($lockedProbe, function (NeumannProbe $currentProbe) use ($callback, $craftingMannyUids): mixed {
                        $this->preparedCraftingMannies = $this->mannies->lockBatchActors($currentProbe->id, $craftingMannyUids);
                        $this->craftingBatch = $this->storage->prepareCraftingBatch($currentProbe);
                        return $callback($currentProbe);
                    });
                }
                return $callback($lockedProbe);
            } finally {
                $this->preparedBatchProbeId = null;
                $this->preparedMiningObjects = [];
                $this->preparedMiningCounts = null;
                $this->craftingBatch = null;
                $this->preparedCraftingMannies = [];
            }
        });
    }

    /**
     * @return array<Manny>
     */
    public function manniesForProbe(NeumannProbe $probe): array
    {
        $this->storage->ensureProbeStorage($probe);
        $refreshedById = [];
        foreach ($this->mannies->findByProbeId($probe->id) as $manny) {
            $refreshed = $this->refreshMannyState($manny, $probe);
            if ($refreshed->currentTask !== null) {
                $refreshedById[$refreshed->id] = $refreshed;
            }
        }
        $this->recoverForgottenManniesInCurrentSector($probe);

        return array_map(
            static fn(Manny $manny): Manny => $refreshedById[$manny->id] ?? $manny,
            $this->mannies->findByProbeId($probe->id),
        );
    }

    /** @return array<Manny> Persisted states; only the scheduler advances tasks. */
    public function manniesForProbeApiHint(NeumannProbe $probe): array
    {
        $this->storage->ensureProbeStorage($probe);

        return $this->mannies->findByProbeId($probe->id);
    }

    public function mannyForProbeApi(NeumannProbe $probe, string $uid): Manny
    {
        $this->storage->ensureProbeStorage($probe);

        return $this->requiredManny($probe, $uid);
    }

    public function recoverForgottenManniesForProbe(NeumannProbe $probe): void
    {
        $this->recoverForgottenManniesInCurrentSector($probe);
    }

    public function maxDeuteriumPercentForProbe(NeumannProbe $probe): float
    {
        return $this->maxDeuteriumPercent($probe);
    }

    public function renameManny(NeumannProbe $probe, string $uid, string $name): Manny
    {
        $name = trim($name);
        if ($name === '' || strlen($name) > 40) {
            throw new MannyActionException(400, 'bad_request', 'Manny name must contain 1 to 40 characters.');
        }
        return $this->withMannyOrder($probe, $uid, function (NeumannProbe $currentProbe) use ($uid, $name): Manny {
            $manny = $this->requiredManny($currentProbe, $uid);
            if ($this->mannies->nameExistsForProbe($currentProbe->id, $name, $manny->id)) {
                throw new MannyActionException(409, 'duplicate_manny_name', 'Manny names must be unique for this probe.');
            }
            $manny->name = $name;
            $this->mannies->save($manny);
            return $this->requiredManny($currentProbe, $uid);
        });
    }

    public function startRepair(NeumannProbe $probe, string $uid, float $integrityPercent): Manny
    {
        return $this->withMannyOrder($probe, $uid,
            fn(NeumannProbe $lockedProbe): Manny => $this->startRepairLocked($lockedProbe, $uid, $integrityPercent),
        );
    }

    private function startRepairLocked(NeumannProbe $probe, string $uid, float $integrityPercent): Manny
    {
        return $this->repairTaskHandler->start($probe, $uid, $integrityPercent);
    }

    public function startMining(NeumannProbe $probe, string $uid, string $objectId, string|array $resourceTypes, float $targetAmount, ?string $targetContainerId = null): Manny
    {
        return $this->probes->withAdmittedOperation([$probe->id], fn(): Manny => $this->startMiningLocked(
            $this->probes->findById($probe->id) ?? throw new \RuntimeException('Admitted probe missing.'),
            $uid, $objectId, $resourceTypes, $targetAmount, $targetContainerId,
        ));
    }

    private function startMiningLocked(NeumannProbe $probe, string $uid, string $objectId, string|array $resourceTypes, float $targetAmount, ?string $targetContainerId = null): Manny
    {
        if ($this->preparedBatchProbeId !== null) {
            if ($this->preparedBatchProbeId !== $probe->id || !isset($this->preparedMiningObjects[$objectId])) {
                throw new \LogicException('Batch mining targets must be locked before processing any member.');
            }
        } else {
            $this->mannies->lockMiningAdmissions([$objectId]);
        }
        $result = $this->mannies->withMannyLock($this->requiredManny($probe, $uid)->id, function (Manny $manny) use ($probe, $uid, $objectId, $resourceTypes, $targetAmount, $targetContainerId): Manny {
            if ($manny->probeId !== $probe->id) { throw new MannyActionException(404, 'manny_not_found', 'Manny not found.'); }
            return $this->miningTaskHandler->start($probe, $uid, $objectId, $resourceTypes, $targetAmount, $targetContainerId);
        });
        if ($this->preparedMiningCounts !== null) { $this->preparedMiningCounts[$objectId]++; }
        return $result;
    }

    private function ensureMiningCapacity(string $objectId): void
    {
        $count = $this->preparedMiningCounts[$objectId] ?? $this->mannies->countMiningAssignments($objectId);
        if ($this->preparedMiningCounts !== null) { $this->preparedMiningCounts[$objectId] = $count; }
        $limit = max(1, Config::int($this->config, 'manny.maxMiningManniesPerObject', 2000));
        if ($count >= $limit) {
            throw new MannyActionException(409, 'mining_target_capacity_reached', 'The limit of ' . $limit . ' mining Mannies on this object has been reached.');
        }
    }

    public function startMotorizingAsteroid(NeumannProbe $probe, string $uid, string $objectId): Manny
    {
        return $this->withMannyOrder($probe, $uid,
            function (NeumannProbe $lockedProbe) use ($uid, $objectId): Manny {
                if ($this->improvements?->findForProbe($lockedProbe->id, ProbeImprovementCatalog::DISTRIBUTED_THRUST_ANCHORING)?->available !== true) {
                    throw new MannyActionException(422, 'distributed_thrust_anchoring_unavailable', 'The Distributed Thrust Anchoring blueprint has not been unlocked.');
                }

                return $this->motorizeAsteroidTaskHandler->start($lockedProbe, $uid, $objectId);
            },
        );
    }

    public function startRefuelingMotorizedAsteroid(NeumannProbe $probe, string $uid, string $objectId): Manny
    {
        return $this->withMannyOrder($probe, $uid,
            fn(NeumannProbe $lockedProbe): Manny => $this->refuelMotorizedAsteroidTaskHandler->start($lockedProbe, $uid, $objectId),
        );
    }

    public function startSculptingDuckAsteroid(NeumannProbe $probe, string $uid, string $objectId): Manny
    {
        return $this->withMannyOrder($probe, $uid,
            function (NeumannProbe $lockedProbe) use ($uid, $objectId): Manny {
                if ($this->improvements?->findForProbe($lockedProbe->id, ProbeImprovementCatalog::ANATIFORM_ASTEROID_SCULPTING)?->available !== true) {
                    throw new MannyActionException(422, 'anatiform_asteroid_sculpting_unavailable', 'The Anatiform Asteroid Sculpting blueprint has not been unlocked.');
                }

                return $this->sculptDuckAsteroidTaskHandler->start($lockedProbe, $uid, $objectId);
            },
        );
    }

    public function startCrafting(NeumannProbe $probe, string $uid, string $recipe): Manny
    {
        return $this->withMannyOrder($probe, $uid,
            fn(NeumannProbe $lockedProbe): Manny => $this->startCraftingLocked($lockedProbe, $uid, $recipe),
        );
    }

    private function startCraftingLocked(NeumannProbe $probe, string $uid, string $recipe): Manny
    {
        $this->ensureProbeAcceptsMannyOrders($probe);
        $manny = $this->refreshMannyState($this->requiredManny($probe, $uid), $probe);
        $this->ensureMannyInRange($manny, $probe);
        $this->ensureMannyIdle($manny);
        if (!$manny->isOnProbe()) {
            throw new MannyActionException(409, 'manny_not_on_probe', 'The Manny must be inside the probe to craft.');
        }

        $recipe = CraftingRecipeCatalog::normalizeId($recipe);
        $recipeDefinition = CraftingRecipeCatalog::find($recipe, $this->craftingConfig());
        if ($recipeDefinition === null || !$this->crafting->recipeCraftableBy($recipeDefinition, CraftingRecipeCatalog::FABRICATOR_MANNY)) {
            throw new MannyActionException(400, 'invalid_recipe', 'Unknown crafting recipe.');
        }
        $craftingPlan = $this->crafting->craftingPlan($probe, $recipeDefinition, $this->craftingBatch);
        $freeAfterConsumption = round(
            $this->storage->freeCargoCapacity($probe, $this->craftingBatch)
            + $this->crafting->cargoSpaceFreedByResourceCosts($craftingPlan['resourceCosts'])
            + $this->crafting->cargoSpaceFreedByConsumedItems($craftingPlan['consumedItems']),
            4,
        );
        if ($freeAfterConsumption + 0.00001 < (float) ($craftingPlan['output']['containerSpace'] ?? 0.0)) {
            throw new MannyActionException(422, 'insufficient_cargo_capacity', 'Insufficient probe cargo capacity for the crafted item.');
        }

        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $this->crafting->consumeCraftingPlan($probe, $craftingPlan, $this->craftingBatch);

        $reservedCargoType = (string) ($craftingPlan['output']['type'] ?? '');
        $reservedCargoSpace = round(max(0.0, (float) ($craftingPlan['output']['containerSpace'] ?? 0.0)), 4);
        $reservedStorageContainerId = $this->storage->reserveCraftingOutput($probe, $reservedCargoType, $reservedCargoSpace, $this->craftingBatch);

        $manny->currentTask = Manny::TASK_CRAFTING;
        $manny->taskStartedAt = $now->format('c');
        $manny->taskEndsAt = $now->modify('+' . (int) $craftingPlan['durationSeconds'] . ' seconds')->format('c');
        $manny->taskPayload = [
            'craftingRunId' => $this->crafting->newCraftingRunId(),
            'recipe' => $recipe,
            'recipeName' => (string) ($recipeDefinition['name'] ?? $recipe),
            'durationSeconds' => (int) $craftingPlan['durationSeconds'],
            'resourceCosts' => $craftingPlan['resourceCosts'],
            'metalsCost' => round((float) ($craftingPlan['resourceCosts']['metals'] ?? 0.0), 4),
            'consumedItems' => $craftingPlan['consumedItems'],
            'output' => $craftingPlan['output'],
            'containerSpace' => (float) ($craftingPlan['output']['containerSpace'] ?? 0.0),
        ];
        $manny->reservedCargoType = $reservedCargoType;
        $manny->reservedCargoSpace = $reservedCargoSpace;
        $manny->reservedStorageContainerId = $reservedStorageContainerId;
        $this->mannies->save($manny);

        return $this->requiredManny($probe, $uid);
    }

    public function startAtomicPrinterCrafting(NeumannProbe $probe, string $recipe, ?string $mannyId = null): Manny
    {
        return $this->withProbeLock(
            $probe,
            fn(NeumannProbe $lockedProbe): Manny => $this->startAtomicPrinterCraftingLocked($lockedProbe, $recipe, $mannyId),
        );
    }

    private function startAtomicPrinterCraftingLocked(NeumannProbe $probe, string $recipe, ?string $mannyId): Manny
    {
        $this->ensureProbeAcceptsMannyOrders($probe);
        if ($this->atomicPrinterAssistant($probe) !== null) {
            throw new MannyActionException(409, 'atomic_printer_busy', 'The atomic printer is already executing an order.');
        }

        if ($mannyId === null) {
            $manny = $this->availableAtomicPrinterAssistant($probe)
                ?? throw new MannyActionException(409, 'no_available_manny', 'No available Manny can assist the atomic printer.');
        } else {
            $manny = $this->requiredManny($probe, $mannyId);
            $this->ensureMannyIdle($manny);
            if (!$manny->isOnProbe()) {
                throw new MannyActionException(409, 'manny_not_on_probe', 'The Manny must be inside the probe to assist the atomic printer.');
            }
        }

        $recipe = CraftingRecipeCatalog::normalizeId($recipe);
        $recipeDefinition = CraftingRecipeCatalog::find($recipe, $this->craftingConfig());
        if ($recipeDefinition === null || !$this->crafting->recipeCraftableBy($recipeDefinition, CraftingRecipeCatalog::FABRICATOR_ATOMIC_PRINTER)) {
            throw new MannyActionException(400, 'invalid_recipe', 'Unknown atomic-printer recipe.');
        }

        $craftingPlan = $this->crafting->craftingPlan($probe, $recipeDefinition);
        $freeAfterConsumption = round(
            $this->freeCargoCapacity($probe)
            + $this->crafting->cargoSpaceFreedByResourceCosts($craftingPlan['resourceCosts'])
            + $this->crafting->cargoSpaceFreedByConsumedItems($craftingPlan['consumedItems']),
            4,
        );
        if ($freeAfterConsumption + 0.00001 < (float) ($craftingPlan['output']['containerSpace'] ?? 0.0)) {
            throw new MannyActionException(422, 'insufficient_cargo_capacity', 'Insufficient probe cargo capacity for the crafted item.');
        }

        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $this->crafting->consumeCraftingPlan($probe, $craftingPlan);

        $reservedCargoType = (string) ($craftingPlan['output']['type'] ?? '');
        $reservedCargoSpace = round(max(0.0, (float) ($craftingPlan['output']['containerSpace'] ?? 0.0)), 4);
        $reservedStorageContainerId = $this->storage->reserveCraftingOutput($probe, $reservedCargoType, $reservedCargoSpace);

        $manny->currentTask = Manny::TASK_ASSISTING_ATOMIC_PRINTER;
        $manny->taskStartedAt = $now->format('c');
        $manny->taskEndsAt = $now->modify('+' . (int) $craftingPlan['durationSeconds'] . ' seconds')->format('c');
        $manny->taskPayload = [
            'craftingRunId' => $this->crafting->newCraftingRunId(),
            'recipe' => $recipe,
            'recipeName' => (string) ($recipeDefinition['name'] ?? $recipe),
            'durationSeconds' => (int) $craftingPlan['durationSeconds'],
            'resourceCosts' => $craftingPlan['resourceCosts'],
            'metalsCost' => round((float) ($craftingPlan['resourceCosts']['metals'] ?? 0.0), 4),
            'consumedItems' => $craftingPlan['consumedItems'],
            'output' => $craftingPlan['output'],
            'containerSpace' => (float) ($craftingPlan['output']['containerSpace'] ?? 0.0),
            'fabricator' => CraftingRecipeCatalog::FABRICATOR_ATOMIC_PRINTER,
            'printerId' => 'probe-' . $probe->id . '-atomic-3d-printer',
        ];
        $manny->reservedCargoType = $reservedCargoType;
        $manny->reservedCargoSpace = $reservedCargoSpace;
        $manny->reservedStorageContainerId = $reservedStorageContainerId;
        $this->mannies->save($manny);

        return $this->mannies->findById($manny->id) ?? $manny;
    }

    public function startProbeImprovement(NeumannProbe $probe, string $uid, string $improvement): Manny
    {
        return $this->withMannyOrder($probe, $uid,
            fn(NeumannProbe $lockedProbe): Manny => $this->startProbeImprovementLocked($lockedProbe, $uid, $improvement),
        );
    }

    private function startProbeImprovementLocked(NeumannProbe $probe, string $uid, string $improvement): Manny
    {
        return $this->probeImprovementTaskHandler->start($probe, $uid, $improvement);
    }

    /**
     * @param list<string> $containerIds
     */
    public function startProbeAssembly(NeumannProbe $probe, string $uid, array $containerIds, string $model = ProbeModel::GENERIC): Manny
    {
        return $this->withMannyOrder($probe, $uid,
            fn(NeumannProbe $lockedProbe): Manny => $this->startProbeAssemblyLocked($lockedProbe, $uid, $containerIds, $model),
        );
    }

    /**
     * @param list<string> $containerIds
     */
    private function startProbeAssemblyLocked(NeumannProbe $probe, string $uid, array $containerIds, string $model): Manny
    {
        return $this->probeAssemblyTaskHandler->start($probe, $uid, $containerIds, $model);
    }

    public function startSalvage(NeumannProbe $probe, string $uid, string $objectId): Manny
    {
        return $this->withMannyOrder($probe, $uid,
            fn(NeumannProbe $lockedProbe): Manny => $this->startSalvageLocked($lockedProbe, $uid, $objectId),
        );
    }

    private function startSalvageLocked(NeumannProbe $probe, string $uid, string $objectId): Manny
    {
        return $this->salvageTaskHandler->start($probe, $uid, $objectId);
    }

    public function startDetachStorageContainer(NeumannProbe $probe, int $ownerPlayerId, string $uid, string $containerId, string $mode, ?string $objectId = null): Manny
    {
        $ids = [$probe->id];
        if ($mode === SectorDetachedContainer::MODE_ATTACH_TO_PROBE && is_numeric($objectId) && (int) $objectId > 0) { $ids[] = (int) $objectId; }
        return $this->probes->withProbeGuards($ids, fn(): Manny => $this->withMannyOrder($probe, $uid,
            fn(NeumannProbe $lockedProbe): Manny => $this->startDetachStorageContainerLocked($lockedProbe, $ownerPlayerId, $uid, $containerId, $mode, $objectId),
        ));
    }

    private function startDetachStorageContainerLocked(NeumannProbe $probe, int $ownerPlayerId, string $uid, string $containerId, string $mode, ?string $objectId = null): Manny
    {
        if (strtolower(trim($mode)) === SectorDetachedContainer::MODE_ATTACH_TO_PROBE) {
            $this->ensureProbeNotMoving($probe);
            $targetProbeId = filter_var($objectId, FILTER_VALIDATE_INT);
            if ($targetProbeId !== false && $targetProbeId > 0) {
                $this->ensureProbeIdNotMoving((int) $targetProbeId);
            }
        }

        return $this->detachStorageContainerTaskHandler->start($probe, $ownerPlayerId, $uid, $containerId, $mode, $objectId);
    }

    public function startDropStorageContainerOnPlanet(NeumannProbe $probe, int $ownerPlayerId, string $uid, string $containerId, string $planetId): Manny
    {
        return $this->withMannyOrder($probe, $uid,
            fn(NeumannProbe $lockedProbe): Manny => $this->startDropStorageContainerOnPlanetLocked($lockedProbe, $ownerPlayerId, $uid, $containerId, $planetId),
        );
    }

    private function startDropStorageContainerOnPlanetLocked(NeumannProbe $probe, int $ownerPlayerId, string $uid, string $containerId, string $planetId): Manny
    {
        return $this->dropStorageContainerTaskHandler->start($probe, $ownerPlayerId, $uid, $containerId, $planetId);
    }

    public function startInspectSectorObject(NeumannProbe $probe, string $uid, string $objectId): Manny
    {
        return $this->withMannyOrder($probe, $uid,
            fn(NeumannProbe $lockedProbe): Manny => $this->startInspectSectorObjectLocked($lockedProbe, $uid, $objectId),
        );
    }

    private function startInspectSectorObjectLocked(NeumannProbe $probe, string $uid, string $objectId): Manny
    {
        return $this->inspectSectorObjectTaskHandler->start($probe, $uid, $objectId);
    }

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
        string $reason,
        ?int $exceptMannyId = null,
    ): int
    {
        $containerIds = array_values(array_unique(array_filter(
            array_map(static fn(mixed $id): string => is_string($id) ? trim($id) : '', $containerIds),
            static fn(string $id): bool => $id !== '',
        )));
        if ($containerIds === []) {
            return 0;
        }

        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $recalled = 0;
        foreach ($this->mannies->findMiningIdsByTargetContainerIds($containerIds) as $mannyId) {
            if ($mannyId === $exceptMannyId) {
                continue;
            }

            $didRecall = $this->mannies->withMannyLock($mannyId, function (Manny $manny) use ($containerIds, $reason, $now): bool {
                $containerId = $this->miningTaskTargetContainerId($manny);
                if ($manny->currentTask !== Manny::TASK_MINING || $containerId === null || !in_array($containerId, $containerIds, true)) {
                    return false;
                }

                $returnDurationSeconds = $this->recallReturnDurationSeconds($manny, $now);
                $droppedCargo = $this->cargo->dropWaitingMannyCargo($manny);
                $this->cargo->clearMannyCargo($manny);
                $manny->currentTask = Manny::TASK_RETURNING;
                $manny->taskStartedAt = $now->format('c');
                $manny->taskEndsAt = $now->modify('+' . $returnDurationSeconds . ' seconds')->format('c');
                $manny->taskPayload = [
                    'reason' => $reason,
                    'lastTask' => Manny::TASK_MINING,
                    'result' => 'cancelled',
                    'targetContainerId' => $containerId,
                    'droppedCargo' => $droppedCargo,
                ];
                $this->removeMannyFromSector($manny);
                $this->mannies->save($manny);

                return true;
            });
            if ($didRecall) {
                $recalled++;
            }
        }

        return $recalled;
    }

    public function startWaypointBookmarkInstallation(NeumannProbe $probe, Player $player, string $uid, string $objectId, string $name): Manny
    {
        return $this->withMannyOrder($probe, $uid,
            fn(NeumannProbe $lockedProbe): Manny => $this->startWaypointBookmarkInstallationLocked($lockedProbe, $player, $uid, $objectId, $name),
        );
    }

    private function startWaypointBookmarkInstallationLocked(NeumannProbe $probe, Player $player, string $uid, string $objectId, string $name): Manny
    {
        return $this->waypointBookmarkInstallationTaskHandler->start($probe, $player, $uid, $objectId, $name);
    }

    public function startDeuteriumTankRefill(NeumannProbe $probe, string $uid): Manny
    {
        return $this->withMannyOrder($probe, $uid,
            fn(NeumannProbe $lockedProbe): Manny => $this->startDeuteriumTankRefillLocked($lockedProbe, $uid),
        );
    }

    private function startDeuteriumTankRefillLocked(NeumannProbe $probe, string $uid): Manny
    {
        return $this->deuteriumTankRefillTaskHandler->start($probe, $uid);
    }

    public function startDeuteriumTransferToProbe(NeumannProbe $probe, string $uid, int $targetProbeId, float $amount): Manny
    {
        return $this->probes->withProbeGuards([$probe->id, $targetProbeId], fn(): Manny => $this->withMannyOrder($probe, $uid,
            fn(NeumannProbe $lockedProbe): Manny => $this->startDeuteriumTransferToProbeLocked($lockedProbe, $uid, $targetProbeId, $amount),
        ));
    }

    private function startDeuteriumTransferToProbeLocked(NeumannProbe $probe, string $uid, int $targetProbeId, float $amount): Manny
    {
        $this->ensureProbeNotMoving($probe);
        $this->ensureProbeIdNotMoving($targetProbeId);

        return $this->deuteriumTransferTaskHandler->start($probe, $uid, $targetProbeId, $amount);
    }

    public function startMannyTransferToProbe(NeumannProbe $probe, string $uid, int $targetProbeId): Manny
    {
        return $this->probes->withProbeGuards([$probe->id, $targetProbeId], fn(): Manny => $this->withMannyOrder($probe, $uid,
            fn(NeumannProbe $lockedProbe): Manny => $this->startMannyTransferToProbeLocked($lockedProbe, $uid, $targetProbeId),
        ));
    }

    private function startMannyTransferToProbeLocked(NeumannProbe $probe, string $uid, int $targetProbeId): Manny
    {
        $this->ensureProbeNotMoving($probe);
        $this->ensureProbeIdNotMoving($targetProbeId);
        $this->ensureProbeAcceptsMannyOrders($probe);
        $manny = $this->requiredManny($probe, $uid);
        if ($manny->isInSameSectorAs($probe)) {
            $manny = $this->refreshMannyState($manny, $probe);
        }

        if ($targetProbeId <= 0 || $targetProbeId === $probe->id) {
            throw new MannyActionException(400, 'bad_request', 'Target probe id must reference another owned probe.');
        }

        $targetProbe = $this->probes->findById($targetProbeId);
        if (!$targetProbe instanceof NeumannProbe || $targetProbe->playerId !== $probe->playerId) {
            throw new MannyActionException(404, 'target_probe_not_found', 'Target probe not found.');
        }
        $this->ensureProbeAcceptsMannyOrders($targetProbe);

        $mannySector = $manny->isOnProbe() ? $probe->currentSector : $manny->sector;
        if ($mannySector === null) {
            throw new MannyActionException(409, 'manny_out_of_range', 'The Manny has no reachable sector.');
        }
        if (!$targetProbe->currentSector->equals($mannySector)) {
            throw new MannyActionException(422, 'probe_not_in_same_sector', 'Target probe must be in the same sector as the Manny.');
        }

        $sameSectorTransfer = $probe->currentSector->equals($targetProbe->currentSector) && $mannySector->equals($probe->currentSector);
        $remoteScutTransfer = !$mannySector->equals($probe->currentSector)
            && $this->scut !== null
            && $this->scut->canSectorsCommunicate($probe->currentSector, $mannySector);
        if (!$sameSectorTransfer && !$remoteScutTransfer) {
            throw new MannyActionException(409, 'manny_out_of_range', 'The Manny must be in the source probe sector or reachable through SCUT in the target probe sector.');
        }

        $transferPayload = $this->cancelMannyTaskForProbeTransfer($probe, $manny);
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $durationSeconds = $this->detachStorageContainerSeconds();
        $this->removeMannyFromSector($manny);
        $this->storage->releaseMannyFromStorage($manny);
        $manny->probeId = $targetProbe->id;
        $manny->locationType = Manny::LOCATION_SECTOR;
        $manny->sector = $mannySector;
        $manny->currentTask = Manny::TASK_TRANSFERRING_TO_PROBE;
        $manny->taskStartedAt = $now->format('c');
        $manny->taskEndsAt = $now->modify('+' . $durationSeconds . ' seconds')->format('c');
        $manny->taskPayload = array_merge($transferPayload, [
            'durationSeconds' => $durationSeconds,
            'sourceProbeId' => $probe->id,
            'sourceProbeName' => $probe->name,
            'targetProbeId' => $targetProbe->id,
            'targetProbeName' => $targetProbe->name,
            'result' => 'pending',
        ]);
        $this->mannies->save($manny);

        return $this->mannies->findById($manny->id) ?? $manny;
    }

    public function startScutRelayTurnOn(NeumannProbe $probe, string $uid, int $relayId, ?string $networkName = null): Manny
    {
        return $this->withMannyOrder($probe, $uid,
            fn(NeumannProbe $lockedProbe): Manny => $this->startScutRelayTurnOnLocked($lockedProbe, $uid, $relayId, $networkName),
        );
    }

    private function startScutRelayTurnOnLocked(NeumannProbe $probe, string $uid, int $relayId, ?string $networkName = null): Manny
    {
        return $this->scutRelayTurnOnTaskHandler->start($probe, $uid, $relayId, $networkName);
    }

    public function startScutTransitBeaconInstallation(NeumannProbe $probe, string $uid, int $relayId): Manny
    {
        return $this->withMannyOrder($probe, $uid,
            fn(NeumannProbe $lockedProbe): Manny => $this->startScutTransitBeaconInstallationLocked($lockedProbe, $uid, $relayId),
        );
    }

    private function startScutTransitBeaconInstallationLocked(NeumannProbe $probe, string $uid, int $relayId): Manny
    {
        return $this->scutTransitBeaconInstallationTaskHandler->start($probe, $uid, $relayId);
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function startStorageMove(NeumannProbe $probe, string $uid, array $payload): Manny
    {
        return $this->withMannyOrder($probe, $uid,
            fn(NeumannProbe $lockedProbe): Manny => $this->startStorageMoveLocked($lockedProbe, $uid, $payload),
        );
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function startStorageMoveLocked(NeumannProbe $probe, string $uid, array $payload): Manny
    {
        return $this->storageMoveTaskHandler->start($probe, $uid, $payload);
    }

    public function recallManny(NeumannProbe $probe, string $uid): Manny
    {
        $candidate = $this->requiredManny($probe, $uid);
        if (in_array($candidate->currentTask, [Manny::TASK_MINING, Manny::TASK_RETURNING, Manny::TASK_WAITING_FOR_SPACE], true)
            || ($candidate->currentTask === MannyStorageTransferService::TASK && str_starts_with($candidate->taskPayload['objectId'] ?? '', 'probe-'))) {
            return $this->probes->withAdmittedOperation([$probe->id], fn(): Manny => $this->mannies->withMannyLock(
                $candidate->id, fn(Manny $manny): Manny => $this->recallCurrentTask($this->probes->findById($probe->id), $manny),
            ));
        }
        return $this->withMannyOrder($probe, $uid,
            fn(NeumannProbe $lockedProbe): Manny => $this->mannies->withMannyLock(
                $this->requiredManny($lockedProbe, $uid)->id,
                fn(Manny $manny): Manny => $this->recallCurrentTask($lockedProbe, $manny),
            ),
        );
    }

    /** Called under the Manny lock: never reuse a failed delivery for a new return. */
    private function recallCurrentTask(NeumannProbe $probe, Manny $manny): Manny
    {
        if ($manny->probeId !== $probe->id) { throw new MannyActionException(404, 'manny_not_found', 'Manny not found.'); }
        if ($manny->currentTask !== null && $manny->taskScheduledEventId !== null) {
            $event = $this->scheduledEvents?->findById($manny->taskScheduledEventId, lock: true);
            if ($event?->status === 'failed') { return $this->recallFailedTask($probe, $manny, $event->id); }
        }
        return $this->recallMannyLocked($probe, $manny);
    }

    /** Caller holds the Manny/event locks and owns the cancellation transaction. */
    public function recallFailedTask(NeumannProbe $probe, Manny $manny, int $failedEventId): Manny
    {
        $event = $this->scheduledEvents?->findById($failedEventId, lock: true);
        if ($event === null || $event->status !== 'failed' || $event->type !== 'manny.task' || $event->entityType !== 'manny' || $event->entityId !== $manny->id
            || $manny->probeId !== $probe->id || $manny->taskScheduledEventId !== $failedEventId) { throw new \LogicException('Recall requires the current failed Manny task.'); }
        $this->mannies->loadConsumedItems($manny);
        $manny->taskScheduledEventId = null; // A return must get a new event, never reuse the failed delivery.
        $result = $this->recallMannyLocked($probe, $manny);
        if ($result->currentTask !== null && !in_array($result->currentTask, [Manny::TASK_RETURNING, Manny::TASK_WAITING_FOR_SPACE], true)) {
            throw new \RuntimeException('Failed task could not be cancelled by the business recall.');
        }
        $this->mannies->save($result);
        return $result;
    }

    private function recallMannyLocked(NeumannProbe $probe, Manny $manny): Manny
    {
        $this->ensureProbeAcceptsMannyOrders($probe);
        $uid = $manny->uid;
        if (!$manny->isInSameSectorAs($probe) && $this->canRecallRemoteMannyViaScut($probe, $manny)) {
            return $this->abandonRemoteMannyTask($manny);
        }
        $this->ensureMannyInRange($manny, $probe);

        if ($manny->currentTask === MannyStorageTransferService::TASK) {
            ($this->sectorStorageTransfers ?? throw new \RuntimeException('Storage transfer service required.'))->complete($manny->taskPayload['transferId'],gmdate('c'),'recalled');
            $manny=$this->requiredManny($probe,$uid);
        }

        if ($manny->currentTask === Manny::TASK_REPAIR) {
            $metalsCost = round(max(0.0, (float) ($manny->taskPayload['metalsCost'] ?? 0.0)), 4);
            if ($metalsCost > 0.0) {
                $this->transferResourceToProbe($probe, 'metals', $metalsCost);
                $this->probes->save($probe);
            }
            $this->clearTask($manny);
            $this->mannies->save($manny);

            return $this->requiredManny($probe, $uid);
        }
        if ($manny->currentTask === Manny::TASK_CRAFTING || $manny->currentTask === Manny::TASK_ASSISTING_ATOMIC_PRINTER) {
            $this->crafting->refundCraftingCommitment($probe, $manny);
            $this->clearTask($manny);
            $this->mannies->save($manny);

            return $this->requiredManny($probe, $uid);
        }
        if ($manny->currentTask === Manny::TASK_IMPROVING_PROBE) {
            $this->crafting->refundProbeImprovementCommitment($probe, $manny);
            $this->clearTask($manny);
            $this->mannies->save($manny);

            return $this->requiredManny($probe, $uid);
        }
        if ($manny->currentTask === Manny::TASK_TURNING_ON_SCUT_RELAY || $manny->currentTask === Manny::TASK_INSTALLING_SCUT_TRANSIT_BEACON) {
            $consumedItem = is_array($manny->taskPayload['consumedItem'] ?? null) ? $manny->taskPayload['consumedItem'] : null;
            if ($consumedItem !== null) {
                $this->crafting->restoreConsumedItem($probe, $consumedItem);
            }
            $this->clearTask($manny);
            $this->mannies->save($manny);

            return $this->requiredManny($probe, $uid);
        }
        if ($manny->currentTask === Manny::TASK_DETACHING_STORAGE_CONTAINER) {
            $snapshot = is_array($manny->taskPayload['snapshot'] ?? null) ? $manny->taskPayload['snapshot'] : null;
            if ($snapshot !== null) {
                $this->storage->restoreDetachedContainerSnapshot($probe, $snapshot);
            }
            $this->clearTask($manny);
            $this->mannies->save($manny);

            return $this->requiredManny($probe, $uid);
        }
        if ($manny->currentTask === Manny::TASK_DROPPING_STORAGE_CONTAINER) {
            $snapshot = is_array($manny->taskPayload['snapshot'] ?? null) ? $manny->taskPayload['snapshot'] : null;
            if ($snapshot !== null) {
                $this->storage->restoreDetachedContainerSnapshot($probe, $snapshot);
            }
            $this->restoreConsumedDropKit($probe, $manny);
            $this->clearTask($manny);
            $this->mannies->save($manny);

            return $this->requiredManny($probe, $uid);
        }
        if ($manny->currentTask === Manny::TASK_WAITING_FOR_SPACE && $this->cargo->hasReservedDeliveryPayload($manny)) {
            return $manny;
        }
        if ($manny->currentTask === Manny::TASK_SALVAGE) {
            $this->cargo->restoreReservedSalvageItem($manny);
            $this->cargo->restoreReservedDetachedContainer($manny);
        }
        $droppedAssemblyIngredients = [];
        if ($manny->currentTask === Manny::TASK_ASSEMBLING_PROBE) {
            $droppedAssemblyIngredients = $this->cargo->restoreProbeAssemblyIngredientsAsDrifting($manny);
        }
        if ($manny->isOnProbe()) {
            return $manny;
        }
        if ($manny->currentTask === Manny::TASK_RETURNING) {
            $this->removeMannyFromSector($manny);
            return $manny;
        }

        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $returnDurationSeconds = $this->recallReturnDurationSeconds($manny, $now);
        $manny->currentTask = Manny::TASK_RETURNING;
        $manny->taskStartedAt = $now->format('c');
        $manny->taskEndsAt = $now->modify('+' . $returnDurationSeconds . ' seconds')->format('c');
        $manny->taskPayload = ['reason' => 'recall'];
        if ($droppedAssemblyIngredients !== []) {
            $manny->taskPayload['droppedIngredients'] = $droppedAssemblyIngredients;
        }
        $this->removeMannyFromSector($manny);
        $this->mannies->save($manny);

        return $this->requiredManny($probe, $uid);
    }

    /** Cancel commitments before the movement service snapshots the lost container. */
    public function abandonMannyForContainerLoss(NeumannProbe $probe, Manny $manny, SectorCoordinates $sector): void
    {
        $lastTask = $manny->currentTask;
        $this->cancelMannyTaskForProbeTransfer($probe, $manny);
        if ($lastTask === Manny::TASK_INSTALLING_WAYPOINT_BOOKMARK && is_array($manny->taskPayload['reservedItem'] ?? null)) {
            $this->crafting->restoreConsumedItem($probe, $manny->taskPayload['reservedItem']);
        }
        $this->clearTask($manny, ['lastTask' => $lastTask, 'result' => 'cancelled', 'reason' => 'container_lost']);
        $manny->probeId = null;
        $manny->storageContainerId = null;
        $manny->locationType = Manny::LOCATION_DETACHED_CONTAINER;
        $manny->sector = $sector;
        $this->mannies->save($manny);
    }

    public function cancelForProbeLoss(NeumannProbe $probe, Manny $manny, ?string $causalAt = null): void
    {
        $lastTask = $manny->currentTask;
        $this->cancelMannyTaskForProbeTransfer($probe, $manny, 'carrier_destroyed', $causalAt);
        if ($lastTask === Manny::TASK_INSTALLING_WAYPOINT_BOOKMARK && is_array($manny->taskPayload['reservedItem'] ?? null)) {
            $this->crafting->restoreConsumedItem($probe, $manny->taskPayload['reservedItem']);
        }
        if (in_array($lastTask, [Manny::TASK_RETURNING, Manny::TASK_WAITING_FOR_SPACE], true)) {
            $this->cargo->restoreReservedSalvageItem($manny);
            $this->cargo->restoreReservedDetachedContainer($manny);
        }
        // Transfer completion may have changed the actor; read its resulting cargo.
        $manny = $this->mannies->findById($manny->id) ?? $manny;
        $this->clearTask($manny, ['lastTask' => $lastTask, 'result' => 'cancelled', 'reason' => 'carrier_destroyed']);
        $this->mannies->save($manny);
    }

    private function cancelMannyTaskForProbeTransfer(NeumannProbe $probe, Manny $manny, string $reason = 'actor_reassigned', ?string $causalAt = null): array
    {
        $lastTask = $manny->currentTask;
        if ($lastTask === null) {
            return [];
        }

        if ($lastTask === MannyStorageTransferService::TASK) {
            ($this->sectorStorageTransfers ?? throw new \RuntimeException('Storage transfer service required.'))->complete($manny->taskPayload['transferId'], $causalAt ?? gmdate('c'), $reason);
        }

        if ($lastTask === Manny::TASK_REPAIR) {
            $metalsCost = round(max(0.0, (float) ($manny->taskPayload['metalsCost'] ?? 0.0)), 4);
            if ($metalsCost > 0.0) {
                $this->transferResourceToProbe($probe, 'metals', $metalsCost);
                $this->probes->save($probe);
            }
        } elseif ($lastTask === Manny::TASK_CRAFTING || $lastTask === Manny::TASK_ASSISTING_ATOMIC_PRINTER) {
            $this->crafting->refundCraftingCommitment($probe, $manny);
        } elseif ($lastTask === Manny::TASK_IMPROVING_PROBE) {
            $this->crafting->refundProbeImprovementCommitment($probe, $manny);
        } elseif ($lastTask === Manny::TASK_TURNING_ON_SCUT_RELAY || $lastTask === Manny::TASK_INSTALLING_SCUT_TRANSIT_BEACON) {
            $consumedItem = is_array($manny->taskPayload['consumedItem'] ?? null) ? $manny->taskPayload['consumedItem'] : null;
            if ($consumedItem !== null) {
                $this->crafting->restoreConsumedItem($probe, $consumedItem);
            }
        } elseif ($lastTask === Manny::TASK_DETACHING_STORAGE_CONTAINER) {
            $snapshot = is_array($manny->taskPayload['snapshot'] ?? null) ? $manny->taskPayload['snapshot'] : null;
            if ($snapshot !== null) {
                $this->storage->restoreDetachedContainerSnapshot($probe, $snapshot);
            }
        } elseif ($lastTask === Manny::TASK_DROPPING_STORAGE_CONTAINER) {
            $snapshot = is_array($manny->taskPayload['snapshot'] ?? null) ? $manny->taskPayload['snapshot'] : null;
            if ($snapshot !== null) {
                $this->storage->restoreDetachedContainerSnapshot($probe, $snapshot);
            }
            $this->restoreConsumedDropKit($probe, $manny);
        } elseif ($lastTask === Manny::TASK_TRANSFERRING_DEUTERIUM_TO_PROBE) {
            $reservedAmount = round(max(0.0, (float) ($manny->taskPayload['reservedAmount'] ?? $manny->taskPayload['requestedAmount'] ?? 0.0)), 4);
            if ($reservedAmount > 0.0) {
                $probe->deuteriumStock = round($probe->deuteriumStock + $reservedAmount, 4);
                $this->probes->save($probe);
            }
        } elseif ($lastTask === Manny::TASK_SALVAGE) {
            $this->cargo->restoreReservedSalvageItem($manny);
            $this->cargo->restoreReservedDetachedContainer($manny);
        }

        $droppedAssemblyIngredients = [];
        if ($lastTask === Manny::TASK_ASSEMBLING_PROBE) {
            $droppedAssemblyIngredients = $this->cargo->restoreProbeAssemblyIngredientsAsDrifting($manny);
        }

        $deliveryPayload = in_array($lastTask, [Manny::TASK_RETURNING, Manny::TASK_WAITING_FOR_SPACE], true)
            ? $manny->taskPayload
            : [];
        $payload = array_merge($deliveryPayload, [
            'previousTask' => $lastTask,
            'previousResult' => 'cancelled',
            'reason' => 'transfer_to_probe',
        ]);
        if ($droppedAssemblyIngredients !== []) {
            $payload['droppedIngredients'] = $droppedAssemblyIngredients;
        }

        return $payload;
    }

    private function canRecallRemoteMannyViaScut(NeumannProbe $probe, Manny $manny): bool
    {
        return $manny->currentTask !== null
            && $manny->sector !== null
            && $this->scut !== null
            && $this->scut->canSectorsCommunicate($probe->currentSector, $manny->sector);
    }

    private function canOrderRemoteMannyViaScut(NeumannProbe $probe, Manny $manny): bool
    {
        return $manny->currentTask === null
            && $manny->sector !== null
            && $this->scut !== null
            && $this->scut->canSectorsCommunicate($probe->currentSector, $manny->sector);
    }

    private function canRefreshRemoteMiningViaScut(NeumannProbe $probe, Manny $manny): bool
    {
        return $manny->currentTask === Manny::TASK_MINING
            && $this->miningTaskTargetContainerId($manny) !== null
            && $manny->sector !== null
            && $this->scut !== null
            && $this->scut->canSectorsCommunicate($probe->currentSector, $manny->sector);
    }

    private function canRefreshRemoteInspectViaScut(NeumannProbe $probe, Manny $manny): bool
    {
        return $manny->currentTask === Manny::TASK_INSPECTING_SECTOR_OBJECT
            && $manny->sector !== null
            && $this->scut !== null
            && $this->scut->canSectorsCommunicate($probe->currentSector, $manny->sector);
    }

    private function abandonRemoteMannyTask(Manny $manny): Manny
    {
        $lastTask = $manny->currentTask;
        if ($lastTask === MannyStorageTransferService::TASK) {
            ($this->sectorStorageTransfers ?? throw new \RuntimeException('Storage transfer service required.'))->complete($manny->taskPayload['transferId'],gmdate('c'),'recalled');
        }
        if ($manny->currentTask === Manny::TASK_SALVAGE) {
            $this->cargo->restoreReservedSalvageItem($manny);
            $this->cargo->restoreReservedDetachedContainer($manny);
        }
        $droppedAssemblyIngredients = [];
        if ($manny->currentTask === Manny::TASK_ASSEMBLING_PROBE) {
            $droppedAssemblyIngredients = $this->cargo->restoreProbeAssemblyIngredientsAsDrifting($manny);
        }

        $payload = [
            'lastTask' => $lastTask,
            'result' => 'forgotten',
            'reason' => 'remote_scut_recall',
        ];
        if ($droppedAssemblyIngredients !== []) {
            $payload['droppedIngredients'] = $droppedAssemblyIngredients;
        }

        $this->clearTask($manny, $payload);
        $manny->locationType = Manny::LOCATION_SECTOR;
        $this->registerMannyInSector($manny, SectorManny::STATE_FORGOTTEN);
        $this->mannies->save($manny);

        return $this->mannies->findById($manny->id) ?? $manny;
    }

    public function dropMannyCargo(NeumannProbe $probe, string $uid): Manny
    {
        return $this->withMannyOrder($probe, $uid,
            fn(NeumannProbe $lockedProbe): Manny => $this->dropMannyCargoLocked($lockedProbe, $uid),
        );
    }

    private function dropMannyCargoLocked(NeumannProbe $probe, string $uid): Manny
    {
        $this->ensureProbeAcceptsMannyOrders($probe);
        $manny = $this->requiredManny($probe, $uid);
        $this->ensureMannyInRange($manny, $probe);
        if ($manny->currentTask !== Manny::TASK_WAITING_FOR_SPACE) {
            throw new MannyActionException(409, 'manny_not_waiting_for_space', 'The Manny is not waiting for storage space.');
        }

        $waitingSince = $this->requiredWaitingForSpaceSince($manny);
        $droppedCargo = $this->cargo->dropWaitingMannyCargo($manny);
        $resultPayload = [
            'lastTask' => 'drop_manny_cargo',
            'result' => 'success',
            'droppedCargo' => $droppedCargo,
            Manny::WAITING_FOR_SPACE_SINCE_PAYLOAD_KEY => $waitingSince,
        ];
        $this->cargo->clearMannyCargo($manny);
        $manny->taskPayload = $resultPayload;

        if (!$this->storage->placeMannyOnProbe($probe, $manny)) {
            $this->cargo->waitForStorageSpace($manny, ['reason' => 'return_to_probe'] + $resultPayload);
            $this->probes->save($probe);
            $this->mannies->save($manny);

            return $this->mannies->findById($manny->id) ?? $manny;
        }

        $this->removeMannyFromSector($manny);
        $manny->locationType = Manny::LOCATION_PROBE;
        $manny->sector = null;
        $this->clearTask($manny, $resultPayload);
        $this->probes->save($probe);
        $this->mannies->save($manny);

        return $this->mannies->findById($manny->id) ?? $manny;
    }

    public function jettisonMannyFromProbe(NeumannProbe $probe, string $uid): Manny
    {
        return $this->withMannyOrder($probe, $uid,
            fn(NeumannProbe $lockedProbe): Manny => $this->jettisonMannyFromProbeLocked($lockedProbe, $uid),
        );
    }

    private function jettisonMannyFromProbeLocked(NeumannProbe $probe, string $uid): Manny
    {
        $this->ensureProbeAcceptsMannyOrders($probe);
        $manny = $this->refreshMannyState($this->requiredManny($probe, $uid), $probe);
        $this->ensureMannyInRange($manny, $probe);
        $this->ensureMannyIdle($manny);
        if (!$manny->isOnProbe()) {
            throw new MannyActionException(409, 'manny_not_on_probe', 'The Manny is already outside the probe.');
        }

        $manny->locationType = Manny::LOCATION_SECTOR;
        $manny->sector = $probe->currentSector;
        $this->registerMannyInSector($manny, SectorManny::STATE_ABANDONED);
        $manny->probeId = null;
        $this->storage->releaseMannyFromStorage($manny);
        $this->mannies->save($manny);

        return $this->mannies->findByUid($uid) ?? $manny;
    }

    /**
     * @return array<string, mixed>
     */
    public function jettisonProbeItemFromProbe(NeumannProbe $probe, string $uid): array
    {
        return $this->withProbeLock($probe,
            fn(NeumannProbe $lockedProbe): array => $this->jettisonProbeItemFromProbeLocked($lockedProbe, $uid),
        );
    }

    private function jettisonProbeItemFromProbeLocked(NeumannProbe $probe, string $uid): array
    {
        $this->ensureProbeAcceptsMannyOrders($probe);
        $item = $this->items->findByUidForProbe($probe->id, $uid)
            ?? throw new MannyActionException(404, 'not_found', 'Inventory item not found.');
        if (!$this->isJettisonableDriftingItemType($item->type)) {
            throw new MannyActionException(422, 'item_not_jettisonable', 'This inventory item cannot be jettisoned.');
        }

        if ($item->type === ProbeItem::TYPE_SCUT_RELAY) {
            if ($this->scut === null) {
                throw new MannyActionException(500, 'internal_error', 'SCUT relay service is unavailable.');
            }
            $relay = $this->scut->createOffRelay($probe->currentSector, $probe->id);
            $this->items->delete($item);

            return [
                'type' => $item->type,
                'name' => $this->itemDisplayName($item->type, $item->name),
                'quantity' => 1,
                'objectId' => (string) $relay->id,
                'status' => $relay->status,
                'containerSpace' => $item->containerSpace,
                'capacityUnit' => ProbeInventory::CAPACITY_UNIT,
            ];
        }

        if ($item->type === ProbeItem::TYPE_RELIQUARY) {
            $drifting = SectorDriftingItem::reliquary($item->uid, $item->containerSpace);
            $this->items->delete($item, 'drifting');
            $this->sectors->changeObjectsAfterCommit($probe->currentSector, static fn(SectorContent $sector) => $sector->addObject($drifting));
        } else {
            $sector = $this->sectors->getOrCreateSector($probe->currentSector);
            $drifting = $this->addDriftingItemToSector($sector, $item->type, $this->itemDisplayName($item->type, $item->name), $item->containerSpace, 1, $item->type === ProbeItem::TYPE_BIOLOGICAL_ARCHIVE ? \VonNeumannGame\Domain\BiologicalArchive::origin($item->metadata) : null);
            $this->sectors->saveSector($sector);
            $this->items->delete($item);
        }

        return [
            'type' => $item->type,
            'name' => $drifting->getName(),
            'quantity' => 1,
            'driftingQuantity' => $drifting->getQuantity(),
            'objectId' => $drifting->getId(),
            'containerSpace' => $drifting->getContainerSpace(),
            'capacityUnit' => $drifting->getCapacityUnit(),
        ];
    }

    public function refreshMannyState(Manny $manny, NeumannProbe $probe): Manny
    {
        return $this->taskRefresher->refresh($manny, $probe, true);
    }

    /** null delegates other task families to their own scheduler handlers. */
    public function processScheduledMiningTask(ScheduledEvent $event, bool &$retrySafe = false): ?bool
    {
        $candidate = $this->mannies->findById($event->entityId);
        if ($event->entityType !== 'manny' || $candidate?->currentTask !== Manny::TASK_MINING || $candidate->probeId === null) { return null; }
        $retrySafe = true;
        $events = $this->scheduledEvents ?? throw new \LogicException('Mining requires the scheduler repository.');
        return $this->probes->withAdmittedOperation([$candidate->probeId], function () use ($candidate, $events, $event): bool {
            $probe = $this->probes->findById($candidate->probeId)
                ?? throw new \RuntimeException('Admitted mining probe disappeared before its operation resolved.');
            $manny = $this->mannies->lockForTask($candidate->id);
            $events->lockOwned($event);
            if ($manny === null || $manny->probeId !== $probe->id || $manny->taskScheduledEventId !== $event->id || $manny->currentTask !== Manny::TASK_MINING) {
                $events->markDone($event);
                return true;
            }
            $manny = $this->miningTaskHandler->refresh($this, $manny, $probe, new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
            if ($manny->currentTask === null || $manny->taskScheduledEventId !== $event->id) {
                $events->markDone($event);
                return true;
            }
            $runAt = $manny->taskPayload[Manny::TASK_SCHEDULED_RUN_AT_PAYLOAD_KEY] ?? $manny->taskEndsAt ?? ScheduledEventRepository::UNSCHEDULED_RUN_AT;
            if ($runAt <= gmdate('c')) { $runAt = gmdate('c', time() + 60); }
            $events->release($event, $runAt, $manny->taskPayload);
            return false;
        });
    }

    public function refreshScheduledMannyTask(ScheduledEvent $event, bool &$retrySafe = false, bool $storageCleanup = false): ?Manny
    {
        if ($event->entityType !== 'manny') {
            throw new \RuntimeException('Invalid entity type for Manny task event: ' . $event->entityType);
        }

        $manny = $this->mannies->findById($event->entityId);
        if ($manny === null || $manny->probeId === null) {
            return $manny;
        }
        if ($manny->taskScheduledEventId !== $event->id || $manny->currentTask === null) {
            return $manny;
        }
        if ($manny->currentTask === Manny::TASK_MINING) {
            $this->processScheduledMiningTask($event, $retrySafe);
            return $this->mannies->findById($event->entityId);
        }

        $probe = $this->probes->findById($manny->probeId);
        if ($probe === null) {
            return $manny;
        }

        $events = $this->scheduledEvents ?? throw new \LogicException('Task execution requires scheduler fencing.');
        // These handlers only write SQL. Admission owns their claim, output, task
        // and acknowledgement in one transaction; a conflict rolls all of them back.
        $retrySafe = in_array($manny->currentTask, [Manny::TASK_CRAFTING, Manny::TASK_ASSISTING_ATOMIC_PRINTER], true)
            || \VonNeumannGame\Database\SchedulerStorageTasks::supports($manny->currentTask, $manny->taskPayload);
        return $this->probes->withProbeGuards($events->probeIdsFor($event), function () use ($manny, $probe, $event, $events, &$retrySafe, $storageCleanup): Manny {
            return $this->withTaskLock($manny, $probe, function (Manny $current, NeumannProbe $currentProbe) use ($event, $events, &$retrySafe, $storageCleanup): Manny {
                $events->lockOwned($event);
                if ($current->taskScheduledEventId !== $event->id || $current->currentTask === null) { return $current; }
                $retrySafe = in_array($current->currentTask, [Manny::TASK_CRAFTING, Manny::TASK_ASSISTING_ATOMIC_PRINTER], true)
                    || \VonNeumannGame\Database\SchedulerStorageTasks::supports($current->currentTask, $current->taskPayload);
                if ($storageCleanup) { return $this->recoverStorageTask($current, $currentProbe); }
                return $this->taskRefresher->refreshAllowingOutOfRange($current, $currentProbe);
            });
        });
    }

    /** Only cleanup/return after a permanent failure or an uncertain execution. Never call the delivery handler. */
    private function recoverStorageTask(Manny $manny, NeumannProbe $probe): Manny
    {
        if (!\VonNeumannGame\Database\SchedulerStorageTasks::supports($manny->currentTask, $manny->taskPayload)) {
            throw new \LogicException('Storage recovery cannot execute an unrelated task.');
        }
        if (in_array($manny->currentTask, [Manny::TASK_RETURNING, Manny::TASK_WAITING_FOR_SPACE], true)) {
            return $this->taskRefresher->refreshAllowingOutOfRange($manny, $probe);
        }
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        if ($manny->currentTask === MannyStorageTransferService::TASK) {
            ($this->sectorStorageTransfers ?? throw new \LogicException('Transfer recovery service required.'))->abandon($manny->taskPayload['transferId'], $now->format('c'));
            return $this->mannies->findById($manny->id) ?? $manny;
        }
        $payload = ['lastTask' => $manny->currentTask, 'result' => 'failed', 'failureReason' => 'technical_failure',
            'objectId' => $manny->taskPayload['objectId'], 'target' => $manny->taskPayload['target']];
        if (!$manny->isInSameSectorAs($probe) || in_array($probe->status, [ProbeStatus::Dead, ProbeStatus::TrappedByBlackHole], true)) {
            $this->clearTask($manny, $payload);
            $this->mannies->setForgotten($manny, true);
        } else {
            $seconds = $this->recallReturnDurationSeconds($manny, $now);
            $manny->currentTask = Manny::TASK_RETURNING;
            $manny->taskStartedAt = $now->format('c');
            $manny->taskEndsAt = $now->modify('+' . $seconds . ' seconds')->format('c');
            $manny->taskPayload = $payload;
        }
        $this->mannies->save($manny);
        return $this->mannies->findById($manny->id) ?? $manny;
    }

    private function canRefreshMannyTaskFromProbe(NeumannProbe $probe, Manny $manny): bool
    {
        if ($this->taskRefresher->allowsOutOfRangeTasks()) {
            return true;
        }

        return $manny->isInSameSectorAs($probe)
            || $manny->currentTask === Manny::TASK_ASSEMBLING_PROBE
            || $this->canRefreshRemoteMiningViaScut($probe, $manny)
            || $this->canRefreshRemoteInspectViaScut($probe, $manny);
    }

    public function publicArray(NeumannProbe $probe, Manny $manny, ?array $relativeSector = null): array
    {
        $this->mannies->loadConsumedItems($manny);

        return $this->presenter->present($probe, $manny, $relativeSector);
    }

    private function requiredManny(NeumannProbe $probe, string $uid): Manny
    {
        if ($this->craftingBatch !== null) {
            $this->craftingBatch->assertProbe($probe);
            return $this->preparedCraftingMannies[$uid]
                ?? throw new MannyActionException(404, 'manny_not_found', 'Manny not found.');
        }
        return $this->mannies->findByUidForProbe($probe->id, $uid)
            ?? throw new MannyActionException(404, 'manny_not_found', 'Manny not found.');
    }

    public function refreshCrafting(Manny $manny, NeumannProbe $probe, \DateTimeImmutable $now): Manny
    {
        if (!$this->isAtOrAfter($now, $manny->taskEndsAt)) {
            return $manny;
        }

        try {
            $this->crafting->createCraftingOutput($probe, $manny, $now);
        } catch (MannyActionException $e) {
            if ($e->errorCode === 'invalid_cargo_reservation') {
                $failedTask = $manny->currentTask;
                $this->clearTask($manny, array_merge($manny->taskPayload, [
                    'lastTask' => $failedTask,
                    'result' => 'failed',
                    'failureReason' => $e->errorCode,
                ]));
                $this->mannies->save($manny);

                return $this->mannies->findById($manny->id) ?? $manny;
            }
            if ($e->errorCode === 'insufficient_cargo_capacity') {
                $manny->taskPayload = array_merge($manny->taskPayload, [
                    'waitingFor' => 'storage_space',
                    'reason' => 'crafting_output',
                    'failureReason' => $e->errorCode,
                ]);
                $this->mannies->save($manny);

                return $this->mannies->findById($manny->id) ?? $manny;
            }

            throw $e;
        }

        $this->clearTask($manny);
        $this->mannies->save($manny);

        return $this->mannies->findById($manny->id) ?? $manny;
    }

    private function firstWaypointBookmarkItem(NeumannProbe $probe): ?ProbeItem
    {
        return $this->firstItemOfType($probe, ProbeItem::TYPE_WAYPOINT_BOOKMARK);
    }

    private function hasScheduledAsteroidMotorization(NeumannProbe $probe, string $objectId): bool
    {
        return $this->hasScheduledAsteroidTask($probe, $objectId, Manny::TASK_MOTORIZING_ASTEROID);
    }

    private function hasScheduledAsteroidTask(NeumannProbe $probe, string $objectId, string $task): bool
    {
        foreach ($this->mannies->findByProbeId($probe->id) as $candidate) {
            if (
                $candidate->currentTask === $task
                && ($candidate->taskPayload['objectId'] ?? null) === $objectId
            ) {
                return true;
            }
        }

        return false;
    }

    private function firstItemOfType(NeumannProbe $probe, string $type): ?ProbeItem
    {
        foreach ($this->items->findByProbeId($probe->id) as $item) {
            if ($item->type === $type) {
                return $item;
            }
        }

        return null;
    }

    public function refreshWaitingForSpace(Manny $manny, NeumannProbe $probe, \DateTimeImmutable $now): Manny
    {
        $completed = $this->refreshStorageWaitTimeout($manny, $probe, $now);
        if ($completed !== null) {
            return $completed;
        }
        if (!$this->cargo->canAcceptMannyDocking($probe, $manny, $manny->taskPayload)) {
            return $manny;
        }

        $this->cargo->transferMannyCargoToProbe($manny, $probe);
        $this->cargo->deliverReservedSalvageItems($probe, $manny, $manny->taskPayload);
        $this->cargo->deliverReservedDetachedContainer($probe, $manny->taskPayload, $manny);
        if ($this->cargo->mannyCargoIsEmpty($manny)) {
            $finalPayload = $this->cargo->hasReservedDeliveryPayload($manny) ? $manny->taskPayload : [];
            if (!$this->storage->placeMannyOnProbe($probe, $manny)) {
                $this->cargo->waitForStorageSpace($manny, ['reason' => 'return_to_probe']);
                $this->mannies->save($manny);

                return $this->mannies->findById($manny->id) ?? $manny;
            }
            $this->removeMannyFromSector($manny);
            $manny->locationType = Manny::LOCATION_PROBE;
            $manny->sector = null;
            $this->clearTask($manny, $finalPayload);
        } else {
            $this->cargo->waitForStorageSpace($manny, ['reason' => 'cargo_delivery']);
        }

        $this->mannies->save($manny);

        return $this->mannies->findById($manny->id) ?? $manny;
    }

    public function refreshStorageWaitTimeout(Manny $manny, NeumannProbe $probe, \DateTimeImmutable $now): ?Manny
    {
        $waitingSince = $this->requiredWaitingForSpaceSince($manny);
        try {
            $timeoutAt = (new \DateTimeImmutable($waitingSince))->modify('+' . $this->waitingForSpaceTimeoutSeconds() . ' seconds');
        } catch (\Exception $error) {
            throw new \RuntimeException('Storage wait has an invalid canonical start timestamp.', previous: $error);
        }
        if ($now < $timeoutAt) {
            return null;
        }
        $droppedCargo = $this->cargo->dropWaitingMannyCargo($manny);
        $this->cargo->clearMannyCargo($manny);
        $resultPayload = [
            'lastTask' => $manny->currentTask,
            'reason' => 'storage_space_timeout',
            Manny::WAITING_FOR_SPACE_SINCE_PAYLOAD_KEY => $waitingSince,
            'droppedCargo' => $droppedCargo,
        ];
        if ($manny->isInSameSectorAs($probe) && $this->storage->placeMannyOnProbe($probe, $manny)) {
            $resultPayload['result'] = 'returned_after_cargo_abandonment';
            $this->removeMannyFromSector($manny);
            $manny->locationType = Manny::LOCATION_PROBE;
            $manny->sector = null;
            $this->clearTask($manny, $resultPayload);
        } else {
            $resultPayload['result'] = 'abandoned';
            $this->storage->releaseMannyFromStorage($manny);
            $this->clearTask($manny, $resultPayload);
            $manny->probeId = null;
            $manny->locationType = Manny::LOCATION_SECTOR;
            $this->registerMannyInSector($manny, SectorManny::STATE_ABANDONED);
        }
        $this->mannies->save($manny);

        return $this->mannies->findById($manny->id) ?? $manny;
    }

    private function waitingForSpaceTimeoutSeconds(): int
    {
        return max(1, Config::int(
            $this->config,
            'manny.waitingForSpaceTimeoutSeconds',
            self::WAITING_FOR_SPACE_TIMEOUT_SECONDS,
        ));
    }

    private function requiredWaitingForSpaceSince(Manny $manny): string
    {
        $waitingSince = $manny->taskPayload[Manny::WAITING_FOR_SPACE_SINCE_PAYLOAD_KEY] ?? null;
        if (!is_string($waitingSince) || trim($waitingSince) === '') {
            throw new \RuntimeException('Storage wait is missing its canonical start timestamp; run the migration for waiting-for-space or blocked mining tasks.');
        }

        return $waitingSince;
    }

    public function refreshMannyProbeTransfer(Manny $manny, NeumannProbe $probe, \DateTimeImmutable $now): Manny
    {
        if (!$this->isAtOrAfter($now, $manny->taskEndsAt)) {
            return $manny;
        }

        if ($manny->sector === null || !$probe->currentSector->equals($manny->sector) || !$this->probeAcceptsMannyOrders($probe)) {
            $this->clearTask($manny, array_merge($manny->taskPayload, [
                'lastTask' => Manny::TASK_TRANSFERRING_TO_PROBE,
                'result' => 'failed',
                'failureReason' => 'target_probe_unavailable',
            ]));
            if ($manny->sector !== null) {
                $this->registerMannyInSector($manny, SectorManny::STATE_FORGOTTEN);
            }
            $this->mannies->save($manny);

            return $this->mannies->findById($manny->id) ?? $manny;
        }

        if (!$this->cargo->canAcceptMannyDocking($probe, $manny, $manny->taskPayload)) {
            $this->cargo->waitForStorageSpace($manny, array_merge($manny->taskPayload, ['reason' => 'transfer_to_probe']));
            $this->mannies->save($manny);

            return $this->mannies->findById($manny->id) ?? $manny;
        }

        $this->cargo->transferMannyCargoToProbe($manny, $probe);
        $this->cargo->deliverReservedSalvageItems($probe, $manny, $manny->taskPayload);
        $this->cargo->deliverReservedDetachedContainer($probe, $manny->taskPayload, $manny);
        if (!$this->storage->placeMannyOnProbe($probe, $manny)) {
            $this->cargo->waitForStorageSpace($manny, array_merge($manny->taskPayload, ['reason' => 'transfer_to_probe']));
            $this->mannies->save($manny);

            return $this->mannies->findById($manny->id) ?? $manny;
        }

        $this->removeMannyFromSector($manny);
        $manny->locationType = Manny::LOCATION_PROBE;
        $manny->sector = null;
        $this->clearTask($manny, [
            'lastTask' => Manny::TASK_TRANSFERRING_TO_PROBE,
            'result' => 'success',
            'sourceProbeId' => (int) ($manny->taskPayload['sourceProbeId'] ?? 0),
            'sourceProbeName' => (string) ($manny->taskPayload['sourceProbeName'] ?? ''),
            'targetProbeId' => $probe->id,
            'targetProbeName' => $probe->name,
        ]);
        $this->mannies->save($manny);

        return $this->mannies->findById($manny->id) ?? $manny;
    }

    private function currentSectorHasDeuteriumRefuelStation(NeumannProbe $probe): bool
    {
        foreach ($this->sectors->getOrCreateSector($probe->currentSector)->getObjects() as $object) {
            if ($object instanceof DeuteriumRefuelStation) {
                return true;
            }
        }

        return false;
    }

    private function currentSectorHasStar(NeumannProbe $probe): bool
    {
        return $this->sectors->getOrCreateSector($probe->currentSector)->hasStar();
    }

    private function taskSectorCoordinates(mixed $value): ?\VonNeumannGame\Sector\SectorCoordinates
    {
        if (!is_array($value)) {
            return null;
        }
        foreach (['x', 'y', 'z'] as $axis) {
            if (!isset($value[$axis]) || !is_numeric($value[$axis])) {
                return null;
            }
        }

        return new \VonNeumannGame\Sector\SectorCoordinates((int) $value['x'], (int) $value['y'], (int) $value['z']);
    }

    private function ensureProbeAcceptsMannyOrders(NeumannProbe $probe): void
    {
        if ($probe->status === ProbeStatus::Dead) {
            throw new MannyActionException(409, 'probe_dead', 'The probe is no longer operational.');
        }
        if ($probe->status === ProbeStatus::TrappedByBlackHole) {
            throw new MannyActionException(409, 'probe_trapped_by_black_hole', 'The probe is trapped beyond a black hole escape threshold.');
        }
    }

    private function ensureProbeNotMoving(NeumannProbe $probe): void
    {
        $this->ensureProbeIdNotMoving($probe->id);
    }

    private function ensureProbeIdNotMoving(int $probeId): void
    {
        if ($probeId > 0 && $this->movements?->findActiveByProbeId($probeId) !== null) {
            throw new MannyActionException(409, 'probe_already_moving', 'Transfers are unavailable while the source or target probe is moving between sectors.');
        }
    }

    private function probeAcceptsMannyOrders(NeumannProbe $probe): bool
    {
        return !in_array($probe->status, [ProbeStatus::Dead, ProbeStatus::TrappedByBlackHole], true);
    }

    private function ensureMannyInRange(Manny $manny, NeumannProbe $probe): void
    {
        if (!$manny->isInSameSectorAs($probe)) {
            throw new MannyActionException(409, 'manny_out_of_range', 'The Manny is outside the probe current sector.');
        }
    }

    private function ensureMannyIdle(Manny $manny): void
    {
        if ($manny->currentTask !== null) {
            throw new MannyActionException(409, 'manny_busy', 'The Manny is already executing an order.');
        }
    }

    private function refreshOtherMannyStates(NeumannProbe $probe, Manny $currentManny): void
    {
        if ($this->preparedBatchProbeId === $probe->id) {
            return;
        }

        foreach ($this->mannies->findByProbeId($probe->id) as $manny) {
            if ($manny->id === $currentManny->id || $manny->currentTask === null) {
                continue;
            }

            $this->refreshMannyState($manny, $probe);
        }
    }

    private function atomicPrinterAssistant(NeumannProbe $probe): ?Manny
    {
        foreach ($this->mannies->findByProbeId($probe->id) as $manny) {
            if ($manny->currentTask === Manny::TASK_ASSISTING_ATOMIC_PRINTER) {
                return $manny;
            }
        }

        return null;
    }

    private function availableAtomicPrinterAssistant(NeumannProbe $probe): ?Manny
    {
        foreach ($this->mannies->findByProbeId($probe->id) as $manny) {
            if ($manny->isOnProbe() && $manny->currentTask === null) {
                return $manny;
            }
        }

        return null;
    }

    private function findObjectInCurrentSector(NeumannProbe $probe, string $objectId): ?UniverseObject
    {
        return $this->sectors->getOrCreateSector($probe->currentSector)->findObjectById($objectId);
    }

    private function findInspectableSectorObject(SectorContent $sector, string $objectId, int $playerId): ?UniverseObject
    {
        $target = $sector->findObjectById($objectId);
        if ($target instanceof Asteroid || $target instanceof DormantConstruct || $target instanceof \VonNeumannGame\Sector\SectorGerminationDepot) {
            return $target;
        }
        if ($target instanceof SectorDetachedContainer && $target->getMode() === SectorDetachedContainer::MODE_DRIFTING) {
            return $target;
        }

        $hidden = $sector->findHiddenDetachedContainerById($objectId);
        if ($hidden instanceof SectorDetachedContainer && $hidden->isDiscoveredByPlayer($playerId)) {
            return $hidden;
        }

        return null;
    }

    private function findScutRelayInCurrentSector(NeumannProbe $probe, string $objectId): ?ScutRelay
    {
        return $this->findScutRelayInSector(
            $this->sectors->getOrCreateSector($probe->currentSector),
            $objectId,
        );
    }

    private function findScutRelayInSector(SectorContent $sector, string $objectId): ?ScutRelay
    {
        if ($this->scut === null || !ctype_digit($objectId)) {
            return null;
        }

        $relay = $this->scut->relayById((int) $objectId);
        if ($relay === null || !$relay->sector->equals($sector->getCoordinates())) {
            return null;
        }

        return $relay;
    }

    private function isMineableObject(UniverseObject $object): bool
    {
        return $object instanceof Asteroid
            || ($object instanceof Planet && $object->getMass() <= $this->mineablePlanetMaxMass())
            || ($object instanceof DormantConstruct
                && $object->getSubtype() === DormantConstruct::SUBTYPE_OTHERS_MOTHERSHIP_WRECK
                && $this->hasRemainingConstructResources($object));
    }

    private function hasRemainingConstructResources(DormantConstruct $construct): bool
    {
        foreach ($construct->getResourceAmounts() as $amount) {
            if (is_numeric($amount) && (float) $amount > 0.0) {
                return true;
            }
        }

        return false;
    }

    private function ensureScutRelayNotAlreadyBeingSalvaged(NeumannProbe $probe, ScutRelay $target, int $actorMannyId): void
    {
        $targetId = (string) $target->id;
        foreach ($this->mannies->findByProbeId($probe->id) as $manny) {
            if ($manny->id === $actorMannyId || $manny->currentTask !== Manny::TASK_SALVAGE) {
                continue;
            }

            $payloadTarget = is_array($manny->taskPayload['target'] ?? null) ? $manny->taskPayload['target'] : [];
            if (
                (string) ($manny->taskPayload['objectId'] ?? '') === $targetId
                && ($payloadTarget['type'] ?? null) === ProbeItem::TYPE_SCUT_RELAY
            ) {
                throw new MannyActionException(422, 'invalid_salvage_target', 'This SCUT relay is already being recovered.');
            }
        }
    }

    private function bookmarkTargetArray(UniverseObject $object): array
    {
        return [
            'id' => $object->getId(),
            'type' => $object->getType()->value,
            'name' => $object->getName(),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function hiddenDetachedContainerDetection(SectorContent $sector, string $objectId, ?int $discoveringPlayerId = null): ?array
    {
        $hidden = $sector->hiddenDetachedContainersForObject($objectId);
        if ($hidden === []) {
            return null;
        }

        $detectedContainer = $hidden[0];
        if ($discoveringPlayerId !== null) {
            foreach ($hidden as $container) {
                $this->sectors->recordDetachedContainerDiscovery($container->getId(), $discoveringPlayerId);
            }
        }

        return $this->hiddenDetachedContainerDetectionPayload($detectedContainer->getId(), $objectId, $detectedContainer->getMode());
    }

    /**
     * @return array<string, mixed>
     */
    private function hiddenDetachedContainerDetectionPayload(string $objectId, ?string $targetObjectId, string $mode): array
    {
        return [
            'type' => 'detached_storage_container',
            'detection' => $mode,
            'objectId' => $objectId,
            'targetObjectId' => $targetObjectId,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function detachedContainerPublicArray(SectorDetachedContainer $container): array
    {
        return [
            'id' => $container->getId(),
            'type' => $container->getType()->value,
            'name' => $container->getName(),
            'mode' => $container->getMode(),
            'targetObjectId' => $container->getTargetObjectId(),
            'capacity' => $container->getCapacity(),
            'capacityUnit' => $container->getCapacityUnit(),
            'salvageable' => $container->getMode() === SectorDetachedContainer::MODE_DRIFTING,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function detachedContainerInspectionReport(SectorDetachedContainer $container, int $playerId): array
    {
        $payload = $container->getPayload();
        $resources = [];
        foreach (is_array($payload['resources'] ?? null) ? $payload['resources'] : [] as $type => $amount) {
            if (!is_numeric($amount) || (float) $amount <= 0.0) {
                continue;
            }
            $resources[(string) $type] = round((float) $amount, 4);
        }

        $items = [];
        foreach (is_array($payload['items'] ?? null) ? $payload['items'] : [] as $item) {
            if (!is_array($item)) {
                continue;
            }
            $type = (string) ($item['type'] ?? '');
            $name = (string) ($item['name'] ?? $this->itemDisplayName($type));
            $key = $type . '|' . $name;
            $items[$key] ??= [
                'type' => $type,
                'name' => $name,
                'quantity' => 0,
                'containerSpace' => 0.0,
            ];
            $items[$key]['quantity']++;
            $items[$key]['containerSpace'] = round(
                (float) $items[$key]['containerSpace'] + max(0.0, (float) ($item['containerSpace'] ?? 0.0)),
                4,
            );
        }
        $items = array_values($items);

        $this->mannies->recordContainerInspection($container->getId(), $playerId);
        $occupants = $this->mannies->detachedContainerOccupants($container->getId());
        $label = (string) ($container->getName() ?? $container->getId());
        $messageParts = [];
        if ($occupants !== []) {
            $messageParts[] = 'abandoned Mannies: ' . implode(', ', array_map(static fn(array $m): string => $m['name'] . ' [' . $m['id'] . ']', $occupants));
        }
        if ($resources !== []) {
            $messageParts[] = 'resources: ' . implode(', ', array_map(
                fn(string $type, float $amount): string => $this->resourceReportLabel($type) . ' ' . $this->amountReportLabel($amount),
                array_keys($resources),
                array_values($resources),
            ));
        }
        if ($items !== []) {
            $messageParts[] = 'items: ' . implode(', ', array_map(
                static fn(array $item): string => (string) ($item['name'] ?? $item['type'] ?? 'item') . ' x' . (int) ($item['quantity'] ?? 0),
                $items,
            ));
        }
        if ($messageParts === []) {
            $messageParts[] = 'no contents detected';
        }

        $message = 'Manny report: contents of ' . $label
            . ":\n- " . implode("\n- ", $messageParts);

        return [
            'objectId' => $container->getId(),
            'mode' => $container->getMode(),
            'targetObjectId' => $container->getTargetObjectId(),
            'resources' => $resources,
            'items' => $items,
            'mannies' => $occupants,
            'message' => $message,
        ];
    }

    /**
     * @return array<string, string>
     */
    private function dormantConstructInspectionReport(NeumannProbe $probe, SectorContent $sector, DormantConstruct $construct): array
    {
        if (in_array($construct->getSubtype(), ['others_auxiliary', 'others_auxiliary_wreck'], true)) {
            $amounts = $construct->getResourceAmounts();
            $recovered = 0.0;
            if (!$construct->isIdentified()) {
                $recovered = min((float)($amounts[ResourceComposition::DEUTERIUM] ?? 0.0), max(0.0, $this->maxDeuteriumPercent($probe) - $probe->deuteriumStock));
                if ($recovered > 0.0) {
                    $probe->deuteriumStock = round($probe->deuteriumStock + $recovered, 4);
                    $amounts[ResourceComposition::DEUTERIUM] = round(max(0.0, (float)$amounts[ResourceComposition::DEUTERIUM] - $recovered), 4);
                    $this->probes->save($probe);
                }
                if ($sector->replaceObject($construct->withIdentification(true, $amounts))) { $this->sectors->saveSector($sector); }
            }
            return [
                'scenario' => 'others_auxiliary_analysis',
                'message' => 'Manny report: an artificial auxiliary structure was identified. ' . ($recovered > 0.0 ? number_format($recovered, 4, '.', '') . ' ECE of deuterium was transferred to the probe.' : 'No deuterium could be transferred.'),
            ];
        }
        if ($construct->getSubtype() === DormantConstruct::SUBTYPE_OTHERS_MOTHERSHIP_WRECK) {
            return $this->sectors->changeMineablesAfterCommit($sector->getCoordinates(), [$construct->getId()], function (SectorContent $current) use ($probe, $construct): array {
                $wreck = $current->findObjectById($construct->getId());
                if (!$wreck instanceof DormantConstruct) { throw new \RuntimeException('The inspected wreck changed before its structural lock was acquired.'); }
                $scenario = $wreck->getInspectionScenario();
                if ($scenario === null) {
                    $scenarios = DormantConstruct::generatableInspectionScenarios();
                    $scenario = $scenarios[random_int(0, count($scenarios) - 1)];
                    $current->replaceObject($wreck->withInspectionScenario($scenario));
                }
                return $this->dormantConstructScenarioReport($probe, $scenario);
            });
        }
        $scenario = $construct->getInspectionScenario();
        if ($scenario === null) {
            $scenarios = DormantConstruct::generatableInspectionScenarios();
            $scenario = $scenarios[random_int(0, count($scenarios) - 1)];
            $construct = $construct->withInspectionScenario($scenario);
            if ($sector->replaceObject($construct)) {
                $this->sectors->saveSector($sector);
            }
        }

        return $this->dormantConstructScenarioReport($probe, $scenario);
    }

    private function dormantConstructScenarioReport(NeumannProbe $probe, string $scenario): array
    {
        $this->improvements?->markAvailable($probe->id, $scenario);

        $report = [
            'scenario' => $scenario,
            'message' => $this->dormantConstructReportMessage($scenario),
        ];
        if ($scenario === ProbeImprovementCatalog::ANATIFORM_ASTEROID_SCULPTING) {
            $report['illustrationImageUrl'] = 'https://neumann-probe.net/images/duck-asteroid.png';
        }

        return $report;
    }

    private function dormantConstructReportMessage(string $scenario): string
    {
        return match ($scenario) {
            ProbeImprovementCatalog::DEUTERIUM_COMPRESSION => "Manny report\n\n"
                . "The structure is artificial. Its geometry faintly echoes our own probe, but the underlying architecture follows a completely different lineage.\n\n"
                . "Several compartments show the marks of methodical dismantling rather than impact damage. A deuterium storage vessel contains density gradients that should not remain stable under ordinary tank geometry.\n\n"
                . "Recovered data: deuterium compression principles.\n\n"
                . "Probe improvement unlocked: Deuterium compression.",
            ProbeImprovementCatalog::REINFORCED_CONTAINER_COUPLINGS => "Manny report\n\n"
                . "The structure is artificial. Its internal layout resembles a modular warehouse more than a vessel: linked storage bays, load-bearing rails, and repeated coupling sockets.\n\n"
                . "Manny analysis focused on the module fasteners. The recovered pattern describes a more tolerant coupling geometry for external containers under movement stress.\n\n"
                . "Recovered data: reinforced container coupling design.\n\n"
                . "Probe improvement unlocked: Reinforced container couplings.",
            ProbeImprovementCatalog::DISTRIBUTED_THRUST_ANCHORING => "Manny report\n\n"
                . "The object started life as an asteroid. Someone then bolted a deuterium engine to it, which is the sort of sentence that usually ends with a crater. The engine is cold, its feed system is ruined, and bringing it back online would require equal parts engineering and optimism.\n\n"
                . "The remarkable part is the mounting system. Instead of concentrating thrust through a single frame, hundreds of anchors disappear into natural fractures and spread the load across the asteroid's entire mass. The rock was not reinforced into a ship; the thrust was taught how to use the rock already there.\n\n"
                . "Recovered blueprint: Distributed Thrust Anchoring.\n\n"
                . "Blueprint unlocked: Distributed-thrust anchor. You can now install deuterium engines on asteroids.",
            ProbeImprovementCatalog::ANATIFORM_ASTEROID_SCULPTING => "Manny report\n\n"
                . "This is an asteroid that appears to have been deliberately sculpted into the shape of a duck. The proportions are too precise to be erosion, collision damage, or an astronomical coincidence with a particularly strong sense of comedy.\n\n"
                . "Tool marks across the surface reveal a method for removing material without destabilizing the asteroid or compromising its mineral deposits.\n\n"
                . "Recovered blueprint: Anatiform Asteroid Sculpting.\n\n"
                . "Blueprint unlocked: Anatiform Asteroid Sculpting. You can now send a Manny to sculpt an asteroid into the shape of a duck.",
            ProbeImprovementCatalog::RELATIVISTIC_PATH_CLEARING => "Manny report\n\n"
                . "Relativistic Path Clearing\n\n"
                . "The study of the mothership's navigation systems reveals a device whose function had previously been misunderstood.\n\n"
                . "At relativistic speed, even the smallest particles in the interstellar medium become dangerous. Yet the Others do not appear to have reinforced their hulls against them. They chose another approach.\n\n"
                . "Their system continuously detects and acts upon matter far ahead of the ship's trajectory. A series of extremely precise impulses slightly alters the course of particles that would otherwise intersect the vessel. At such distances, an infinitesimal deflection is enough.\n\n"
                . "The exact mechanism remains imperfectly understood. The energy involved appears surprisingly low, suggesting that the Others exploit a phenomenon only partially described by our models.\n\n"
                . "We do not know exactly how they do it.\n\n"
                . "We now know how to reproduce the result.\n\n"
                . "Recovered blueprint: Relativistic Path Clearing.\n\n"
                . "Probe improvement unlocked: intersector movement no longer causes integrity loss.",
            default => "Manny report\n\nThe structure is artificial, but the recovered data could not be classified.",
        };
    }

    private function resourceReportLabel(string $type): string
    {
        return match ($type) {
            ResourceComposition::DEUTERIUM => 'deutérium',
            ResourceComposition::METALS => 'métaux',
            ResourceComposition::ICE => 'glace',
            ResourceComposition::CARBON_COMPOUNDS => 'composés carbonés',
            default => $type,
        };
    }

    private function amountReportLabel(float $amount): string
    {
        return rtrim(rtrim(number_format($amount, 4, '.', ''), '0'), '.') . ' ECE';
    }

    private function restoreConsumedDropKit(NeumannProbe $probe, Manny $manny): void
    {
        $kit = $manny->taskPayload['consumedKit'] ?? null;
        if (!is_array($kit)) {
            return;
        }

        $this->storage->addItem(
            $probe,
            ProbeItem::TYPE_ATMOSPHERIC_DROP_KIT,
            (string) ($kit['name'] ?? ProbeItem::ATMOSPHERIC_DROP_KIT_NAME),
            round(max(0.0, (float) ($kit['containerSpace'] ?? CraftingRecipeCatalog::ATMOSPHERIC_DROP_KIT_CONTAINER_SPACE)), 4),
            is_array($kit['metadata'] ?? null) ? $kit['metadata'] : [],
        );
    }

    /**
     * @return array<string, float>
     */
    private function resourceComposition(UniverseObject $object): array
    {
        if ($object instanceof Asteroid || $object instanceof DormantConstruct) {
            return ResourceComposition::fromAmounts($object->getResourceAmounts());
        }

        $data = $object->toArray();

        return ResourceComposition::fromHints($data['estimatedResources'] ?? $data['resourceHints'] ?? []);
    }

    /**
     * @return array<string, float>
     */
    private function availableAsteroidResourceAmountsForOrders(NeumannProbe $probe, UniverseObject $asteroid, SectorCoordinates $sector): array
    {
        if (!$asteroid instanceof Asteroid && !$asteroid instanceof DormantConstruct) { return []; }
        $availableAmounts = $asteroid->getResourceAmounts();
        foreach ($this->mannies->findByProbeId($probe->id) as $manny) {
            if ($manny->currentTask !== Manny::TASK_MINING || ($manny->taskPayload['objectId'] ?? null) !== $asteroid->getId()) {
                continue;
            }
            if ($manny->sector === null || !$manny->sector->equals($sector)) {
                continue;
            }

            $remainingTarget = round(
                max(0.0, (float) ($manny->taskPayload['targetAmount'] ?? 0.0) - (float) ($manny->taskPayload['extractedAmount'] ?? 0.0)),
                4,
            );
            if ($remainingTarget <= 0.0) {
                continue;
            }

            foreach ($this->resourceAmountsForTotal($remainingTarget, $this->miningResourceProfile($manny)) as $type => $reservedAmount) {
                $availableAmounts[$type] = round(max(0.0, (float) ($availableAmounts[$type] ?? 0.0) - $reservedAmount), 4);
            }
        }

        return $availableAmounts;
    }

    /**
     * @param array<string, float> $availableAmounts
     * @param array<string, float> $resourceProfile
     */
    private function ensureAsteroidHasResources(array $availableAmounts, array $resourceProfile, float $targetAmount): void
    {
        foreach ($this->resourceAmountsForTotal($targetAmount, $resourceProfile) as $type => $requiredAmount) {
            if ($requiredAmount > 0.0 && (float) ($availableAmounts[$type] ?? 0.0) + 0.00001 < $requiredAmount) {
                throw new MannyActionException(422, 'insufficient_target_resources', 'The asteroid does not contain enough of the requested material.');
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function miningTargetArray(UniverseObject $object): array
    {
        $data = $object->toArray();
        $resources = $data['estimatedResources'] ?? $data['resourceHints'] ?? [];
        $composition = $this->resourceComposition($object);

        $target = [
            'id' => $object->getId(),
            'type' => $object->getType()->value,
            'name' => $object->getName(),
            'mass' => $object->getMass(),
            'radius' => $object->getRadius(),
            'resources' => $resources,
            'resourceTypes' => ResourceComposition::availableTypes($composition),
            'resourceComposition' => $composition,
        ];

        if ($object instanceof Asteroid || $object instanceof DormantConstruct) {
            $target['composition'] = $data['composition'] ?? null;
            $target['sizeCategory'] = $data['sizeCategory'] ?? null;
            $target['resourceAmounts'] = $object->getResourceAmounts();
        }
        if ($object instanceof Planet) {
            $target['category'] = $object->getCategory();
        }

        return $target;
    }

    /**
     * @return array{container:SectorDetachedContainer, sameObject:bool}
     */
    private function miningTargetContainer(SectorContent $sector, string $containerId, string $objectId): array
    {
        $container = $sector->findDetachedContainerById($containerId)
            ?? throw new MannyActionException(404, 'detached_container_not_found', 'Detached storage container not found.');
        if (!in_array($container->getMode(), [SectorDetachedContainer::MODE_DRIFTING, SectorDetachedContainer::MODE_HIDDEN_ON_ASTEROID, SectorDetachedContainer::MODE_HIDDEN_ON_DORMANT_CONSTRUCT], true)) {
            throw new MannyActionException(422, 'invalid_storage_container', 'This detached container cannot receive mined resources.');
        }

        return [
            'container' => $container,
            'sameObject' => SectorDetachedContainer::isHiddenMode($container->getMode())
                && $container->getTargetObjectId() === $objectId,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function miningTargetContainerPayload(SectorDetachedContainer $container, bool $sameObject): array
    {
        return [
            'id' => $container->getId(),
            'type' => $container->getType()->value,
            'name' => $container->getName(),
            'mode' => $container->getMode(),
            'targetObjectId' => $container->getTargetObjectId(),
            'capacity' => $container->getCapacity(),
            'capacityUnit' => $container->getCapacityUnit(),
            'travelDeducted' => $sameObject,
        ];
    }

    private function detachedContainerFreeCapacity(SectorDetachedContainer $container): float
    {
        return round(max(0.0, $container->getCapacity() - $this->detachedContainerUsedCapacity($container)), 4);
    }

    private function detachedContainerUsedCapacity(SectorDetachedContainer $container): float
    {
        $payload = $container->getPayload();
        $used = $this->mannies->detachedContainerOccupiedSpace($container->getId());
        $resources = is_array($payload['resources'] ?? null) ? $payload['resources'] : [];
        foreach ($resources as $amount) {
            if (is_numeric($amount)) {
                $used += max(0.0, (float) $amount);
            }
        }

        $items = is_array($payload['items'] ?? null) ? $payload['items'] : [];
        foreach ($items as $item) {
            if (is_array($item) && is_numeric($item['containerSpace'] ?? null)) {
                $used += max(0.0, (float) $item['containerSpace']);
            }
        }

        return round($used, 4);
    }

    private function miningDurationSeconds(float $targetAmount, ?int $travelSeconds = null): int
    {
        $remaining = round($targetAmount, 4);
        $duration = 0;
        $travelSeconds ??= $this->miningTravelSeconds();
        while ($remaining > 0.0001) {
            $tripAmount = min($this->mannyCargoCapacity(), $remaining);
            $duration += $travelSeconds;
            $duration += (int) ceil($tripAmount / $this->miningAmountPerTick()) * $this->miningTickSeconds();
            $duration += $travelSeconds;
            $remaining = round($remaining - $tripAmount, 4);
        }

        return $duration;
    }

    private function recallReturnDurationSeconds(Manny $manny, \DateTimeImmutable $now): int
    {
        $defaultDuration = $this->miningTravelSeconds();
        if ($manny->taskStartedAt === null) {
            return $defaultDuration;
        }

        $elapsedSeconds = max(0, $now->getTimestamp() - (new \DateTimeImmutable($manny->taskStartedAt))->getTimestamp());

        return $elapsedSeconds < $defaultDuration ? $elapsedSeconds : $defaultDuration;
    }

    /** The caller owns the Manny/task transaction. No sector mutation on this path. */
    private function deliverMiningHarvest(Manny $manny, NeumannProbe $probe, bool $carrierInSector): ?array
    {
        $zero = \VonNeumannGame\Domain\MineableResourceAmounts::zero();
        $objectId = (string) ($manny->taskPayload['objectId'] ?? '');
        if ($objectId === '' || $manny->sector === null) {
            throw new \RuntimeException('Mining task is missing its source identity or sector.');
        }
        $profile = $this->miningResourceProfile($manny);
        $destination = $this->miningTaskTargetContainerId($manny);
        $tankCapacity = $destination === null && ($profile[ResourceComposition::DEUTERIUM] ?? 0) > 0
            ? $this->storage->miningTankCapacity($probe) : null;
        $stock = $this->sectors->lockMineableForMining($manny->sector, $objectId);
        $targetAmount = round(max(0.0, (float) $manny->taskPayload['targetAmount']), 4);
        $limit = $targetAmount;
        if ($carrierInSector) {
            $this->storage->lockMannyPlacement($probe);
        }
        if ($destination !== null) {
            // Onboard inventories precede detached inventories, as for storage transfers.
            $limit = min($limit, $this->sectors->lockMiningDestination($manny->sector, $destination));
        }
        if ($destination === null) {
            if (!$this->storage->canStoreIncoming($probe, $this->resourceAmountsForTotal($targetAmount, $profile), [['type' => 'manny', 'space' => $this->mannyContainerSpace()]])) {
                return null;
            }
        }
        $available = $stock['amounts'] ?? $zero;
        if ($tankCapacity !== null) {
            $available[ResourceComposition::DEUTERIUM] = min($available[ResourceComposition::DEUTERIUM], $tankCapacity);
        }
        $amounts = $this->miningAmountsWithinStock($limit, $profile, $available);
        if (array_sum($amounts) <= 0) { return $zero; }
        $this->sectors->mineableStocks()->debit($objectId, $amounts);
        if ($destination !== null) {
            $this->sectors->creditMiningDestination($manny->sector, $destination, $amounts);
        } else {
            foreach ($amounts as $type => $amount) {
                $accepted = $this->storage->addResource($probe, $type, $amount);
                if (round($accepted, 4) !== $amount) {
                    throw new \RuntimeException('Mining destination changed during delivery.');
                }
            }
        }
        return $amounts;
    }

    /** Keep the selected proportions and the exact same rounded vector for debit and credit. */
    private function miningAmountsWithinStock(float $limit, array $profile, array $available): array
    {
        foreach ($profile as $type => $share) {
            if ($share > 0) { $limit = min($limit, $available[$type] / $share); }
        }
        $limit = round(max(0.0, $limit), 4);
        do {
            $amounts = $this->resourceAmountsForTotal($limit, $profile);
            $fits = true;
            foreach ($amounts as $type => $amount) {
                if ($amount > $available[$type]) { $fits = false; break; }
            }
            if ($fits) { return $amounts; }
            $limit = round(max(0.0, $limit - 0.0001), 4);
        } while ($limit > 0);
        return \VonNeumannGame\Domain\MineableResourceAmounts::zero();
    }

    private function transferResourceToProbe(NeumannProbe $probe, string $resourceType, float $amount): float
    {
        $amount = round(max(0.0, $amount), 4);
        if ($amount <= 0.0) {
            return 0.0;
        }

        return $this->storage->addResource($probe, $resourceType, $amount);
    }

    private function freeCargoCapacity(NeumannProbe $probe): float
    {
        return $this->storage->freeCargoCapacity($probe);
    }

    /**
     * @return array<string, float>
     */
    private function miningResourceProfile(Manny $manny): array
    {
        $profile = $manny->taskPayload['resourceProfile'] ?? null;
        if (!is_array($profile)) {
            throw new \RuntimeException('Mining task payload is missing its resourceProfile.');
        }

        $unsupportedTypes = array_diff(array_keys($profile), ResourceComposition::TYPES);
        if ($unsupportedTypes !== []) {
            throw new \RuntimeException('Mining task resourceProfile contains unsupported resource types.');
        }

        $normalized = array_fill_keys(ResourceComposition::TYPES, 0.0);
        foreach (ResourceComposition::TYPES as $type) {
            $normalized[$type] = round(max(0.0, (float) ($profile[$type] ?? 0.0)), 4);
        }
        if (array_sum($normalized) <= 0.0) {
            throw new \RuntimeException('Mining task resourceProfile must contain a positive resource share.');
        }

        return $normalized;
    }

    private function miningTaskTargetContainerId(Manny $manny): ?string
    {
        $targetContainer = $manny->taskPayload['targetContainer'] ?? null;
        if (!is_array($targetContainer) || !isset($targetContainer['id']) || !is_string($targetContainer['id'])) {
            return null;
        }

        $id = trim($targetContainer['id']);

        return $id !== '' ? $id : null;
    }

    /**
     * @param array<string, float> $profile
     * @return array<string, float>
     */
    private function resourceAmountsForTotal(float $amount, array $profile): array
    {
        $amount = round(max(0.0, $amount), 4);
        $positiveTypes = array_values(array_filter(
            ResourceComposition::TYPES,
            static fn(string $type): bool => (float) ($profile[$type] ?? 0.0) > 0.0,
        ));
        if ($positiveTypes === []) {
            return array_fill_keys(ResourceComposition::TYPES, 0.0);
        }

        $amounts = array_fill_keys(ResourceComposition::TYPES, 0.0);
        $remaining = $amount;
        $lastIndex = count($positiveTypes) - 1;
        foreach ($positiveTypes as $index => $type) {
            if ($index === $lastIndex) {
                $amounts[$type] = round(max(0.0, $remaining), 4);
                break;
            }

            $resourceAmount = min($remaining, round($amount * (float) ($profile[$type] ?? 0.0), 4));
            $amounts[$type] = $resourceAmount;
            $remaining = round($remaining - $resourceAmount, 4);
        }

        return $amounts;
    }

    /**
     * @param array<string, float> $profile
     */
    private function cargoAmountForResourceProfile(float $amount, array $profile): float
    {
        return $this->cargoAmountForResources($this->resourceAmountsForTotal($amount, $profile));
    }

    /**
     * @param array<string, float> $amounts
     */
    private function cargoAmountForResources(array $amounts): float
    {
        $total = 0.0;
        foreach (ResourceComposition::TYPES as $type) {
            if ($type === ResourceComposition::DEUTERIUM) {
                continue;
            }

            $total += max(0.0, (float) ($amounts[$type] ?? 0.0));
        }

        return round($total, 4);
    }

    private function isJettisonableDriftingItemType(string $type): bool
    {
        return in_array($type, [
            ProbeItem::TYPE_RELIQUARY,
            ProbeItem::TYPE_WAYPOINT_BOOKMARK,
            ProbeItem::TYPE_STEEL_BAR,
            ProbeItem::TYPE_STEEL_PLATE,
            ProbeItem::TYPE_MICRO_CONDUCTOR,
            ProbeItem::TYPE_CERAMIC_INSULATOR,
            ProbeItem::TYPE_CRYSTAL_SUBSTRATE,
            ProbeItem::TYPE_DOPANT_MATRIX,
            ProbeItem::TYPE_INTEGRATED_CIRCUIT,
            ProbeItem::TYPE_ELECTRIC_MOTOR,
            ProbeItem::TYPE_BATTERY_PACK,
            ProbeItem::TYPE_LINEAR_ACTUATOR,
            ProbeItem::TYPE_ATOMIC_PRINTER_PART,
            ProbeItem::TYPE_DEUTERIUM_ENGINE,
            ProbeItem::TYPE_SOLAR_PANEL,
            ProbeItem::TYPE_SCUT_RELAY,
            ProbeItem::TYPE_SCUT_TRANSIT_BEACON,
            ProbeItem::TYPE_THERMAL_PROTECTION_SHELL,
            ProbeItem::TYPE_PARACHUTE_PACK,
            ProbeItem::TYPE_DESCENT_GUIDANCE_MODULE,
            ProbeItem::TYPE_ATMOSPHERIC_DROP_KIT,
        ], true);
    }

    private function itemDisplayName(string $type, ?string $fallback = null): string
    {
        return match ($type) {
            ProbeItem::TYPE_WAYPOINT_BOOKMARK => ProbeItem::WAYPOINT_BOOKMARK_NAME,
            ProbeItem::TYPE_STEEL_BAR => ProbeItem::STEEL_BAR_NAME,
            ProbeItem::TYPE_STEEL_PLATE => ProbeItem::STEEL_PLATE_NAME,
            ProbeItem::TYPE_ADDITIONAL_CONTAINER => ProbeItem::ADDITIONAL_CONTAINER_NAME,
            ProbeItem::TYPE_MICRO_CONDUCTOR => ProbeItem::MICRO_CONDUCTOR_NAME,
            ProbeItem::TYPE_CERAMIC_INSULATOR => ProbeItem::CERAMIC_INSULATOR_NAME,
            ProbeItem::TYPE_CRYSTAL_SUBSTRATE => ProbeItem::CRYSTAL_SUBSTRATE_NAME,
            ProbeItem::TYPE_DOPANT_MATRIX => ProbeItem::DOPANT_MATRIX_NAME,
            ProbeItem::TYPE_INTEGRATED_CIRCUIT => ProbeItem::INTEGRATED_CIRCUIT_NAME,
            ProbeItem::TYPE_ELECTRIC_MOTOR => ProbeItem::ELECTRIC_MOTOR_NAME,
            ProbeItem::TYPE_BATTERY_PACK => ProbeItem::BATTERY_PACK_NAME,
            ProbeItem::TYPE_LINEAR_ACTUATOR => ProbeItem::LINEAR_ACTUATOR_NAME,
            ProbeItem::TYPE_ATOMIC_PRINTER_PART => ProbeItem::ATOMIC_PRINTER_PART_NAME,
            ProbeItem::TYPE_DEUTERIUM_ENGINE => ProbeItem::DEUTERIUM_ENGINE_NAME,
            ProbeItem::TYPE_SOLAR_PANEL => ProbeItem::SOLAR_PANEL_NAME,
            ProbeItem::TYPE_SCUT_RELAY => ProbeItem::SCUT_RELAY_NAME,
            ProbeItem::TYPE_SCUT_TRANSIT_BEACON => ProbeItem::SCUT_TRANSIT_BEACON_NAME,
            ProbeItem::TYPE_THERMAL_PROTECTION_SHELL => ProbeItem::THERMAL_PROTECTION_SHELL_NAME,
            ProbeItem::TYPE_PARACHUTE_PACK => ProbeItem::PARACHUTE_PACK_NAME,
            ProbeItem::TYPE_DESCENT_GUIDANCE_MODULE => ProbeItem::DESCENT_GUIDANCE_MODULE_NAME,
            ProbeItem::TYPE_ATMOSPHERIC_DROP_KIT => ProbeItem::ATMOSPHERIC_DROP_KIT_NAME,
            default => $fallback !== null && trim($fallback) !== '' ? $fallback : $type,
        };
    }

    private function nextDroneProbeName(int $playerId): string
    {
        $existing = array_map(
            static fn(NeumannProbe $probe): string => strtolower($probe->name),
            $this->probes->findAllByPlayerId($playerId),
        );
        for ($index = 1; $index < 100000; $index++) {
            $candidate = 'drone-' . $index;
            if (!in_array($candidate, $existing, true)) {
                return $candidate;
            }
        }

        return 'drone-' . bin2hex(random_bytes(4));
    }

    private function craftingConfig(): array
    {
        return Config::getArray($this->config, 'crafting');
    }

    private function miningTravelSeconds(): int
    {
        return max(0, Config::int($this->config, 'manny.actions.miningTravelSeconds', self::MINING_TRAVEL_SECONDS));
    }

    private function miningAmountPerTick(): float
    {
        return max(0.0001, Config::float($this->config, 'manny.actions.miningAmountPerTick', self::MINING_AMOUNT_PER_TICK));
    }

    private function miningTickSeconds(): int
    {
        return max(1, Config::int($this->config, 'manny.actions.miningTickSeconds', self::MINING_TICK_SECONDS));
    }

    private function salvageSeconds(): int
    {
        return max(1, Config::int($this->config, 'manny.actions.salvageSeconds', self::SALVAGE_SECONDS));
    }

    private function detachStorageContainerSeconds(): int
    {
        return $this->salvageSeconds() + 60;
    }

    private function dropStorageContainerSeconds(): int
    {
        return $this->salvageSeconds() + 120;
    }

    private function waypointBookmarkInstallSeconds(): int
    {
        return max(1, Config::int($this->config, 'manny.actions.waypointBookmarkInstallSeconds', self::WAYPOINT_BOOKMARK_INSTALL_SECONDS));
    }

    private function scutRelayTurnOnSeconds(): int
    {
        return max(1, Config::int($this->config, 'manny.actions.scutRelayTurnOnSeconds', self::SCUT_RELAY_TURN_ON_SECONDS));
    }

    private function storageMoveSecondsPerUnit(): int
    {
        return max(1, Config::int($this->config, 'manny.actions.storageMoveSecondsPerUnit', self::STORAGE_MOVE_SECONDS_PER_UNIT));
    }

    private function mannyCargoCapacity(): float
    {
        return max(0.0001, Config::float($this->config, 'manny.cargoCapacity', self::MANNY_CARGO_CAPACITY));
    }

    private function mannyContainerSpace(): float
    {
        return max(0.0, Config::float($this->config, 'manny.containerSpace', self::MANNY_CONTAINER_SPACE));
    }

    private function mineablePlanetMaxMass(): float
    {
        return max(0.0, Config::float($this->config, 'manny.mineablePlanetMaxMassEarthUnits', self::MOON_MASS_EARTH_UNITS));
    }

    private function consumeAsteroidMotorFuel(NeumannProbe $probe): void
    {
        $cost = max(0.0, Config::float($this->config, 'asteroidTrajectories.fuelCostDeuteriumPercent', 0.2));
        if ($probe->deuteriumStock + 0.00001 < $cost) {
            throw new MannyActionException(422, 'insufficient_deuterium', 'The probe needs 0.2 deuterium point for this asteroid motor.');
        }
        $probe->deuteriumStock = round($probe->deuteriumStock - $cost, 4);
        $this->probes->save($probe);
    }

    private function maxDeuteriumPercent(?NeumannProbe $probe = null): float
    {
        $max = ProbeModel::baseMaxDeuteriumPercent(
            $probe?->model ?? ProbeModel::GENERIC,
            max(0.0001, Config::float($this->config, 'probe.maxDeuteriumPercent', 100.0)),
        );
        if (
            $probe !== null
            && $this->improvements !== null
            && $this->improvements->isDone($probe->id, ProbeImprovementCatalog::DEUTERIUM_COMPRESSION)
        ) {
            $definition = ProbeImprovementCatalog::find(ProbeImprovementCatalog::DEUTERIUM_COMPRESSION, $this->probeImprovementConfig());
            $effects = is_array($definition['effects'] ?? null) ? $definition['effects'] : [];
            $compressionMaximum = (float) ($effects['maxDeuteriumPercent'] ?? ProbeImprovementCatalog::DEUTERIUM_COMPRESSION_MAX_DEUTERIUM_PERCENT);
            $max = $probe->model === ProbeModel::DEUTERIUM_TANKER ? $max * 2.0 : max($max, $compressionMaximum);
        }

        return $max;
    }

    /**
     * @return array<string, mixed>
     */
    private function probeImprovementConfig(): array
    {
        return is_array($this->config['probeImprovements'] ?? null) ? $this->config['probeImprovements'] : [];
    }

    private function mannyCargoArray(Manny $manny): array
    {
        return array_replace($manny->cargoArray(), ['capacity' => $this->mannyCargoCapacity()]);
    }

    private function addDriftingItemToSector(SectorContent $sector, string $itemType, string $name, float $containerSpace, int $quantity, ?string $originPlanetId = null): SectorDriftingItem
    {
        $quantity = max(0, $quantity);
        $objectId = SectorDriftingItem::objectIdForItemType($itemType, $originPlanetId);
        $existing = $sector->findObjectById($objectId);
        if ($existing instanceof SectorDriftingItem) {
            $drifting = $existing->withQuantity($existing->getQuantity() + $quantity);
            $sector->replaceObject($drifting);

            return $drifting;
        }

        $drifting = new SectorDriftingItem(
            $objectId,
            $this->itemDisplayName($itemType, $name),
            $itemType,
            $quantity,
            round(max(0.0, $containerSpace), 4),
            ProbeInventory::CAPACITY_UNIT,
            'Inventory items drifting in open space.',
            originPlanetId: $originPlanetId,
        );
        $sector->addObject($drifting);

        return $drifting;
    }

    private function registerMannyInSector(Manny $manny, string $state): void
    {
        if ($manny->sector === null) {
            return;
        }

        $this->mannies->setForgotten($manny, $state === SectorManny::STATE_FORGOTTEN);
        if ($state === SectorManny::STATE_FORGOTTEN) { return; }
        $this->sectors->publishAbandonedManny($manny->sector, new SectorManny(
            SectorManny::objectIdForUid($manny->uid), $manny->name, $manny->uid,
            SectorManny::STATE_ABANDONED, $this->mannyCargoArray($manny), 'Manny abandoned in open space.',
        ));
    }

    private function recoverForgottenManniesInCurrentSector(NeumannProbe $probe): void
    {
        $this->withProbeLock($probe, function (NeumannProbe $probe): void {
            foreach ($this->mannies->findForgottenBySector($probe->currentSector, $probe->id) as $candidate) {
                $this->mannies->withMannyLock($candidate->id, function (Manny $manny) use ($probe): void {
                    if (!$manny->isForgotten || $manny->probeId !== $probe->id
                        || $manny->locationType !== Manny::LOCATION_SECTOR || !$manny->isInSameSectorAs($probe)
                        || $manny->currentTask !== null) { return; }
                    $this->storage->lockMannyPlacement($probe);
                    if (!$this->storage->placeMannyOnProbe($probe, $manny)) { return; }
                    $manny->locationType = Manny::LOCATION_PROBE;
                    $manny->sector = null;
                    $this->clearTask($manny);
                    $this->mannies->save($manny);
                });
            }
        });
    }

    private function removeMannyFromSector(Manny $manny): void
    {
        $this->mannies->setForgotten($manny, false);
    }

    private function clearTask(Manny $manny, array $payload = []): void
    {
        $manny->currentTask = null;
        $manny->taskStartedAt = null;
        $manny->taskEndsAt = null;
        $manny->taskPayload = $payload;
        $manny->reservedCargoType = null;
        $manny->reservedCargoSpace = 0.0;
        $manny->reservedStorageContainerId = null;
    }

    private function isAtOrAfter(\DateTimeImmutable $now, ?string $date): bool
    {
        return $date !== null && $now->getTimestamp() >= (new \DateTimeImmutable($date))->getTimestamp();
    }
}
