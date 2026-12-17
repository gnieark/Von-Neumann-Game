<?php

declare(strict_types=1);

namespace VonNeumannGame\Repository;

use PDO;
use VonNeumannGame\Domain\ProbeItem;

final class ProbeItemRepository
{
    public function __construct(private readonly PDO $pdo) {}

    public function reliquaries(): ReliquaryRepository
    {
        return new ReliquaryRepository($this->pdo);
    }

    /** @return list<ProbeItem> */
    public function reliquariesForProbe(int $probeId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM probe_items WHERE probe_id=? AND type=? ORDER BY uid');
        $stmt->execute([$probeId, ProbeItem::TYPE_RELIQUARY]);
        return array_map($this->hydrate(...), $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    public function create(int $probeId, string $type, string $name, float $containerSpace, array $metadata = [], ?int $storageContainerId = null, ?string $uid = null): ProbeItem
    {
        if ($type === ProbeItem::TYPE_BIOLOGICAL_ARCHIVE) { \VonNeumannGame\Domain\BiologicalArchive::origin($metadata); }
        return (new \VonNeumannGame\Database\StorageTransaction($this->pdo))->run(function () use ($probeId, $type, $name, $containerSpace, $metadata, $storageContainerId, $uid): ProbeItem {
            $this->lockContainers([$storageContainerId]);
            $now = gmdate('c');
            $uid ??= $this->uniqueUid();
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

        return array_map(fn(array $row): ProbeItem => $this->hydrate($row), $stmt->fetchAll());
    }

    public function findConsumableByProbeId(int $probeId): array
    {
        $query=$this->pdo->prepare('SELECT * FROM probe_items WHERE probe_id=? AND reserved_transfer_id IS NULL AND (fabricator IS NULL OR fabricator<>\'others\') ORDER BY created_at,id');
        $query->execute([$probeId]);
        return array_map(fn(array $row): ProbeItem=>$this->hydrate($row),$query->fetchAll());
    }

    public function assertUnreserved(ProbeItem $item): void
    {
        $query=$this->pdo->prepare('SELECT reserved_transfer_id FROM probe_items WHERE id=?');
        $query->execute([$item->id]);
        $reservation=$query->fetchColumn();
        if ($reservation !== false && $reservation !== null) { throw new \VonNeumannGame\Service\MannyActionException(409,'storage_reserved','This item is reserved for a transfer.'); }
    }

    public function findByUidForProbe(int $probeId, string $uid): ?ProbeItem
    {
        $stmt = $this->pdo->prepare('SELECT * FROM probe_items WHERE probe_id = :probe_id AND uid = :uid');
        $stmt->execute(['probe_id' => $probeId, 'uid' => $uid]);
        $row = $stmt->fetch();

        return $row ? $this->hydrate($row) : null;
    }

    public function existsRestoredDetachedContainerSource(int $probeId, string $sourceContainerUid): bool
    {
        $stmt = $this->pdo->prepare(
            'SELECT 1 FROM probe_items
             WHERE probe_id = :probe_id
               AND restored_detached_container_source_uid = :source_uid
             LIMIT 1'
        );
        $stmt->execute(['probe_id' => $probeId, 'source_uid' => $sourceContainerUid]);
        return $stmt->fetchColumn() !== false;
    }

    public function delete(ProbeItem $item, string $reliquaryLocation = 'detached'): void
    {
        (new \VonNeumannGame\Database\StorageTransaction($this->pdo))->run(function () use ($item, $reliquaryLocation): void {
            $this->lockContainers([$item->storageContainerId]);
            $this->assertUnreserved($item);
            $stmt = $this->pdo->prepare('DELETE FROM probe_items WHERE id = :id');
            $stmt->execute(['id' => $item->id]);
            if ($item->type === ProbeItem::TYPE_RELIQUARY) {
                if ($stmt->rowCount() !== 1) { throw new \LogicException('Reliquary already removed.'); }
                $this->reliquaries()->recordLocation($item->uid, $reliquaryLocation);
            }
            $this->touchContainers([$item->storageContainerId]);
        });
    }

    private function lockContainers(array $ids): void
    {
        $ids = array_values(array_unique(array_filter($ids, static fn($id): bool => $id !== null)));
        sort($ids, SORT_NUMERIC);
        $locks = new \VonNeumannGame\Repository\Storage\StorageLockRepository($this->pdo);
        foreach ($ids as $id) { $locks->lock('container', $id); }
    }

    private function touchContainers(array $ids): void
    {
        $ids = array_values(array_unique(array_filter($ids, static fn($id): bool => $id !== null)));
        if ($ids === []) { return; }
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $this->pdo->prepare("UPDATE storage_containers SET storage_version=storage_version+1 WHERE id IN ($marks)")->execute($ids);
    }

    private function findById(int $id): ?ProbeItem
    {
        $stmt = $this->pdo->prepare('SELECT * FROM probe_items WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch();

        return $row ? $this->hydrate($row) : null;
    }

    private function hydrate(array $row): ProbeItem
    {
        $metadata = ItemMetadataColumns::metadata($row);

        return new ProbeItem(
            (int) $row['id'],
            (string) $row['uid'],
            (int) $row['probe_id'],
            isset($row['storage_container_id']) && $row['storage_container_id'] !== null ? (int) $row['storage_container_id'] : null,
            (string) $row['type'],
            (string) $row['name'],
            (float) $row['container_space'],
            $metadata,
            (float) ($row['capacity_bonus'] ?? 0.0),
            isset($row['restored_detached_container_source_uid']) && $row['restored_detached_container_source_uid'] !== null
                ? (string) $row['restored_detached_container_source_uid'] : null,
            (string) $row['created_at'],
            (string) $row['updated_at'],
        );
    }

    private function uniqueUid(): string
    {
        do {
            $uid = 'itm_' . bin2hex(random_bytes(12));
            $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM probe_items WHERE uid = :uid');
            $stmt->execute(['uid' => $uid]);
        } while ((int) $stmt->fetchColumn() > 0);

        return $uid;
    }
}
