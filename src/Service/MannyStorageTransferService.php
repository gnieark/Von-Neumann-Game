<?php

declare(strict_types=1);

namespace VonNeumannGame\Service;

use VonNeumannGame\Database\StorageTransaction;
use VonNeumannGame\Domain\Manny;
use VonNeumannGame\Domain\NeumannProbe;
use VonNeumannGame\Domain\ProbeItem;
use VonNeumannGame\Domain\ProbeStatus;
use VonNeumannGame\Domain\ResourceComposition;
use VonNeumannGame\Repository\GerminationDepotRepository;
use VonNeumannGame\Repository\MannyRepository;
use VonNeumannGame\Repository\NeumannProbeRepository;
use VonNeumannGame\Repository\ItemMetadataColumns;
use VonNeumannGame\Repository\DetachedStorageContainerRepository;
use VonNeumannGame\Repository\StorageContainerRepository;
use VonNeumannGame\Repository\Storage\InventoryTransferRepositoryFactory;
use VonNeumannGame\Repository\Storage\SectorStorageTransferRepository;
use VonNeumannGame\Repository\Storage\StorageLockRepository;
use VonNeumannGame\Repository\Storage\StorageReservationRepository;
use VonNeumannGame\Service\Storage\TransferLoadPlanner;

final class MannyStorageTransferService
{
    public const TASK = 'transferring_sector_storage';
    private readonly TransferLoadPlanner $planner;
    private readonly \Closure $clock;

    public function __construct(
        private readonly StorageTransaction $transaction,
        private readonly StorageLockRepository $locks,
        private readonly SectorStorageTransferRepository $transfers,
        private readonly StorageReservationRepository $reservations,
        private readonly InventoryTransferRepositoryFactory $inventories,
        private readonly GerminationDepotRepository $depots,
        private readonly DetachedStorageContainerRepository $detachedContainers,
        private readonly StorageContainerRepository $containers,
        private readonly MannyRepository $mannies,
        private readonly NeumannProbeRepository $probes,
        private readonly ProbeStorageService $storage,
        private readonly array $config = [],
        ?\Closure $clock = null,
        private readonly ?ProbeLootingStorageService $probeLootingStorage = null,
    )
    {
        $this->planner = new TransferLoadPlanner();
        $this->clock = $clock ?? static fn(): \DateTimeImmutable => new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    public function start(NeumannProbe $selectedProbe, string $mannyUid, array $payload, bool $cleanSource = true): array
    {
        if ($cleanSource) { $this->cleanProbeSource($payload['objectId'] ?? null); }
        $looting = is_string($payload['objectId'] ?? null) && str_starts_with($payload['objectId'], 'probe-');
        if ($looting) {
            if (($payload['direction'] ?? null) === 'to_storage') { throw new MannyActionException(422, 'invalid_direction', 'Vous pouvez uniquement prélever ce stockage.'); }
            $this->looting()->cargo(is_array($payload['resources'] ?? null) ? $payload['resources'] : [], []);
        }
        $kind = $payload['kind'] ?? null;
        $keys = ['objectId','direction','containerId','kind', $kind === 'resources' ? 'resources' : 'itemIds'];
        if (!in_array($kind,['resources','items'],true) || array_diff(array_keys($payload),$keys) !== [] || array_diff($keys,array_keys($payload)) !== []
            || !in_array($payload['direction'] ?? null,['to_storage','from_storage'],true)
            || !is_string($payload['objectId']) || $payload['objectId'] === '' || !is_string($payload['containerId']) || $payload['containerId'] === '') {
            throw new MannyActionException(400,'bad_request','Invalid storage transfer payload.');
        }
        $resources=$kind==='resources' ? $payload['resources'] : [];
        $ids=$kind==='items' ? $payload['itemIds'] : [];
        if (!is_array($resources) || !is_array($ids) || !array_is_list($ids) || count($ids)>500 || ($resources===[] && $ids===[])) { throw new MannyActionException(400,'bad_request','Nonempty content is required.'); }
        foreach($ids as $id){if(!is_string($id)||$id===''){throw new MannyActionException(400,'bad_request','Invalid item ID.');}}
        if(count(array_unique($ids,SORT_STRING))!==count($ids)){throw new MannyActionException(400,'bad_request','Duplicate item IDs.');}
        if(array_diff(array_keys($resources),TransferLoadPlanner::RESOURCE_TYPES)!==[]){throw new MannyActionException(400,'bad_request','Unknown resource type.');}
        if (array_key_exists('deuterium', $resources)) {
            throw new MannyActionException(400, 'bad_request', 'Deuterium cannot be transferred through this endpoint.');
        }
        try { foreach($resources as $amount){TransferLoadPlanner::units($amount);} }
        catch(\InvalidArgumentException $error){throw new MannyActionException(400,'bad_request',$error->getMessage());}
        return $this->transaction->run(function()use($selectedProbe,$mannyUid,$payload,$resources,$ids,$kind,$looting):array{
            $this->locks->lock('probe',$selectedProbe->id);
            $probe=$this->probes->findById($selectedProbe->id) ?? throw new MannyActionException(404,'not_found','Probe not found.');
            if (!in_array($probe->status,[ProbeStatus::Idle,ProbeStatus::Orbiting],true)) { throw new MannyActionException(409,'probe_busy','The probe must be available in its sector.'); }
            $manny=$this->mannies->findByUidForProbe($probe->id,$mannyUid);
            if($manny===null){throw new MannyActionException(404,'manny_not_found','Manny not found.');}
            $this->locks->lock('manny',$manny->id);
            $manny=$this->mannies->findById($manny->id) ?? throw new \RuntimeException('Manny missing.');
            if(!$manny->isOnProbe()||$manny->currentTask!==null){throw new MannyActionException(409,'manny_busy','An idle embarked Manny is required.');}
            $container=$this->containers->findByUidForProbe($probe->id,$payload['containerId']);
            if(!$container){throw new MannyActionException(404,'not_found','Container not found.');}
            if ($looting) {
                $sourceContext = $this->looting()->source($probe, $manny, $payload['objectId']);
                $this->looting()->lockContainers(['external_storage_id' => $sourceContext['container']->id, 'container_id' => $container->id]);
                $lockedSourceId = $sourceContext['container']->id;
                $sourceContext = $this->looting()->source($probe, $manny, $payload['objectId']);
                if ($sourceContext['container']->id !== $lockedSourceId
                    || $this->containers->findByUidForProbe($probe->id, $container->uid)?->id !== $container->id) {
                    throw new MannyActionException(404, 'not_found', 'Le stockage a changé.');
                }
                if (array_intersect($ids, ['probe-' . $sourceContext['probe']->id . '-atomic-3d-printer', 'probe-' . $sourceContext['probe']->id . '-deuterium-tank']) !== []) {
                    throw new MannyActionException(422, 'protected_cargo', 'Vous ne pouvez prélever ni les équipements installés ni la cuve.');
                }
                $this->storage->assertContentsAvailableForTransfer($sourceContext['probe'], $sourceContext['container']->uid, $resources, $ids);
                $external = ['kind' => 'container', 'id' => $sourceContext['container']->id,
                    'port' => $this->inventories->create('container', $sourceContext['container']->id)];
            } else {
                $this->locks->lock('container',$container->id);
                $external=$this->external($probe,$payload['objectId']);
            }
            $outgoing=$payload['direction']==='to_storage';
            if($outgoing){$this->storage->assertContentsAvailableForTransfer($probe,$payload['containerId'],$resources,$ids);}
            $source=$outgoing ? $this->inventories->create('container',$container->id) : $external['port'];
            try { $items=$source->items($ids); }
            catch (OthersActionException $error) {
                if ($looting && $error->errorCode === 'item_not_transportable') { $this->looting()->cargo([], ['additional_container']); }
                if ($looting && $error->errorCode === 'insufficient_resources') {
                    foreach ($ids as $uid) {
                        if ($this->mannies->findByUidForProbe($sourceContext['probe']->id, $uid) !== null) { $this->looting()->cargo([], ['manny']); }
                    }
                }
                throw $error;
            }
            if ($looting) {
                $this->looting()->cargo($resources, array_column($items, 'type'));
                $items = $this->looting()->transportedItems($items);
            }
            $types=[...array_keys($resources),...array_column($items,'type')];
            if ($outgoing && $external['kind']==='detached') {
                if(array_intersect($types,$this->detachedContainers->excludedResourceTypes((string) $external['id']))!==[]){throw new MannyActionException(422,'storage_exclusion','The destination excludes this content.');}
            }
            $capacity=$this->storage->transferContainerCapacity($probe,$payload['containerId'],$outgoing?[]:$types);
            $onboard=$this->inventories->create('container',$container->id,(float)$capacity['available'],$probe->id);
            $destination=$outgoing?$external['port']:$onboard;
            $now=($this->clock)();
            $cargo=(float)($this->config['manny']['cargoCapacity']??0.05);
            $seconds=$kind==='resources' ? 2*(int)($this->config['manny']['actions']['miningTravelSeconds']??900) : (int)($this->config['manny']['actions']['salvageSeconds']??300);
            try{$plan=$this->planner->plan($resources,$items,$cargo,$seconds,$kind==='items');$ends=$this->planner->endsAt($plan,$now);}
            catch(\InvalidArgumentException $error){throw new MannyActionException(422,'invalid_transfer',$error->getMessage());}
            if ($looting) { $plan['probeLooting'] = $this->looting()->names($probe, $manny, $sourceContext['probe'], $items); }
            $publicId='storage_transfer_'.bin2hex(random_bytes(12));
            $transferId=$this->transfers->createManny($publicId,$probe->playerId,$manny->uid,$probe->id,$manny->id,$external['kind'],$external['id'],$payload['objectId'],$container->id,$container->uid,$payload['direction'],$plan,$resources,$items,$now->format('c'),$ends->format('c'));
            if ($looting) { $this->transfers->recordProbeSource($transferId, $sourceContext['probe']->id, $sourceContext['sourcePlayerId'], $sourceContext['sourceActivityAt']); }
            $source->reserve($transferId,0,$resources,$items,$now->format('c'));
            $destination->reserveCapacity($transferId,$plan['totalUnits']/10000,$now->format('c'));
            $this->storage->releaseMannyFromStorage($manny);
            $manny->locationType=Manny::LOCATION_SECTOR;$manny->sector=$probe->currentSector;
            $manny->currentTask=self::TASK;$manny->taskStartedAt=$now->format('c');$manny->taskEndsAt=$ends->format('c');
            $manny->taskPayload=['transferId'=>$publicId,'objectId'=>$payload['objectId'],'direction'=>$payload['direction'],'durationSeconds'=>$plan['durationSeconds']];
            $this->mannies->save($manny);
            return ['transfer'=>$this->present($this->transfers->findByPublicId($publicId)),'manny'=>$this->mannies->findById($manny->id)];
        });
    }

    public function startDeuteriumFromExternalStorage(NeumannProbe $selectedProbe, string $mannyUid, array $payload, bool $cleanSource = true): array
    {
        if ($cleanSource) { $this->cleanProbeSource($payload['objectId'] ?? null); }
        if (is_string($payload['objectId'] ?? null) && str_starts_with($payload['objectId'], 'probe-')) { $this->looting()->cargo(['deuterium' => 1], []); }
        if (array_diff(array_keys($payload), ['objectId', 'amount']) !== []
            || !is_string($payload['objectId'] ?? null) || $payload['objectId'] === '') {
            throw new MannyActionException(400, 'bad_request', 'objectId and a positive amount in ECE are required.');
        }
        try {
            $requestedUnits = TransferLoadPlanner::units($payload['amount'] ?? null);
        } catch (\InvalidArgumentException $error) {
            throw new MannyActionException(400, 'bad_request', $error->getMessage());
        }

        return $this->transaction->run(function () use ($selectedProbe, $mannyUid, $payload, $requestedUnits): array {
            $this->locks->lock('probe', $selectedProbe->id);
            $probe = $this->probes->findById($selectedProbe->id) ?? throw new MannyActionException(404, 'not_found', 'Probe not found.');
            if (!in_array($probe->status, [ProbeStatus::Idle, ProbeStatus::Orbiting], true)) {
                throw new MannyActionException(409, 'probe_busy', 'The probe must be stationary.');
            }
            $manny = $this->mannies->findByUidForProbe($probe->id, $mannyUid)
                ?? throw new MannyActionException(404, 'manny_not_found', 'Manny not found.');
            $this->locks->lock('manny', $manny->id);
            $manny = $this->mannies->findById($manny->id) ?? throw new \RuntimeException('Manny missing.');
            if (!$manny->isOnProbe() || $manny->currentTask !== null) {
                throw new MannyActionException(409, 'manny_busy', 'An idle embarked Manny is required.');
            }
            $external = $this->external($probe, $payload['objectId'], false);
            $acceptedUnits = min($requestedUnits, $this->availableTankUnits($probe));
            if ($acceptedUnits === 0) {
                throw new MannyActionException(409, 'probe_deuterium_full', 'No unreserved tank capacity is available for deuterium.');
            }
            $amount = $acceptedUnits / 10000;
            $resources = ['deuterium' => $amount];
            $now = ($this->clock)();
            // One fixed trip: five minutes outbound, five minutes returning with the fuel.
            $plan = $this->planner->plan($resources, [], $amount, 600);
            $plan['tankTransfer'] = [
                'requestedAmountEce' => $requestedUnits / 10000,
                'acceptedAmountEce' => $amount,
                'tankPoints' => round($amount * ResourceComposition::DEUTERIUM_TANK_POINTS_PER_ECE, 4),
                'clamped' => $acceptedUnits < $requestedUnits,
            ];
            $ends = $this->planner->endsAt($plan, $now);
            $publicId = 'storage_transfer_' . bin2hex(random_bytes(12));
            $transferId = $this->transfers->createManny($publicId, $probe->playerId, $manny->uid, $probe->id, $manny->id,
                $external['kind'], $external['id'], $payload['objectId'], null, null, 'from_storage', $plan, $resources, [], $now->format('c'), $ends->format('c'));
            $external['port']->reserve($transferId, 0, $resources, [], $now->format('c'));
            $this->reservations->reserveProbeTank($transferId, $probe->id, $amount);
            $this->storage->releaseMannyFromStorage($manny);
            $manny->locationType = Manny::LOCATION_SECTOR;
            $manny->sector = $probe->currentSector;
            $manny->currentTask = self::TASK;
            $manny->taskStartedAt = $now->format('c');
            $manny->taskEndsAt = $ends->format('c');
            $manny->taskPayload = ['transferId' => $publicId, 'objectId' => $payload['objectId'],
                'direction' => 'from_storage', 'durationSeconds' => 600, 'tankTransfer' => $plan['tankTransfer']];
            $this->mannies->save($manny);
            return ['transfer' => $this->present($this->transfers->findByPublicId($publicId)), 'manny' => $this->mannies->findById($manny->id)];
        });
    }

    /** Caller holds the probe lock. Quantities round down to the raw stock precision (0.0001 ECE). */
    private function availableTankUnits(NeumannProbe $probe, int $ignoredTransferId = 0): int
    {
        $remainingEce = ($this->storage->maxDeuteriumPercent($probe) - $probe->deuteriumStock)
            / ResourceComposition::DEUTERIUM_TANK_POINTS_PER_ECE - $this->reservations->reservedProbeTank($probe->id, $ignoredTransferId);
        return max(0, (int) floor(round($remainingEce * 10000, 6)));
    }

    /** Rechecks discovery before reading any content. Parent row locks serialize partial stock mutations. */
    private function external(NeumannProbe $probe,string $objectId, bool $withCapacity = true):array
    {
        $depot=$this->depots->find($objectId);
        if($depot!==null){
            $row=$this->locks->lock('depot',(int)$depot['id']);
            if($row['state']!=='open'||!$this->depots->hasAccess((int) $row['id'],$probe->id)||!$this->local($probe,$row)){throw new MannyActionException(404,'not_found','Storage not found.');}
            return ['kind'=>'depot','id'=>(int)$row['id'],'row'=>$row,'port'=>$this->inventories->create('depot',(int)$row['id'])];
        }
        $row=$this->locks->lock('detached',$objectId);
        if(!$row||!$this->local($probe,$row)||!in_array($row['mode'],['drifting','hidden_on_asteroid','hidden_on_dormant_construct'],true)){throw new MannyActionException(404,'not_found','Storage not found.');}
        if(\VonNeumannGame\Sector\SectorDetachedContainer::isHiddenMode($row['mode'])){
            if(!$this->detachedContainers->isDiscovered($objectId,$probe->playerId)){throw new MannyActionException(404,'not_found','Storage not found.');}
        }
        if($row['status']!=='available'){throw new MannyActionException(409,'storage_reserved','The container is reserved for recovery.');}
        $free=null;
        if ($withCapacity) {
        $free=round((float)$row['capacity']-$this->detachedContainers->occupiedSpace($objectId),4);
        }
        return ['kind'=>'detached','id'=>$objectId,'row'=>$row,'port'=>$this->inventories->create('detached',$objectId,$free)];
    }

    private function local(NeumannProbe $probe,array $row):bool
    {
        return [(int)$row['sector_x'],(int)$row['sector_y'],(int)$row['sector_z']]===[$probe->currentSector->getX(),$probe->currentSector->getY(),$probe->currentSector->getZ()];
    }

    public function get(NeumannProbe $probe,string $id):array
    {
        $row=$this->transfers->findMannyForProbe($id,$probe->id,$probe->playerId);
        if(!$row){throw new MannyActionException(404,'not_found','Transfer not found.');}
        if ($row['source_probe_id'] !== null && $row['status'] === 'queued') {
            $this->looting()->cleanPlayer((int) $row['source_player_id']);
            $row = $this->transfers->findByPublicId($id);
        }
        return $this->present($row);
    }

    private function present(array $row):array
    {
        $plan=json_decode($row['manifest_json'],true,512,JSON_THROW_ON_ERROR);
        return \VonNeumannGame\Service\Storage\StoragePublicData::normalize(['id'=>$row['public_id'],'actor'=>['kind'=>'manny','id'=>$row['actor_public_id']],'objectId'=>$row['object_public_id'],'containerId'=>$row['container_public_id'],
            'direction'=>$row['direction'],'resources'=>json_decode($row['resources_json'],true,512,JSON_THROW_ON_ERROR),'itemIds'=>array_column(json_decode($row['items_json'],true,512,JSON_THROW_ON_ERROR),'id'),
            'status'=>$row['status'],'startedAt'=>$row['started_at'],'endsAt'=>$row['ends_at'],'durationSeconds'=>$plan['durationSeconds'],'tripCount'=>$plan['tripCount'],
            'result'=>$row['result_json']===null?null:json_decode($row['result_json'],true,512,JSON_THROW_ON_ERROR),'error'=>$row['error_json']===null?null:json_decode($row['error_json'],true,512,JSON_THROW_ON_ERROR)]
            + (isset($plan['tankTransfer']) ? ['tankTransfer' => $plan['tankTransfer']] : []));
    }

    /** Delivery commits once; returning the actor to storage is handled separately by the Manny handler. */
    public function complete(string $id,string $causalTime,?string $reason=null):array
    {
        return $this->settle($id, $causalTime, $reason, false);
    }

    public function abandon(string $id, string $now): array
    {
        return $this->settle($id, $now, 'technical_failure', true);
    }

    private function settle(string $id, string $causalTime, ?string $reason, bool $abandon): array
    {
        return $this->transaction->run(function()use($id,$causalTime,$reason,$abandon):array{
            $initial=$this->transfers->findByPublicId($id);
            if(!$initial||$initial['actor_kind']!=='manny'){throw new \RuntimeException('Manny transfer missing.');}
            $this->locks->lock('probe',(int)$initial['probe_id']);
            if($initial['manny_id']!==null){$this->locks->lock('manny',(int)$initial['manny_id']);}
            $row=$this->locks->lock('transfer',(int)$initial['id']);
            if($row['status']!=='queued'){return $this->present($row);}
            $abandon = $abandon || $this->transfers->recoveryRequired($row);
            if ($row['source_probe_id'] !== null) { return $this->completeProbeTransfer($row, $causalTime, $reason, $abandon); }
            if ($abandon) { return $this->completeAbandonedTransfer($row, $causalTime, $reason); }
            if ($row['container_id'] !== null) { $this->locks->lock('container', (int) $row['container_id']); }
            $this->locks->lock($row['external_storage_kind'],$row['external_storage_kind']==='depot'?(int)$row['external_storage_id']:$row['external_storage_id']);
            $plan=json_decode($row['manifest_json'],true,512,JSON_THROW_ON_ERROR);$elapsed=strtotime($causalTime)-strtotime($row['started_at']);
            if($elapsed >= $plan['durationSeconds']){$reason=null;}elseif($reason===null){return $this->present($row);}
            $probe=$this->probes->findById((int)$row['probe_id']);
            $tankTransfer = isset($plan['tankTransfer']);
            $onboard = $tankTransfer ? null : $this->inventories->create('container',(int)$row['container_id'],probeId:(int)$row['probe_id']);
            $external=$this->inventories->create($row['external_storage_kind'],$row['external_storage_kind']==='depot'?(int)$row['external_storage_id']:$row['external_storage_id']);
            [$source,$destination]=$row['direction']==='to_storage'?[$onboard,$external]:[$external,$onboard];
            $resources=json_decode($row['resources_json'],true,512,JSON_THROW_ON_ERROR);$items=json_decode($row['items_json'],true,512,JSON_THROW_ON_ERROR);
            $lost=['resources'=>[],'itemIds'=>[]];$delivered=['resources'=>[],'itemIds'=>[]];
            if($reason===null){
                $deliveredResources = $resources;
                if ($tankTransfer) {
                    if ($probe === null) { throw new \RuntimeException('Destination probe missing.'); }
                    $units = min(TransferLoadPlanner::units($resources['deuterium']), $this->availableTankUnits($probe, (int) $row['id']));
                    $deliveredResources = $units > 0 ? ['deuterium' => $units / 10000] : [];
                    if ($units > 0) {
                        $this->probes->addDeuteriumStock($probe->id, $units / 10000 * ResourceComposition::DEUTERIUM_TANK_POINTS_PER_ECE, $this->storage->maxDeuteriumPercent($probe));
                    }
                }
                $source->debit((int)$row['id'],0,$deliveredResources,array_column($items,'id'),$causalTime);
                $destination?->credit($deliveredResources,$items,$causalTime);
                $delivered=['resources'=>$deliveredResources,'itemIds'=>array_column($items,'id')];
            }elseif($reason==='manny_destroyed'){
                $cargo=$this->planner->cargoAt($plan,$elapsed,$row['direction']);
                $lost = $this->lostCargo($cargo, $items);
                $source->debit((int)$row['id'],0,$lost['resources'],$lost['itemIds'],$causalTime);
            }
            $source->release((int)$row['id'],0,$causalTime);$destination?->release((int)$row['id'],0,$causalTime);
            if ($tankTransfer) {
                $this->reservations->releaseProbeTank((int) $row['id']);
            }
            $released=['resources'=>[],'itemIds'=>array_values(array_diff(array_column($items,'id'),$delivered['itemIds'],$lost['itemIds']))];
            foreach($resources as $type=>$amount){
                $remaining=round($amount-($delivered['resources'][$type]??0)-($lost['resources'][$type]??0),4);
                if($remaining>0){$released['resources'][$type]=$remaining;}
            }
            $result=['outcome'=>$reason??'delivered','delivered'=>$delivered,'lost'=>$lost,'released'=>$released];
            if ($tankTransfer) {
                $result['deliveredTankPoints'] = round(($delivered['resources']['deuterium'] ?? 0) * ResourceComposition::DEUTERIUM_TANK_POINTS_PER_ECE, 4);
            }
            $status=$reason===null?'succeeded':($reason==='manny_destroyed'?'failed':'canceled');
            $this->transfers->finish((int) $row['id'], $status, $result, $causalTime);
            $row['status']=$status;$row['result_json']=json_encode($result,JSON_THROW_ON_ERROR);
            if($reason!==null && $row['manny_id']!==null){
                $manny=$this->mannies->findById((int)$row['manny_id']);
                if($manny!==null && $manny->currentTask===self::TASK){$manny->currentTask=null;$manny->taskEndsAt=null;$manny->taskStartedAt=null;$manny->taskPayload=['lastTask'=>self::TASK,'transferId'=>$id,'result'=>$status];$this->mannies->save($manny);}
            }
            return $this->present($row);
        });
    }

    private function looting(): ProbeLootingTransferService
    {
        return ($this->probeLootingStorage ?? throw new \LogicException('Probe storage service required.'))->transfers;
    }

    public function cleanProbeSource(mixed $objectId): void
    {
        if (is_string($objectId) && str_starts_with($objectId, 'probe-')) { $this->looting()->cleanSource($objectId); }
    }

    /** Called under the carrier, actor and transfer locks, in the scheduler/command unit. */
    private function completeProbeTransfer(array $row, string $now, ?string $reason, bool $abandon = false): array
    {
        $plan = json_decode($row['manifest_json'], true, 512, JSON_THROW_ON_ERROR);
        $elapsed = strtotime($now) - strtotime($row['started_at']);
        if (!$abandon && $elapsed < $plan['durationSeconds'] && $reason === null) { return $this->present($row); }
        $this->looting()->lockContainers($row);
        $probe = $this->probes->findById((int) $row['probe_id']);
        $manny = $row['manny_id'] === null ? null : $this->mannies->findById((int) $row['manny_id']);
        $resources = json_decode($row['resources_json'], true, 512, JSON_THROW_ON_ERROR);
        $items = json_decode($row['items_json'], true, 512, JSON_THROW_ON_ERROR);
        $interruption = $reason;
        $destroyed = $reason === 'manny_destroyed';
        $eligible = false;
        if ($row['invalidated_at'] !== null) {
            $reason = $row['invalidation_reason'];
        } elseif ($abandon) {
            $reason = 'technical_failure';
        } else {
            try {
                if ($probe === null || $manny === null) { throw new MannyActionException(409, 'actor_unavailable', 'La Manny ou sa sonde n’est plus disponible.'); }
                if ($manny->probeId !== $probe->id || $manny->currentTask !== self::TASK || ($manny->taskPayload['transferId'] ?? null) !== $row['public_id']) {
                    throw new MannyActionException(409, 'actor_unavailable', 'La tâche de la Manny a changé.');
                }
                $destination = $this->containers->findByUidForProbe($probe->id, $row['container_public_id']);
                if ($destination === null || $destination->id !== (int) $row['container_id']) {
                    throw new MannyActionException(409, 'destination_unavailable', 'Le container de destination n’est plus disponible.');
                }
                $this->storage->assertTransferDestinationStillFits($probe, $destination->uid, [...array_keys($resources), ...array_column($items, 'type')]);
                if (!$this->transfers->probeCapacityIsReserved($row, $plan['totalUnits'] / 10000)) {
                    throw new MannyActionException(409, 'destination_unavailable', 'La place réservée n’est plus disponible.');
                }
                $this->looting()->cargo($resources, array_column($items, 'type'));
                if (!$this->transfers->probeCargoIsReserved($row, $resources, $items) || $row['reservations_released_at'] !== null) {
                    throw new MannyActionException(409, 'cargo_unavailable', 'La cargaison réservée n’est plus disponible.');
                }
                // Final eligibility read, after all stock locks/checks. Never lock the owner.
                $this->looting()->source($probe, $manny, $row['object_public_id'], $row);
                $eligible = true;
            } catch (MannyActionException $error) {
                $reason = $error->errorCode === 'not_found' ? 'source_unavailable' : $error->errorCode;
            }
        }
        $empty = ['resources' => [], 'itemIds' => []];
        $delivered = $lost = $empty;
        $source = $this->inventories->create('container', (int) $row['external_storage_id']);
        if ($reason === null) {
            $source->debit((int) $row['id'], 0, $resources, array_column($items, 'id'), $now);
            $this->inventories->create('container', (int) $row['container_id'], probeId: $probe->id)->credit($resources, $items, $now);
            $delivered = ['resources' => $resources, 'itemIds' => array_column($items, 'id')];
        } elseif ($reason === 'manny_destroyed' && $eligible) {
            $cargo = $this->planner->cargoAt($plan, $elapsed, $row['direction']);
            $lost = $this->lostCargo($cargo, $items);
            $source->debit((int) $row['id'], 0, $lost['resources'], $lost['itemIds'], $now);
        }
        if ($row['reservations_released_at'] === null) { $this->looting()->release($row, $now); }
        $released = ['resources' => [], 'itemIds' => array_values(array_diff(array_column($items, 'id'), $delivered['itemIds'], $lost['itemIds']))];
        foreach ($resources as $type => $amount) {
            $remaining = round($amount - ($delivered['resources'][$type] ?? 0) - ($lost['resources'][$type] ?? 0), 4);
            if ($remaining > 0) { $released['resources'][$type] = $remaining; }
        }
        $result = ['outcome' => $reason ?? 'delivered', 'delivered' => $delivered, 'lost' => $lost, 'released' => $released];
        $status = $reason === null ? 'succeeded' : 'failed';
        $error = $reason === null ? null : ['code' => $reason, 'message' => match ($reason) {
            'target_reactivated' => 'La sonde cible s’est réveillée. Ses inventaires ne sont plus disponibles.',
            'technical_failure' => 'Le prélèvement a été abandonné après une erreur technique. La Manny survivante revient automatiquement.',
            default => 'Le prélèvement a échoué : ses conditions ne sont plus réunies.',
        }];
        $this->transfers->finish((int) $row['id'], $status, $result, $now, $error);
        $this->looting()->notify($row, $plan, $result, $now);
        if ($reason !== null) { $this->returnAfterFailure($row, $manny, $probe, $now, $elapsed, $reason, $destroyed, $interruption); }
        return $this->present($this->transfers->findByPublicId($row['public_id']));
    }

    /** Cleanup-only path for the other SQL storage kinds. It never calls debit/credit. */
    private function completeAbandonedTransfer(array $row, string $now, ?string $interruption): array
    {
        if ($row['container_id'] !== null) { $this->locks->lock('container', (int) $row['container_id']); }
        $kind = $row['external_storage_kind'];
        $id = $kind === 'depot' ? (int) $row['external_storage_id'] : $row['external_storage_id'];
        $this->locks->lock($kind, $id);
        $this->transfers->forgetMissingInventoryResourceClaims((int) $row['id'], $kind, $id);
        $this->inventories->create($kind, $id)->release((int) $row['id'], 0, $now);
        if ($row['container_id'] !== null) {
            $this->transfers->forgetMissingResourceClaims((int) $row['id'], (int) $row['container_id']);
            $this->inventories->create('container', (int) $row['container_id'])->release((int) $row['id'], 0, $now);
        }
        $this->reservations->releaseProbeTank((int) $row['id']);
        $resources = json_decode($row['resources_json'], true, 512, JSON_THROW_ON_ERROR);
        $items = json_decode($row['items_json'], true, 512, JSON_THROW_ON_ERROR);
        $result = ['outcome' => 'technical_failure', 'delivered' => ['resources' => [], 'itemIds' => []],
            'lost' => ['resources' => [], 'itemIds' => []], 'released' => ['resources' => $resources, 'itemIds' => array_column($items, 'id')]];
        $this->transfers->finish((int) $row['id'], 'failed', $result, $now,
            ['code' => 'technical_failure', 'message' => 'Le transfert a été abandonné après une erreur technique. La Manny survivante revient automatiquement.']);
        $manny = $row['manny_id'] === null ? null : $this->mannies->findById((int) $row['manny_id']);
        $probe = $this->probes->findById((int) $row['probe_id']);
        $this->returnAfterFailure($row, $manny, $probe, $now, strtotime($now)-strtotime($row['started_at']), 'technical_failure', $interruption === 'manny_destroyed', $interruption);
        return $this->present($this->transfers->findByPublicId($row['public_id']));
    }

    private function returnAfterFailure(array $row, ?Manny $manny, ?NeumannProbe $probe, string $now, int $elapsed,
        string $reason, bool $destroyed, ?string $interruption): void
    {
        if ($manny === null || $manny->currentTask !== self::TASK || ($manny->taskPayload['transferId'] ?? null) !== $row['public_id']) { return; }
        $payload = ['lastTask' => self::TASK, 'transferId' => $row['public_id'], 'result' => 'failed', 'reason' => $reason];
        if ($destroyed) {
            $manny->currentTask = null; $manny->taskStartedAt = $manny->taskEndsAt = null;
        } elseif ($probe === null || !$manny->isInSameSectorAs($probe) || in_array($probe->status, [ProbeStatus::Dead, ProbeStatus::TrappedByBlackHole], true) || in_array($interruption, ['carrier_departure', 'carrier_destroyed'], true)) {
            $manny->currentTask = null; $manny->taskStartedAt = $manny->taskEndsAt = null;
            $this->mannies->setForgotten($manny, true);
        } else {
            $manny->currentTask = Manny::TASK_RETURNING;
            $manny->taskStartedAt = $now;
            $seconds = min(max(0, $elapsed), (int) ($this->config['manny']['actions']['miningTravelSeconds'] ?? 900));
            $manny->taskEndsAt = (new \DateTimeImmutable($now))->modify('+' . $seconds . ' seconds')->format('c');
        }
        $manny->taskPayload = $payload;
        $this->mannies->save($manny);
    }

    /** Until delivery a Reliquary is reserved at source. Release that reservation if the carrier is destroyed. */
    private function lostCargo(array $cargo, array $items): array
    {
        $types = array_column($items, 'type', 'id');
        return [
            'resources' => array_map(static fn(int $units): float => $units / 10000, $cargo['resources']),
            'itemIds' => array_values(array_filter($cargo['itemIds'], static fn(string $id) => $types[$id] !== ProbeItem::TYPE_RELIQUARY)),
        ];
    }

    public function interruptProbe(int $probeId,string $now,string $reason='carrier_departure'):void { $this->interrupt('probe',$probeId,$now,$reason); }
    public function interruptManny(int $mannyId,string $now):void { $this->interrupt('manny',$mannyId,$now,'manny_destroyed'); }
    public function interruptExternal(string $id,string $now):void { $this->interrupt('object',$id,$now,'target_moved'); }
    private function interrupt(string $root,int|string $id,string $now,string $reason):void
    {
        foreach($this->transfers->activeMannyPublicIds($root,$id) as $uid){$this->complete($uid,$now,$reason);}
    }

    public function inventory(NeumannProbe $probe,string $id,int $limit=100,?string $cursor=null):array
    {
        if (str_starts_with($id, 'probe-')) {
            return ($this->probeLootingStorage ?? throw new \LogicException('Probe storage service required.'))->inventory($probe, $id, $limit, $cursor);
        }
        return $this->transaction->run(function()use($probe,$id,$limit,$cursor):array{
            $this->locks->lock('probe',$probe->id);
            $probe=$this->probes->findById($probe->id) ?? throw new MannyActionException(404,'not_found','Probe not found.');
            $external=$this->external($probe,$id,false);$row=$external['row'];
            if($external['kind']==='depot'){$page=$this->depots->inventory($row,$limit,$cursor);unset($page['depotId']);return ['objectId'=>$id]+$page;}
            if($limit<1||$limit>500){throw new MannyActionException(400,'bad_request','Invalid page size.');}
            $after=0;
            if($cursor!==null){
                try{$data=json_decode(base64_decode($cursor,true)?:'',true,16,JSON_THROW_ON_ERROR);}catch(\JsonException){throw new MannyActionException(400,'bad_request','Invalid cursor.');}
                if(!is_array($data)||array_keys($data)!==['storage','version','after']||$data['storage']!==$id||!is_int($data['version'])||!is_int($data['after'])||$data['after']<0){throw new MannyActionException(400,'bad_request','Invalid cursor.');}
                if($data['version']!==(int)$row['storage_version']){throw new MannyActionException(409,'inventory_changed','Inventory changed; restart pagination.');}$after=$data['after'];
            }
            $inventory=$this->detachedContainers->inventoryRows($id,$after,$limit);$items=$inventory['items'];
            return ['objectId'=>$id,'resources'=>array_map(static fn(array $r):array=>['type'=>$r['resource_type'],'amount'=>(float)$r['amount'],'reservedAmount'=>(float)$r['reserved_amount'],'availableAmount'=>round((float)$r['amount']-(float)$r['reserved_amount'],4)],$inventory['resources']),
                'items'=>array_map(static fn(array $r):array=>['id'=>$r['uid'],'type'=>$r['type'],'name'=>$r['name'],'containerSpace'=>(float)$r['container_space'],'available'=>$r['reserved_transfer_id']===null,'metadata'=>ItemMetadataColumns::metadata($r) ?: new \stdClass()],$items),
                'nextCursor'=>$inventory['more']?base64_encode(json_encode(['storage'=>$id,'version'=>(int)$row['storage_version'],'after'=>(int)end($items)['id']],JSON_THROW_ON_ERROR)):null];
        });
    }
}
