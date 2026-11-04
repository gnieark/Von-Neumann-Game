<?php

declare(strict_types=1);

namespace VonNeumannGame\Repository\Storage;

use PDO;

final class SectorStorageTransferRepository
{
    public function __construct(private readonly PDO $pdo) {}

    public function createOthers(string $publicId, int $playerId, array $actor, array $ship, array $action, int $depotId, string $direction, array $plan, array $resources, array $items, string $startedAt, string $endsAt): int
    {
        $query = $this->pdo->prepare("INSERT INTO sector_storage_transfers(public_id,player_id,actor_kind,actor_public_id,others_ship_id,others_action_id,external_storage_kind,external_storage_id,direction,status,manifest_json,resources_json,items_json,started_at,ends_at,updated_at) VALUES(?,?,?,?,?,?,'depot',?,?,'queued',?,?,?,?,?,?)");
        $query->execute([$publicId, $playerId, $action['actor_kind'], $actor['public_id'], $ship['id'], $action['id'], (string) $depotId, $direction,
            json_encode($plan, JSON_THROW_ON_ERROR), json_encode($resources, JSON_THROW_ON_ERROR), json_encode($items, JSON_THROW_ON_ERROR), $startedAt, $endsAt, $startedAt]);
        return (int) $this->pdo->lastInsertId();
    }

    public function updateManifest(int $id, array $plan, string $now): void
    {
        $query = $this->pdo->prepare("UPDATE sector_storage_transfers SET manifest_json=?,version=version+1,updated_at=? WHERE id=? AND status='queued'");
        $query->execute([json_encode($plan, JSON_THROW_ON_ERROR), $now, $id]);
        if ($query->rowCount() !== 1) { throw new \RuntimeException('Transfer manifest update invariant violated.'); }
    }

    public function createManny(string $publicId, int $playerId, string $mannyUid, int $probeId, int $mannyId, string $externalKind, int|string $externalId, string $objectId, ?int $containerId, ?string $containerUid, string $direction, array $plan, array $resources, array $items, string $startedAt, string $endsAt): int
    {
        $query = $this->pdo->prepare("INSERT INTO sector_storage_transfers(public_id,player_id,actor_kind,actor_public_id,probe_id,manny_id,external_storage_kind,external_storage_id,object_public_id,container_id,container_public_id,direction,status,manifest_json,resources_json,items_json,started_at,ends_at,updated_at) VALUES(?,?,'manny',?,?,?,?,?,?,?,?,?,'queued',?,?,?,?,?,?)");
        $query->execute([$publicId, $playerId, $mannyUid, $probeId, $mannyId, $externalKind, (string) $externalId, $objectId, $containerId, $containerUid, $direction,
            json_encode($plan, JSON_THROW_ON_ERROR), json_encode($resources, JSON_THROW_ON_ERROR), json_encode($items, JSON_THROW_ON_ERROR), $startedAt, $endsAt, $startedAt]);
        return (int) $this->pdo->lastInsertId();
    }

    public function findByActionId(int $actionId): ?array
    {
        $query = $this->pdo->prepare('SELECT * FROM sector_storage_transfers WHERE others_action_id=?');
        $query->execute([$actionId]);
        return $query->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function findByPublicId(string $publicId): ?array
    {
        $query = $this->pdo->prepare('SELECT * FROM sector_storage_transfers WHERE public_id=?');
        $query->execute([$publicId]);
        return $query->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function findMannyForProbe(string $publicId, int $probeId, int $playerId): ?array
    {
        $query = $this->pdo->prepare("SELECT * FROM sector_storage_transfers WHERE public_id=? AND probe_id=? AND player_id=? AND actor_kind='manny'");
        $query->execute([$publicId, $probeId, $playerId]);
        return $query->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function actorId(string $publicId): ?int
    {
        $query = $this->pdo->prepare('SELECT id FROM others_auxiliaries WHERE public_id=?');
        $query->execute([$publicId]);
        $id = $query->fetchColumn();
        return $id === false ? null : (int) $id;
    }

    public function finish(int $id, string $status, array $result, string $now, ?array $error = null): void
    {
        $query = $this->pdo->prepare("UPDATE sector_storage_transfers SET status=?,version=version+1,result_json=?,error_json=?,updated_at=? WHERE id=? AND status='queued'");
        $query->execute([$status, json_encode($result, JSON_THROW_ON_ERROR), $error === null ? null : json_encode($error, JSON_THROW_ON_ERROR), $now, $id]);
        if ($query->rowCount() !== 1) { throw new \RuntimeException('Transfer terminal transition invariant violated.'); }
    }

    /** Called in the acceptance transaction after creating a container-source transfer. */
    public function recordProbeSource(int $id, int $probeId, int $playerId, string $activityAt): void
    {
        $this->requireTransaction();
        $query = $this->pdo->prepare("UPDATE sector_storage_transfers SET source_probe_id=?,source_player_id=?,source_activity_at=? WHERE id=? AND status='queued' AND external_storage_kind='container' AND direction='from_storage' AND source_probe_id IS NULL AND source_player_id IS NULL AND source_activity_at IS NULL");
        $query->execute([$probeId, $playerId, $activityAt, $id]);
        if ($query->rowCount() !== 1) { throw new \RuntimeException('Transfer source registration invariant violated.'); }
    }

    /** Candidate cleanup is bounded; each row must still be conditionally invalidated. */
    public function pendingForSourcePlayer(int $playerId, int $limit = 100): array
    {
        $limit = max(1, min(100, $limit));
        $query = $this->pdo->prepare("SELECT * FROM sector_storage_transfers WHERE source_player_id=? AND status='queued' AND reservations_released_at IS NULL ORDER BY id LIMIT $limit");
        $query->execute([$playerId]);
        return $query->fetchAll(PDO::FETCH_ASSOC);
    }

    public function invalidateQueued(int $id, string $reason, string $now): bool
    {
        $this->requireTransaction();
        $query = $this->pdo->prepare("UPDATE sector_storage_transfers SET invalidated_at=?,invalidation_reason=?,version=version+1,updated_at=? WHERE id=? AND status='queued' AND invalidated_at IS NULL");
        $query->execute([$now, $reason, $now, $id]);
        return $query->rowCount() === 1;
    }

    /** Invoke release inside the same transaction; an exception must roll back the marker too. */
    public function releaseInvalidatedOnce(int $id, string $now, callable $release): bool
    {
        $this->requireTransaction();
        $query = $this->pdo->prepare("UPDATE sector_storage_transfers SET reservations_released_at=?,version=version+1,updated_at=? WHERE id=? AND status='queued' AND invalidated_at IS NOT NULL AND reservations_released_at IS NULL");
        $query->execute([$now, $now, $id]);
        if ($query->rowCount() !== 1) { return false; }
        $release();
        return true;
    }

    /** Only old activity generations; a fresh inspection/transfer must not starve cleanup. */
    public function staleForSourcePlayer(int $playerId, ?string $activityAt, int $limit = 100): array
    {
        $limit = max(1, min(100, $limit));
        $query = $this->pdo->prepare("SELECT * FROM sector_storage_transfers WHERE source_player_id=? AND status='queued'
            AND reservations_released_at IS NULL AND (source_activity_at<>? OR ? IS NULL) ORDER BY id LIMIT $limit");
        $query->execute([$playerId, $activityAt, $activityAt]);
        return $query->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Missing inventories have no stock to restore. Purge claims without recreating them. */
    public function releaseMissingContainer(int $transferId, int $containerId): void
    {
        $this->requireTransaction();
        foreach (['resource_reservations', 'item_claims', 'capacity_reservations'] as $suffix) {
            $this->pdo->prepare("DELETE FROM sector_storage_$suffix WHERE transfer_id=? AND inventory_kind='container' AND inventory_id=?")
                ->execute([$transferId, (string) $containerId]);
        }
    }

    public function forgetMissingResourceClaims(int $transferId, int $containerId): void
    {
        $this->requireTransaction();
        $this->pdo->prepare("DELETE FROM sector_storage_resource_reservations WHERE transfer_id=? AND inventory_kind='container' AND inventory_id=?
            AND NOT EXISTS (SELECT 1 FROM storage_container_resources s WHERE s.container_id=? AND s.resource_type=sector_storage_resource_reservations.resource_type)")
            ->execute([$transferId, (string) $containerId, $containerId]);
    }

    /** Cleanup cannot restore stock removed with an inventory. Never recreate it. */
    public function forgetMissingInventoryResourceClaims(int $transferId, string $kind, int|string $id): void
    {
        $this->requireTransaction();
        [$table, $owner] = match ($kind) {
            'depot' => ['germination_depot_resources', 'depot_id'],
            'detached' => ['detached_storage_container_resources', 'container_object_id'],
            default => throw new \InvalidArgumentException('Unsupported Manny source.'),
        };
        $this->pdo->prepare("DELETE FROM sector_storage_resource_reservations WHERE transfer_id=? AND inventory_kind=? AND inventory_id=?
            AND NOT EXISTS (SELECT 1 FROM $table s WHERE s.$owner=? AND s.resource_type=sector_storage_resource_reservations.resource_type)")
            ->execute([$transferId, $kind, (string) $id, $id]);
    }

    public function probeCapacityIsReserved(array $transfer, float $space): bool
    {
        $query = $this->pdo->prepare("SELECT amount FROM sector_storage_capacity_reservations WHERE transfer_id=?
            AND inventory_kind='container' AND inventory_id=? AND amount>=?");
        $query->execute([$transfer['id'], (string) $transfer['container_id'], $space]);
        return $query->fetchColumn() !== false;
    }

    /** Stock checks under the existing container locks, independent of eligibility. */
    public function probeCargoIsReserved(array $transfer, array $resources, array $items): bool
    {
        foreach ($resources as $type => $amount) {
            $query = $this->pdo->prepare("SELECT r.amount FROM sector_storage_resource_reservations r
                JOIN storage_container_resources s ON s.container_id=CAST(r.inventory_id AS SIGNED) AND s.resource_type=r.resource_type
                WHERE r.transfer_id=? AND r.inventory_kind='container' AND r.inventory_id=? AND r.resource_type=?
                AND r.amount>=? AND s.reserved_amount>=? AND s.amount>=?");
            $query->execute([$transfer['id'], $transfer['external_storage_id'], $type, $amount, $amount, $amount]);
            if ($query->fetchColumn() === false) { return false; }
        }
        foreach ($items as $item) {
            $query = $this->pdo->prepare("SELECT id FROM probe_items WHERE uid=? AND probe_id=? AND storage_container_id=?
                AND reserved_transfer_id=? AND type=? AND type NOT IN ('manny','additional_container')");
            $query->execute([$item['id'], $transfer['source_probe_id'], $transfer['external_storage_id'], $transfer['id'], $item['type']]);
            if ($query->fetchColumn() === false) { return false; }
        }
        return true;
    }

    private function requireTransaction(): void
    {
        if (!$this->pdo->inTransaction()) { throw new \LogicException('Transfer invalidation requires an owning transaction.'); }
    }

    /** A manual interruption cannot deliver work whose worker left a cleanup obligation. */
    public function recoveryRequired(array $transfer): bool
    {
        if ($transfer['manny_id'] === null) { return false; }
        $query = $this->pdo->prepare("SELECT 1 FROM manny_task_recoveries r
            JOIN scheduled_events se ON se.id=r.event_id JOIN mannies m ON m.task_scheduled_event_id=se.id
            WHERE m.id=? AND r.transfer_public_id=? AND (r.state='cleanup' OR se.status<>'running')");
        $query->execute([$transfer['manny_id'], $transfer['public_id']]);
        return $query->fetchColumn() !== false;
    }

    public function activeMannyPublicIds(string $root, int|string $id): array
    {
        $column = match ($root) {
            'probe' => 'probe_id', 'manny' => 'manny_id', 'object' => 'object_public_id',
            default => throw new \InvalidArgumentException('Unknown transfer root.'),
        };
        $query = $this->pdo->prepare("SELECT public_id FROM sector_storage_transfers WHERE $column=? AND actor_kind='manny' AND status='queued' ORDER BY id");
        $query->execute([$id]);
        return $query->fetchAll(PDO::FETCH_COLUMN);
    }
}
