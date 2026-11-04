<?php

declare(strict_types=1);

namespace VonNeumannGame\Repository;

use PDO;
use PDOException;
use VonNeumannGame\Database\StorageTransaction;
use VonNeumannGame\Config\Config;
use VonNeumannGame\Domain\NeumannProbe;
use VonNeumannGame\Domain\StorageContainer;

final class StorageContainerRepository
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly array $config = [],
    ) {}

    public function lockForMannyPlacement(int $probeId): void
    {
        if (!$this->pdo->inTransaction()) { throw new \LogicException('Placement requires a transaction.'); }
        $statement = $this->pdo->prepare('SELECT id FROM storage_containers WHERE probe_id = ? ORDER BY id' . ($this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : ''));
        $statement->execute([$probeId]);
        $statement->fetchAll();
    }

    public function withPlacementLock(int $probeId, callable $operation): mixed
    {
        return (new StorageTransaction($this->pdo, maxAttempts: 1, readCommitted: true))->run(function () use ($probeId, $operation): mixed {
            (new ProbeOperationRepository($this->pdo))->protect([$probeId]);
            $this->lockForMannyPlacement($probeId);
            return $operation();
        });
    }

    public function lockReservedOutput(int $probeId, int $containerId): void
    {
        $root = (new Storage\StorageLockRepository($this->pdo))->lock('container', $containerId);
        if ($root === null || (int) $root['probe_id'] !== $probeId) {
            throw new \VonNeumannGame\Service\MannyActionException(422, 'invalid_cargo_reservation', 'The reserved storage container is unavailable.');
        }
    }

    public function ensureCoreContainer(NeumannProbe $probe): StorageContainer
    {
        $existing = $this->findByUidForProbe($probe->id, StorageContainer::CORE_UID);
        if ($existing !== null) {
            return $existing;
        }

        return $this->create($probe->id, StorageContainer::CORE_UID, StorageContainer::KIND_PROBE, 'Sonde', 0, $this->coreCapacity());
    }

    public function ensureContainerForItem(int $probeId, string $itemUid): StorageContainer
    {
        $containerUid = self::uidForItem($itemUid);
        $existing = $this->findByUidForProbe($probeId, $containerUid);
        if ($existing !== null) {
            return $existing;
        }

        $number = $this->nextContainerNumber($probeId);

        return $this->create(
            $probeId,
            $containerUid,
            StorageContainer::KIND_CONTAINER,
            'Container ' . $number,
            $number,
            $this->additionalContainerCapacity(),
        );
    }

    /**
     * @return array<StorageContainer>
     */
    public function findByProbeId(int $probeId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM storage_containers WHERE probe_id = :probe_id ORDER BY sort_order ASC, id ASC');
        $stmt->execute(['probe_id' => $probeId]);

        return array_map(fn(array $row): StorageContainer => $this->hydrate($row), $stmt->fetchAll());
    }

    public function findByUidForProbe(int $probeId, string $uid): ?StorageContainer
    {
        $stmt = $this->pdo->prepare('SELECT * FROM storage_containers WHERE probe_id = :probe_id AND uid = :uid');
        $stmt->execute(['probe_id' => $probeId, 'uid' => $uid]);
        $row = $stmt->fetch();

        return $row ? $this->hydrate($row) : null;
    }

    public function findByDatabaseIdForProbe(int $probeId, int $id): ?StorageContainer
    {
        $stmt = $this->pdo->prepare('SELECT * FROM storage_containers WHERE probe_id = :probe_id AND id = :id');
        $stmt->execute(['probe_id' => $probeId, 'id' => $id]);
        $row = $stmt->fetch();

        return $row ? $this->hydrate($row) : null;
    }

    /**
     * @return array<string, float>
     */
    public function resourceAmounts(int $containerId, bool $availableOnly = false): array
    {
        $amountColumn = $availableOnly ? 'ROUND(amount-reserved_amount,4)' : 'amount';
        $stmt = $this->pdo->prepare('SELECT resource_type, ' . $amountColumn . ' AS amount FROM storage_container_resources WHERE container_id = :container_id');
        $stmt->execute(['container_id' => $containerId]);
        $amounts = [];
        foreach ($stmt->fetchAll() as $row) {
            $amounts[(string) $row['resource_type']] = round(max(0.0, (float) $row['amount']), 4);
        }

        return $amounts;
    }

    /**
     * @return array<int, array<string, float>>
     */
    public function resourceAmountsByContainer(int $probeId, bool $availableOnly = false): array
    {
        $amountColumn = $availableOnly ? 'ROUND(r.amount-r.reserved_amount,4)' : 'r.amount';
        $stmt = $this->pdo->prepare(
            'SELECT c.id AS container_id, r.resource_type, ' . $amountColumn . ' AS amount
             FROM storage_containers c
             LEFT JOIN storage_container_resources r ON r.container_id = c.id
             WHERE c.probe_id = :probe_id'
        );
        $stmt->execute(['probe_id' => $probeId]);
        $amounts = [];
        foreach ($stmt->fetchAll() as $row) {
            $containerId = (int) $row['container_id'];
            $amounts[$containerId] ??= [];
            if ($row['resource_type'] === null) {
                continue;
            }
            $amounts[$containerId][(string) $row['resource_type']] = round(max(0.0, (float) $row['amount']), 4);
        }

        return $amounts;
    }

    public function setResourceAmount(int $containerId, string $resourceType, float $amount): void
    {
        (new StorageTransaction($this->pdo))->run(function () use ($containerId, $resourceType, $amount): void {
            (new \VonNeumannGame\Repository\Storage\StorageLockRepository($this->pdo))->lock('container', $containerId);
            $guard = $this->pdo->prepare('SELECT reserved_amount FROM storage_container_resources WHERE container_id=? AND resource_type=?');
            $guard->execute([$containerId,$resourceType]);
            if ((float)$guard->fetchColumn() > round($amount,4)) { throw new \VonNeumannGame\Service\MannyActionException(409,'storage_reserved','This resource is reserved for a transfer.'); }
            $this->pdo->prepare('UPDATE storage_containers SET storage_version=storage_version+1 WHERE id=?')->execute([$containerId]);

            $amount = round(max(0.0, $amount), 4);
            if ($amount <= 0.0) {
                $stmt = $this->pdo->prepare('DELETE FROM storage_container_resources WHERE container_id = :container_id AND resource_type = :resource_type');
                $stmt->execute(['container_id' => $containerId, 'resource_type' => $resourceType]);
                return;
            }

            $now = gmdate('c');
            $exists = $this->pdo->prepare(
                'SELECT COUNT(*) FROM storage_container_resources WHERE container_id = :container_id AND resource_type = :resource_type'
            );
            $exists->execute(['container_id' => $containerId, 'resource_type' => $resourceType]);
            if ((int) $exists->fetchColumn() > 0) {
                $stmt = $this->pdo->prepare(
                    'UPDATE storage_container_resources
                     SET amount = :amount, updated_at = :updated_at
                     WHERE container_id = :container_id AND resource_type = :resource_type'
                );
            } else {
                $stmt = $this->pdo->prepare(
                    'INSERT INTO storage_container_resources (container_id, resource_type, amount, updated_at)
                     VALUES (:container_id, :resource_type, :amount, :updated_at)'
                );
            }
            $stmt->execute([
                'container_id' => $containerId,
                'resource_type' => $resourceType,
                'amount' => $amount,
                'updated_at' => $now,
            ]);
        });
    }

    public function incrementResourceAmount(int $containerId, string $resourceType, float $amount): void
    {
        $amount = round(max(0.0, $amount), 4);
        if ($amount <= 0.0) {
            return;
        }

        (new StorageTransaction($this->pdo))->run(function () use ($containerId, $resourceType, $amount): void {
            (new \VonNeumannGame\Repository\Storage\StorageLockRepository($this->pdo))->lock('container', $containerId);
            $this->pdo->prepare('UPDATE storage_containers SET storage_version=storage_version+1 WHERE id=?')->execute([$containerId]);
            $now = gmdate('c');
            $stmt = $this->pdo->prepare(
                'UPDATE storage_container_resources
                 SET amount = ROUND(amount + :amount, 4), updated_at = :updated_at
                 WHERE container_id = :container_id AND resource_type = :resource_type'
            );
            $stmt->execute([
                'container_id' => $containerId,
                'resource_type' => $resourceType,
                'amount' => $amount,
                'updated_at' => $now,
            ]);
            if ($stmt->rowCount() > 0) {
                return;
            }

            try {
                $insert = $this->pdo->prepare(
                    'INSERT INTO storage_container_resources (container_id, resource_type, amount, updated_at)
                     VALUES (:container_id, :resource_type, :amount, :updated_at)'
                );
                $insert->execute([
                    'container_id' => $containerId,
                    'resource_type' => $resourceType,
                    'amount' => $amount,
                    'updated_at' => $now,
                ]);
            } catch (PDOException $e) {
                $stmt->execute([
                    'container_id' => $containerId,
                    'resource_type' => $resourceType,
                    'amount' => $amount,
                    'updated_at' => $now,
                ]);
            }
        });
    }

    /**
     * Loads the ordered stock once, computes the allocation in memory, then applies one
     * conditional resource update. The whole allocation rolls back if any row changed.
     */
    public function consumeAvailableResource(int $probeId, string $resourceType, float $amount, ?int $onlyContainerId = null): float
    {
        $amount = round(max(0.0, $amount), 4);
        if ($amount <= 0.0) { return 0.0; }
        return (new StorageTransaction($this->pdo))->run(function () use ($probeId, $resourceType, $amount, $onlyContainerId): float {
            $mysql = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
            $sql = 'SELECT c.id AS container_id,ROUND(r.amount-r.reserved_amount,4) AS available
                FROM storage_containers c JOIN storage_container_resources r ON r.container_id=c.id
                WHERE c.probe_id=? AND r.resource_type=?' . ($onlyContainerId === null ? '' : ' AND c.id=?') .
                ' ORDER BY c.sort_order,c.id' . ($mysql ? ' FOR UPDATE' : '');
            $query = $this->pdo->prepare($sql);
            $query->execute([$probeId, $resourceType, ...($onlyContainerId === null ? [] : [$onlyContainerId])]);
            $remaining = $amount;
            $debits = [];
            foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $available = round(max(0.0, (float) $row['available']), 4);
                $taken = round(min($available, $remaining), 4);
                if ($taken > 0.0) { $debits[(int) $row['container_id']] = $taken; }
                $remaining = round($remaining - $taken, 4);
                if ($remaining <= 0.00001) { break; }
            }
            if ($debits === []) { return 0.0; }

            $this->applyResourceDebits($resourceType, $debits);
            return round($amount - max(0.0, $remaining), 4);
        });
    }

    /** Apply an allocation computed under container locks, retaining conditional stock guards.
     * @param array<int,float> $debits
     */
    public function applyResourceDebits(string $resourceType, array $debits): void
    {
        if (!$this->pdo->inTransaction()) { throw new \LogicException('Resource debits require a transaction.'); }
        foreach (array_chunk($debits, 200, true) as $chunk) {
            $case = []; $guards = []; $parameters = [];
            foreach ($chunk as $containerId => $taken) {
                $case[] = 'WHEN ? THEN CAST(? AS DECIMAL(20,4))';
                array_push($parameters, $containerId, $taken);
            }
            $parameters[] = gmdate('c');
            $parameters[] = $resourceType;
            foreach ($chunk as $containerId => $taken) {
                $guards[] = '(container_id=? AND ROUND(amount-reserved_amount,4)>=CAST(? AS DECIMAL(20,4)))';
                array_push($parameters, $containerId, $taken);
            }
            $update = $this->pdo->prepare('UPDATE storage_container_resources SET amount=ROUND(amount-(CASE container_id ' . implode(' ', $case) . ' ELSE 0 END),4),updated_at=? WHERE resource_type=? AND (' . implode(' OR ', $guards) . ')');
            $update->execute($parameters);
            if ($update->rowCount() !== count($chunk)) { throw new \VonNeumannGame\Service\MannyActionException(409, 'storage_reserved', 'Resource stock changed concurrently.'); }

            $ids = array_keys($chunk);
            $marks = implode(',', array_fill(0, count($ids), '?'));
            $this->pdo->prepare("UPDATE storage_containers SET storage_version=storage_version+1 WHERE id IN ($marks)")->execute($ids);
            $this->pdo->prepare("DELETE FROM storage_container_resources WHERE resource_type=? AND amount<=0 AND reserved_amount<=0 AND container_id IN ($marks)")->execute([$resourceType, ...$ids]);
        }
    }

    public function delete(StorageContainer $container): void
    {
        $this->assertNoStorageTransfer($container->id);
        $resources = $this->pdo->prepare('DELETE FROM storage_container_resources WHERE container_id = :container_id');
        $resources->execute(['container_id' => $container->id]);

        $stmt = $this->pdo->prepare('DELETE FROM storage_containers WHERE id = :id');
        $stmt->execute(['id' => $container->id]);
    }

    public function clearResourcesForProbe(int $probeId): void
    {
        $stmt = $this->pdo->prepare(
            'DELETE FROM storage_container_resources
             WHERE container_id IN (SELECT id FROM storage_containers WHERE probe_id = :probe_id)'
        );
        $stmt->execute(['probe_id' => $probeId]);
    }

    public function assertNoStorageTransfer(int $containerId): void
    {
        $query=$this->pdo->prepare("SELECT 1 FROM sector_storage_transfers WHERE (container_id=? OR (external_storage_kind='container' AND external_storage_id=?)) AND status='queued' AND reservations_released_at IS NULL LIMIT 1");
        $query->execute([$containerId, (string) $containerId]);
        if ($query->fetchColumn() !== false) { throw new \VonNeumannGame\Service\MannyActionException(409,'storage_reserved','This container participates in an active transfer.'); }
    }

    public function transferCapacityReservations(int $probeId): array
    {
        $query=$this->pdo->prepare("SELECT c.id,COALESCE(SUM(r.amount),0) AS amount FROM storage_containers c JOIN sector_storage_capacity_reservations r ON r.inventory_kind='container' AND r.inventory_id=CAST(c.id AS CHAR) WHERE c.probe_id=? GROUP BY c.id");
        $query->execute([$probeId]);
        return $query->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    public function updateRules(StorageContainer $container, array $priority, array $exclusion, array $strictExclusion): StorageContainer
    {
        $stmt = $this->pdo->prepare(
            'UPDATE storage_containers
             SET priority_filter_json = :priority, exclusion_filter_json = :exclusion, strict_exclusion_filter_json = :strict_exclusion, updated_at = :updated_at
             WHERE id = :id'
        );
        $stmt->execute([
            'id' => $container->id,
            'priority' => json_encode(array_values($priority), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'exclusion' => json_encode(array_values($exclusion), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'strict_exclusion' => json_encode(array_values($strictExclusion), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'updated_at' => gmdate('c'),
        ]);

        return $this->findByUidForProbe($container->probeId, $container->uid) ?? $container;
    }

    public function rename(StorageContainer $container, string $label): StorageContainer
    {
        $stmt = $this->pdo->prepare(
            'UPDATE storage_containers
             SET label = :label, updated_at = :updated_at
             WHERE id = :id'
        );
        $stmt->execute([
            'id' => $container->id,
            'label' => $label,
            'updated_at' => gmdate('c'),
        ]);

        return $this->findByUidForProbe($container->probeId, $container->uid) ?? $container;
    }

    /**
     * @param array<string> $priority
     * @param array<string> $exclusion
     * @param array<string> $strictExclusion
     */
    public function createDetachedRestoredContainer(
        int $probeId,
        string $uid,
        string $label,
        int $sortOrder,
        float $capacity,
        array $priority,
        array $exclusion,
        array $strictExclusion,
    ): StorageContainer {
        return $this->create(
            $probeId,
            $uid,
            StorageContainer::KIND_CONTAINER,
            $label,
            max(1, $sortOrder),
            round(max(0.0, $capacity), 4),
            $priority,
            $exclusion,
            $strictExclusion,
        );
    }

    private function create(int $probeId, string $uid, string $kind, string $label, int $sortOrder, float $capacity, array $priority = [], array $exclusion = [], array $strictExclusion = []): StorageContainer
    {
        $now = gmdate('c');
        $stmt = $this->pdo->prepare(
            'INSERT INTO storage_containers
             (uid, probe_id, kind, label, sort_order, capacity, priority_filter_json, exclusion_filter_json, strict_exclusion_filter_json, created_at, updated_at)
             VALUES (:uid, :probe_id, :kind, :label, :sort_order, :capacity, :priority, :exclusion, :strict_exclusion, :created_at, :updated_at)'
        );
        $stmt->execute([
            'uid' => $uid,
            'probe_id' => $probeId,
            'kind' => $kind,
            'label' => $label,
            'sort_order' => $sortOrder,
            'capacity' => $capacity,
            'priority' => json_encode(array_values($priority), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'exclusion' => json_encode(array_values($exclusion), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'strict_exclusion' => json_encode(array_values($strictExclusion), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $this->findByUidForProbe($probeId, $uid) ?? throw new \RuntimeException('Storage container creation failed.');
    }

    private function nextContainerNumber(int $probeId): int
    {
        $stmt = $this->pdo->prepare('SELECT COALESCE(MAX(sort_order), 0) + 1 FROM storage_containers WHERE probe_id = :probe_id');
        $stmt->execute(['probe_id' => $probeId]);

        return max(1, (int) $stmt->fetchColumn());
    }

    public static function uidForItem(string $itemUid): string
    {
        return 'container-' . $itemUid;
    }

    private function coreCapacity(): float
    {
        return max(0.0, Config::float($this->config, 'probe.coreContainerCapacity', 1.0));
    }

    private function additionalContainerCapacity(): float
    {
        return max(0.0, Config::float($this->config, 'probe.additionalContainerCapacity', 1.0));
    }

    private function hydrate(array $row): StorageContainer
    {
        return new StorageContainer(
            (int) $row['id'],
            (string) $row['uid'],
            (int) $row['probe_id'],
            (string) $row['kind'],
            (string) $row['label'],
            (int) $row['sort_order'],
            (float) $row['capacity'],
            $this->stringList($row['priority_filter_json'] ?? '[]'),
            $this->stringList($row['exclusion_filter_json'] ?? '[]'),
            $this->stringList($row['strict_exclusion_filter_json'] ?? '[]'),
            (string) $row['created_at'],
            (string) $row['updated_at'],
        );
    }

    /**
     * @return array<string>
     */
    private function stringList(mixed $json): array
    {
        $data = json_decode((string) $json, true);
        if (!is_array($data)) {
            return [];
        }

        return array_values(array_unique(array_filter(array_map(
            static fn(mixed $value): string => strtolower(trim((string) $value)),
            $data,
        ))));
    }
}
