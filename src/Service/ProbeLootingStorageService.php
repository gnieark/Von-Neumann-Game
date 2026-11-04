<?php

declare(strict_types=1);

namespace VonNeumannGame\Service;

use VonNeumannGame\Database\StorageTransaction;
use VonNeumannGame\Domain\NeumannProbe;
use VonNeumannGame\Repository\ProbeLootingStorageRepository;
use VonNeumannGame\Repository\Storage\StorageLockRepository;
use VonNeumannGame\Sector\SectorCoordinates;

final class ProbeLootingStorageService
{
    public function __construct(
        private readonly ProbeLootingAccessService $access,
        private readonly ProbeLootingStorageRepository $reads,
        private readonly StorageLockRepository $locks,
        private readonly StorageTransaction $transaction,
        public readonly ProbeLootingTransferService $transfers,
    ) {}

    /** Called only by the local probe sector endpoint, never shared scan serializers. */
    public function projection(NeumannProbe $observer): array
    {
        $current = $this->reads->presence([$observer->id])[$observer->id] ?? null;
        if ($current === null || (int) $current['player_id'] !== $observer->playerId) { return []; }
        $sector = new SectorCoordinates((int) $current['sector_x'], (int) $current['sector_y'], (int) $current['sector_z']);
        if (!$this->isLocal($current, $sector)) { return []; }
        $targets = [];
        $cleaned = []; $remaining = 100;
        foreach ($this->reads->knownTargets($observer->playerId, $sector) as $row) {
            if ($this->isLocal($row, $sector) && $this->access->hasCurrentInspection($row['last_game_action_at'], $row['observed_activity_at'])) {
                $targets[(int) $row['id']] = $row;
            } elseif ($row['last_game_action_at'] !== $row['observed_activity_at'] && $remaining > 0 && !isset($cleaned[$row['player_id']])) {
                $remaining -= $this->transfers->cleanPlayer((int) $row['player_id'], $remaining);
                $cleaned[$row['player_id']] = true;
            }
        }
        $result = [];
        foreach ($this->reads->containersForProbes(array_keys($targets)) as $container) {
            $target = $targets[(int) $container['probe_id']];
            $result[] = ['id' => ProbeLootingAccessService::sourceId((int) $target['id'], $container['uid']),
                'type' => 'probe_storage', 'name' => $this->publicText($target['name'], 'Sonde') . ' / ' . $this->publicText($container['label'], 'Container'),
                'summary' => 'Stockage d’une sonde inspectée.', 'inventoryAccessible' => true, 'targetable' => false, 'inspectable' => false];
        }
        return $result;
    }

    public function inventory(NeumannProbe $observer, string $objectId, int $limit = 100, ?string $cursor = null): array
    {
        if ($limit < 1 || $limit > 500) { throw new MannyActionException(400, 'bad_request', 'Taille de page invalide.'); }
        $this->transfers->cleanSource($objectId);
        return $this->transaction->run(function () use ($observer, $objectId, $limit, $cursor): array {
            $source = $this->access->requireSourceAccess($observer, $objectId);
            $row = $this->locks->lock('container', $source['container']->id);
            if ($row === null) { throw new MannyActionException(404, 'not_found', 'Stockage introuvable.'); }
            // A container lock protects the stock snapshot, never the owner's activity.
            // Revalidate after waiting for it, before reading any page of contents.
            $source = $this->access->requireSourceAccess($observer, $objectId);
            $presence = $this->reads->presence([$observer->id, $source['probe']->id]);
            $sector = $source['probe']->currentSector;
            if (!isset($presence[$observer->id], $presence[$source['probe']->id])
                || !$this->isLocal($presence[$observer->id], $sector) || !$this->isLocal($presence[$source['probe']->id], $sector)
                || $source['container']->id !== (int) $row['id']) {
                throw new MannyActionException(404, 'not_found', 'Stockage introuvable.');
            }
            $storage = $objectId . '#' . $row['id'];
            $after = 0;
            if ($cursor !== null) {
                try { $data = json_decode(base64_decode($cursor, true) ?: '', true, 16, JSON_THROW_ON_ERROR); }
                catch (\JsonException) { throw new MannyActionException(400, 'bad_request', 'Curseur invalide.'); }
                if (!is_array($data) || array_keys($data) !== ['storage','version','after'] || $data['storage'] !== $storage
                    || !is_int($data['version']) || !is_int($data['after']) || $data['after'] < 0) {
                    throw new MannyActionException(400, 'bad_request', 'Curseur invalide pour ce stockage.');
                }
                if ($data['version'] !== (int) $row['storage_version']) { throw new MannyActionException(409, 'inventory_changed', 'L’inventaire a changé. Recommencez la pagination.'); }
                $after = $data['after'];
            }
            $page = $this->reads->inventoryRows($source['probe']->id, (int) $row['id'], $after, $limit);
            $items = [];
            foreach ($page['items'] as $item) {
                // Only canonical public crafting fields, never audit JSON or provenance/run IDs.
                $metadata = [];
                foreach (['recipe'=>'recipe','craftedAt'=>'crafted_at','craftedByMannyId'=>'crafted_by_manny_id',
                    'craftedByMannyName'=>'crafted_by_manny_name','fabricator'=>'fabricator'] as $key => $column) {
                    if ($key === 'craftedAt') {
                        $date = $item[$column] !== null ? \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:sP', $item[$column]) : false;
                        if ($date !== false && $date->format('c') === $item[$column]) { $metadata[$key] = $item[$column]; }
                        continue;
                    }
                    if ($item[$column] !== null && $item[$column] !== '') { $metadata[$key] = $this->publicText((string) $item[$column], $key === 'craftedByMannyName' ? 'Manny' : ''); }
                }
                if ((float) $item['capacity_bonus'] > 0) { $metadata += ['capacityBonus'=>(float) $item['capacity_bonus'], 'capacityBonusUnit'=>'earth_container_equivalent']; }
                $items[] = ['id'=>$item['uid'], 'type'=>$item['type'], 'name'=>$this->publicText($item['name'], 'Objet'),
                    'containerSpace'=>(float) $item['container_space'], 'available'=>$item['reserved_transfer_id'] === null,
                    'metadata'=>$metadata ?: new \stdClass()];
            }
            return ['objectId'=>$objectId, 'resources'=>array_map(static fn(array $r): array => [
                'type'=>$r['resource_type'], 'amount'=>(float) $r['amount'], 'reservedAmount'=>(float) $r['reserved_amount'],
                'availableAmount'=>round((float) $r['amount']-(float) $r['reserved_amount'],4)], $page['resources']),
                'items'=>$items, 'nextCursor'=>$page['more'] ? base64_encode(json_encode([
                    'storage'=>$storage, 'version'=>(int) $row['storage_version'], 'after'=>(int) end($page['items'])['id']], JSON_THROW_ON_ERROR)) : null];
        });
    }

    private function isLocal(array $row, SectorCoordinates $sector): bool
    {
        if (in_array($row['status'], ['dead','trapped_by_black_hole'], true)) { return false; }
        $position = [(int) $row['sector_x'], (int) $row['sector_y'], (int) $row['sector_z']];
        if ($row['acceleration_ends_at'] !== null) {
            $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
            if ($now < new \DateTimeImmutable($row['acceleration_ends_at'])) { $position = [(int)$row['origin_x'],(int)$row['origin_y'],(int)$row['origin_z']]; }
            elseif ($now < new \DateTimeImmutable($row['cruise_ends_at'])) { return false; }
            elseif ($now < new \DateTimeImmutable($row['deceleration_ends_at'])) { $position = [(int)$row['target_x'],(int)$row['target_y'],(int)$row['target_z']]; }
        }
        return $position === [$sector->getX(), $sector->getY(), $sector->getZ()];
    }

    private function publicText(string $value, string $fallback): string
    {
        return preg_match('/-?\d+\s*[:;,]\s*-?\d+\s*[:;,]\s*-?\d+|-?\d+-\d+-\d+|-?\d+\s+-?\d+\s+-?\d+/', $value) ? $fallback : $value;
    }
}
