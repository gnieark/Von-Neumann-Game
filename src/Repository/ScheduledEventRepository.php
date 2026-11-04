<?php

declare(strict_types=1);

namespace VonNeumannGame\Repository;

use PDO;
use VonNeumannGame\Domain\ScheduledEvent;

final class ScheduledEventRepository
{
    public const UNSCHEDULED_RUN_AT = '9999-12-31T00:00:00+00:00';

    private readonly string $workerId;

    public function __construct(private readonly PDO $pdo, ?string $workerId = null)
    {
        $this->workerId = $workerId ?? ('worker-' . bin2hex(random_bytes(12)));
    }

    public function schedule(
        string $type,
        string $entityType,
        int $entityId,
        string $runAt,
        array $payload = [],
    ): ScheduledEvent {
        $now = gmdate('c');
        $stmt = $this->pdo->prepare(
            'INSERT INTO scheduled_events
             (type, entity_type, entity_id, run_at, status, payload_json, attempts, locked_at, locked_by, processed_at, last_error, created_at, updated_at)
             VALUES (:type, :entity_type, :entity_id, :run_at, :status, :payload_json, 0, NULL, NULL, NULL, NULL, :created_at, :updated_at)'
        );
        $stmt->execute([
            'type' => $type,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'run_at' => $runAt,
            'status' => 'pending',
            'payload_json' => json_encode($this->persistedPayload($type, $payload), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $this->findById((int) $this->pdo->lastInsertId()) ?? throw new \RuntimeException('Scheduled event creation failed.');
    }

    /**
     * @return array<ScheduledEvent>
     */
    public function findDuePending(string $now, int $limit): array
    {
        $limit = max(1, $limit);
        $stmt = $this->pdo->query(
            'SELECT se.* ' . $this->pendingFromSql() . ' AND se.run_at <= ' . $this->pdo->quote($now)
            . " ORDER BY CASE WHEN se.type='probe.loss' THEN 0 ELSE 1 END, se.run_at, se.id LIMIT $limit"
        );
        return array_map(fn(array $row): ScheduledEvent => $this->hydrate($row), $stmt->fetchAll());
    }

    public function findNextPendingRunAt(): ?string
    {
        $value = $this->pdo->query('SELECT se.run_at ' . $this->pendingFromSql() . ' ORDER BY se.run_at,se.id LIMIT 1')->fetchColumn();
        return $value === false ? null : (string) $value;
    }

    /** Selection avoids starving other probes during a drain; admission remains authoritative. */
    private function pendingFromSql(): string
    {
        $mode = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
            ? "JSON_UNQUOTE(JSON_EXTRACT(se.payload_json,'$.mode'))" : "JSON_EXTRACT(se.payload_json,'$.mode')";
        $integer = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'UNSIGNED' : 'INTEGER';
        return "FROM scheduled_events se
            LEFT JOIN mannies m ON se.entity_type='manny' AND m.id=se.entity_id
            LEFT JOIN manny_tasks mt ON mt.scheduled_event_id=se.id AND mt.manny_id=m.id
            LEFT JOIN probe_movements pm ON se.entity_type='probe_movement' AND pm.id=se.entity_id
            LEFT JOIN probe_damage_warnings pw ON se.entity_type='probe_damage_warning' AND pw.id=se.entity_id
            LEFT JOIN probe_operation_gates actor_gate ON actor_gate.probe_id=COALESCE(m.probe_id,pm.probe_id,pw.probe_id,CASE WHEN se.entity_type='probe' THEN se.entity_id END)
            LEFT JOIN probe_operation_gates target_gate ON target_gate.probe_id=COALESCE(mt.target_probe_id,CASE WHEN $mode='attach_to_probe' THEN CAST(mt.target_object_id AS $integer) END)
            WHERE se.status='pending' AND COALESCE(actor_gate.closed,0)=0 AND COALESCE(target_gate.closed,0)=0";
    }

    public function recoverExpiredAdmissions(): int
    {
        return (new ProbeOperationRepository($this->pdo))->recoverExpired();
    }

    /** Probe actor plus receiving probe, never the initiator of an in-flight projectile. */
    public function probeIdsFor(ScheduledEvent $event): array
    {
        $sql = match ($event->entityType) {
            'probe' => 'SELECT id FROM neumann_probes WHERE id=?',
            'probe_movement' => 'SELECT probe_id FROM probe_movements WHERE id=?',
            'probe_damage_warning' => 'SELECT probe_id FROM probe_damage_warnings WHERE id=?',
            'manny' => 'SELECT probe_id FROM mannies WHERE id=?',
            default => null,
        };
        if ($sql === null) { return []; }
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([$event->entityId]);
        $id = $stmt->fetchColumn();
        $ids = $id ? [(int) $id] : [];
        $payload = $event->entityType === 'manny' ? ((new MannyRepository($this->pdo))->findById($event->entityId)?->taskPayload ?? []) : $event->payload;
        $target = self::targetProbeId($payload);
        if (is_numeric($target) && (int) $target > 0) { $ids[] = (int) $target; }
        sort($ids, SORT_NUMERIC);
        return array_values(array_unique($ids));
    }

    public static function targetProbeId(array $payload): ?int
    {
        $target = $payload['targetProbeId'] ?? (($payload['mode'] ?? null) === 'attach_to_probe' ? ($payload['targetObjectId'] ?? null) : null);
        return is_numeric($target) && (int) $target > 0 ? (int) $target : null;
    }

    public function withAdmission(ScheduledEvent $event, callable $operation, ?array &$timings = null): mixed
    {
        // Movement/storage-break handlers prepare sectors before owning their protected transaction.
        if ($event->entityType !== 'manny') { return $operation(); }
        $ids = $this->probeIdsFor($event);
        return $ids === [] ? $operation() : (new ProbeOperationRepository($this->pdo))->run($ids, $operation, $timings);
    }

    public function databaseDriver(): string { return $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME); }

    /** Bounded diagnostic context and eligibility before admission; execution revalidates the task. */
    public function retryableTaskContext(ScheduledEvent $event): ?array
    {
        if ($event->type !== 'manny.task' || $event->entityType !== 'manny') { return null; }
        $stmt = $this->pdo->prepare("SELECT mt.id AS task_id, m.probe_id, m.uid AS manny, mt.object_id, mt.task_type, mt.crafting_run_id,
                m.task_started_at, m.task_ends_at, se.payload_json AS task_payload_json
            FROM manny_tasks mt JOIN mannies m ON m.id=mt.manny_id JOIN scheduled_events se ON se.id=mt.scheduled_event_id
            WHERE mt.scheduled_event_id=? AND mt.manny_id=?
                AND mt.task_type IN ('mining','crafting','assisting_atomic_printer','inspecting_sector_object','transferring_sector_storage','returning','waiting_for_space')
                AND m.current_task=mt.task_type AND m.task_scheduled_event_id=mt.scheduled_event_id AND m.probe_id IS NOT NULL");
        $stmt->execute([$event->id, $event->entityId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) { return null; }
        $payload = json_decode($row['task_payload_json'], true, 512, JSON_THROW_ON_ERROR);
        $row['storage_task'] = \VonNeumannGame\Database\SchedulerStorageTasks::supports($row['task_type'], $payload);
        if (!$row['storage_task'] && !in_array($row['task_type'], ['mining','crafting','assisting_atomic_printer'], true)) { return null; }
        $row['transfer_id'] = $payload['transferId'] ?? null;
        $row['task_identity'] = hash('sha256', json_encode([$row['task_id'], $row['task_type'], $row['object_id'],
            $row['task_started_at'], $row['task_ends_at'], $payload], JSON_THROW_ON_ERROR));
        return $row;
    }

    public function storageRecovery(): MannyTaskRecoveryRepository { return new MannyTaskRecoveryRepository($this->pdo, $this); }

    public function matchesTaskSnapshot(ScheduledEvent $before, array $context): bool
    {
        $query = $this->pdo->prepare("SELECT 1 FROM scheduled_events WHERE id=? AND status='pending' AND attempts=?
            AND conflict_count=? AND run_at=? AND " . $this->retryableTaskCondition());
        $query->execute([$before->id, $before->attempts, $before->conflictCount, $before->runAt, ...$this->retryableTaskParameters($context)]);
        return $query->fetchColumn() !== false;
    }

    /** Used only by the recovery coordinator's own reporting transaction. */
    public function scheduleStorageCleanup(ScheduledEvent $before, array $context, string $errorClass, int $delay): bool
    {
        if (!$this->pdo->inTransaction()) { throw new \LogicException('Cleanup reporting requires its owning transaction.'); }
        $query = $this->pdo->prepare("UPDATE scheduled_events SET run_at=?,last_error=?,updated_at=?
            WHERE id=? AND status='pending' AND attempts=? AND conflict_count=? AND run_at=? AND " . $this->retryableTaskCondition());
        $query->execute([gmdate('c', time()+$delay), $errorClass, gmdate('c'), $before->id, $before->attempts,
            $before->conflictCount, $before->runAt, ...$this->retryableTaskParameters($context)]);
        return $query->rowCount() === 1;
    }

    /** The claim rolled back with the task. Never reclaim/overwrite a newer worker's event. */
    public function deferTaskConflict(ScheduledEvent $before, array $context, array $conflict, \VonNeumannGame\Database\SchedulerRetryPolicy $policy): ?array
    {
        if ($this->pdo->inTransaction()) { throw new \LogicException('Rollback the task before reporting a conflict.'); }
        return $this->writeTaskConflict($before, $context, $conflict, $policy);
    }

    /** The recovery coordinator may atomically report a conflict and clear/retain its execution marker. */
    public function writeTaskConflict(ScheduledEvent $before, array $context, array $conflict, \VonNeumannGame\Database\SchedulerRetryPolicy $policy): ?array
    {
        $now = time();
        $count = $before->conflictCount + 1;
        $since = $before->conflictStartedAt ?? gmdate('c', $now);
        $age = max(0, $now - (new \DateTimeImmutable($since))->getTimestamp());
        $alert = $before->conflictAlertedAt === null && $age >= $policy->alertAfterSeconds;
        $delay = $policy->delay($count);
        $diagnostic = $conflict + [
            'event_id' => $before->id, 'manny' => $context['manny'], 'object_id' => $context['object_id'],
            'task_type' => $context['task_type'], 'crafting_run_id' => $context['crafting_run_id'],
            'probe_id' => (int) $context['probe_id'], 'conflict_count' => $count,
            'conflict_age_seconds' => $age, 'retry_delay_seconds' => $delay, 'alert' => $alert,
        ];
        $stmt = $this->pdo->prepare("UPDATE scheduled_events SET run_at=?, conflict_count=?, conflict_started_at=?,
            conflict_alerted_at=?, last_error=?, updated_at=?
            WHERE id=? AND status='pending' AND attempts=? AND conflict_count=? AND run_at=?
            AND " . $this->retryableTaskCondition());
        $stmt->execute([
            gmdate('c', $now + $delay), $count, $since, $alert ? gmdate('c', $now) : $before->conflictAlertedAt,
            json_encode($diagnostic, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), gmdate('c', $now),
            $before->id, $before->attempts, $before->conflictCount, $before->runAt, ...$this->retryableTaskParameters($context),
        ]);
        return $stmt->rowCount() === 1 ? $diagnostic : null;
    }

    public function failRolledBackTask(ScheduledEvent $before, array $context, \Throwable $error): bool
    {
        if ($this->pdo->inTransaction()) { throw new \LogicException('Rollback the task before reporting failure.'); }
        $stmt = $this->pdo->prepare("UPDATE scheduled_events SET status='failed', processed_at=?, last_error=?, updated_at=?
            WHERE id=? AND status='pending' AND attempts=? AND conflict_count=? AND run_at=? AND " . $this->retryableTaskCondition());
        // Error class and business code suffice; raw PDO messages can contain SQL and bound values.
        $message = $error instanceof \VonNeumannGame\Service\MannyActionException ? $error->errorCode : get_class($error);
        $stmt->execute([gmdate('c'), $message, gmdate('c'), $before->id, $before->attempts, $before->conflictCount, $before->runAt, ...$this->retryableTaskParameters($context)]);
        return $stmt->rowCount() === 1;
    }

    private function retryableTaskCondition(): string
    {
        return "EXISTS (SELECT 1 FROM manny_tasks mt JOIN mannies m ON m.id=mt.manny_id
            JOIN probe_operation_gates g ON g.probe_id=m.probe_id AND g.closed=0
            WHERE mt.id=? AND mt.scheduled_event_id=scheduled_events.id AND mt.task_type=? AND m.probe_id=?
                AND m.id=scheduled_events.entity_id AND m.current_task=mt.task_type AND m.task_scheduled_event_id=scheduled_events.id
                AND (mt.crafting_run_id=? OR (mt.crafting_run_id IS NULL AND ? IS NULL))
                AND (mt.object_id=? OR (mt.object_id IS NULL AND ? IS NULL))
                AND (m.task_started_at=? OR (m.task_started_at IS NULL AND ? IS NULL))
                AND (m.task_ends_at=? OR (m.task_ends_at IS NULL AND ? IS NULL))
                AND scheduled_events.payload_json=?)";
    }

    private function retryableTaskParameters(array $context): array
    {
        return [$context['task_id'], $context['task_type'], $context['probe_id'], $context['crafting_run_id'], $context['crafting_run_id'],
            $context['object_id'], $context['object_id'], $context['task_started_at'], $context['task_started_at'],
            $context['task_ends_at'], $context['task_ends_at'], $context['task_payload_json']];
    }

    public function claim(ScheduledEvent $event): ?ScheduledEvent
    {
        return (new \VonNeumannGame\Database\StorageTransaction($this->pdo, maxAttempts: 1))->run(function () use ($event): ?ScheduledEvent {
            (new ProbeOperationRepository($this->pdo))->protect($this->probeIdsFor($event));
            $now = gmdate('c');
            $stmt = $this->pdo->prepare(
                "UPDATE scheduled_events
                 SET status = 'running', locked_at = :locked_at, locked_by = :locked_by, attempts = attempts + 1, updated_at = :updated_at
                 WHERE id = :id AND status = 'pending'"
            );
            $stmt->execute([
                'id' => $event->id,
                'locked_at' => $now,
                'locked_by' => $this->workerId,
                'updated_at' => $now,
            ]);

            if ($stmt->rowCount() !== 1) {
                return null;
            }
            $event->status = 'running';
            $event->lockedAt = $now;
            $event->lockedBy = $this->workerId;
            $event->attempts++;
            $event->updatedAt = $now;

            return $event;
        });
    }

    public function markDone(ScheduledEvent $event): void
    {
        $now = gmdate('c');
        $stmt = $this->pdo->prepare(
            "UPDATE scheduled_events SET status = 'done', processed_at = :processed_at,
             locked_at = NULL, locked_by = NULL, last_error = NULL, conflict_count = 0, conflict_started_at = NULL, conflict_alerted_at = NULL, updated_at = :updated_at
             WHERE id = :id AND status = 'running' AND locked_by = :locked_by AND attempts = :attempts"
        );
        $stmt->execute(['id' => $event->id, 'locked_by' => $this->workerId, 'attempts' => $event->attempts, 'processed_at' => $now, 'updated_at' => $now]);
        if ($stmt->rowCount() !== 1) {
            $current = $this->findById($event->id);
            // Some terminal handlers complete the linked event themselves or
            // delete it through an entity cascade. Both outcomes are idempotent.
            if ($current !== null && $current->status !== 'done') {
                $this->throwLeaseLost($event, 'complete');
            }
        }
    }

    /** Fence a claimed execution for the complete resource/task transaction. */
    public function lockOwned(ScheduledEvent $event): void
    {
        if (!$this->pdo->inTransaction()) { throw new \LogicException('Event fencing requires a transaction.'); }
        $statement = $this->pdo->prepare('SELECT status,locked_by,attempts FROM scheduled_events WHERE id=?'
            . ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : ''));
        $statement->execute([$event->id]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if (!$row || $row['status'] !== 'running' || $row['locked_by'] !== $this->workerId
            || $event->lockedBy !== $this->workerId || (int) $row['attempts'] !== $event->attempts) {
            $this->throwLeaseLost($event, 'execute');
        }
    }

    public function markDoneById(int $id): void
    {
        $now = gmdate('c');
        $stmt = $this->pdo->prepare(
            "UPDATE scheduled_events
             SET status = 'done', processed_at = :processed_at, locked_at = NULL, locked_by = NULL, last_error = NULL, conflict_count = 0, conflict_started_at = NULL, conflict_alerted_at = NULL, updated_at = :updated_at
             WHERE id = :id"
        );
        $stmt->execute([
            'id' => $id,
            'processed_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public function updateRunAtAndPayload(int $id, string $runAt, array $payload): void
    {
        $now = gmdate('c');
        $stmt = $this->pdo->prepare(
            "UPDATE scheduled_events
             SET run_at = :run_at, payload_json = :payload_json, updated_at = :updated_at
             WHERE id = :id AND status IN ('pending', 'running')"
        );
        $stmt->execute([
            'id' => $id,
            'run_at' => $runAt,
            'payload_json' => json_encode($this->persistedPayload('manny.task', $payload), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'updated_at' => $now,
        ]);
    }

    public function release(ScheduledEvent $event, string $runAt, array $payload): void
    {
        $now = gmdate('c');
        $stmt = $this->pdo->prepare(
            "UPDATE scheduled_events
             SET status = 'pending', run_at = :run_at, payload_json = :payload_json, locked_at = NULL, locked_by = NULL,
                 last_error = NULL, conflict_count = 0, conflict_started_at = NULL, conflict_alerted_at = NULL, updated_at = :updated_at
             WHERE id = :id AND status = 'running' AND locked_by = :locked_by AND attempts = :attempts"
        );
        $stmt->execute([
            'id' => $event->id,
            'locked_by' => $this->workerId,
            'attempts' => $event->attempts,
            'run_at' => $runAt,
            'payload_json' => json_encode($this->persistedPayload($event->type, $payload), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'updated_at' => $now,
        ]);
        $this->assertOwnedTransition($stmt->rowCount(), $event, 'release');
    }

    public function markFailed(ScheduledEvent $event, \Throwable $error): void
    {
        $now = gmdate('c');
        $stmt = $this->pdo->prepare(
            "UPDATE scheduled_events
             SET status = 'failed', processed_at = :processed_at, locked_at = NULL, locked_by = NULL, last_error = :last_error, updated_at = :updated_at
             WHERE id = :id AND status = 'running' AND locked_by = :locked_by AND attempts = :attempts"
        );
        $stmt->execute([
            'id' => $event->id,
            'locked_by' => $this->workerId,
            'attempts' => $event->attempts,
            'processed_at' => $now,
            'last_error' => substr($error->getMessage(), 0, 1000),
            'updated_at' => $now,
        ]);
        $this->assertOwnedTransition($stmt->rowCount(), $event, 'fail');
    }

    public function cancelPending(string $type, string $entityType, int $entityId): int
    {
        $now = gmdate('c');
        $stmt = $this->pdo->prepare(
            "UPDATE scheduled_events
             SET status = 'cancelled', processed_at = :processed_at, locked_at = NULL, locked_by = NULL, updated_at = :updated_at
             WHERE type = :type AND entity_type = :entity_type AND entity_id = :entity_id AND status = 'pending'"
        );
        $stmt->execute([
            'type' => $type,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'processed_at' => $now,
            'updated_at' => $now,
        ]);

        return $stmt->rowCount();
    }

    public function countByStatus(string $status): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM scheduled_events WHERE status = :status');
        $stmt->execute(['status' => $status]);

        return (int) $stmt->fetchColumn();
    }

    public function renewLease(ScheduledEvent $event): bool
    {
        $now = gmdate('c');
        $stmt = $this->pdo->prepare(
            "UPDATE scheduled_events SET locked_at = :locked_at, updated_at = :updated_at
             WHERE id = :id AND status = 'running' AND locked_by = :locked_by AND attempts = :attempts"
        );
        $stmt->execute(['id' => $event->id, 'locked_by' => $this->workerId, 'attempts' => $event->attempts, 'locked_at' => $now, 'updated_at' => $now]);

        if ($stmt->rowCount() === 1) {
            return true;
        }

        // MariaDB reports zero affected rows when locked_at and updated_at already
        // contain the current second. Verify ownership instead of treating that
        // harmless no-op as a lost lease.
        $check = $this->pdo->prepare(
            "SELECT COUNT(*) FROM scheduled_events
             WHERE id = :id AND status = 'running' AND locked_by = :locked_by AND attempts = :attempts"
        );
        $check->execute(['id' => $event->id, 'locked_by' => $this->workerId, 'attempts' => $event->attempts]);

        return (int) $check->fetchColumn() === 1;
    }

    public function recoverExpiredLeases(string $expiredBefore): int
    {
        $now = gmdate('c');
        $stmt = $this->pdo->prepare(
            "UPDATE scheduled_events
             SET status = 'pending', locked_at = NULL, locked_by = NULL, processed_at = NULL,
                 last_error = :last_error, updated_at = :updated_at
             WHERE status = 'running' AND (locked_at IS NULL OR locked_at < :expired_before)"
        );
        $stmt->execute([
            'expired_before' => $expiredBefore,
            'last_error' => 'Recovered automatically after scheduler worker lease expired.',
            'updated_at' => $now,
        ]);

        return $stmt->rowCount();
    }

    public function findById(int $id, bool $lock = false): ?ScheduledEvent
    {
        if ($lock && !$this->pdo->inTransaction()) { throw new \LogicException('Event locks require a transaction.'); }
        $stmt = $this->pdo->prepare('SELECT * FROM scheduled_events WHERE id = :id'
            . ($lock && $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : ''));
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch();

        return $row ? $this->hydrate($row) : null;
    }

    public function findPendingByTypeAndEntity(string $type, string $entityType, int $entityId): ?ScheduledEvent
    {
        $stmt = $this->pdo->prepare(
            "SELECT * FROM scheduled_events
             WHERE type = :type AND entity_type = :entity_type AND entity_id = :entity_id AND status = 'pending'
             ORDER BY run_at ASC, id ASC LIMIT 1"
        );
        $stmt->execute([
            'type' => $type,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
        ]);
        $row = $stmt->fetch();

        return $row ? $this->hydrate($row) : null;
    }

    private function hydrate(array $row): ScheduledEvent
    {
        $payload = json_decode((string) $row['payload_json'], true);
        if (!is_array($payload)) {
            $payload = [];
        }

        return new ScheduledEvent(
            (int) $row['id'],
            (string) $row['type'],
            (string) $row['entity_type'],
            (int) $row['entity_id'],
            (string) $row['run_at'],
            (string) $row['status'],
            $payload,
            (int) $row['attempts'],
            $row['locked_at'] !== null ? (string) $row['locked_at'] : null,
            $row['locked_by'] !== null ? (string) $row['locked_by'] : null,
            $row['processed_at'] !== null ? (string) $row['processed_at'] : null,
            $row['last_error'] !== null ? (string) $row['last_error'] : null,
            (string) $row['created_at'],
            (string) $row['updated_at'],
            (int) $row['conflict_count'],
            $row['conflict_started_at'],
            $row['conflict_alerted_at'],
        );
    }

    /** @return array<string, mixed> */
    private function persistedPayload(string $type, array $payload): array
    {
        if ($type !== 'manny.task') {
            return $payload;
        }
        foreach (['recipe','craftingRunId','resourceType','targetAmount','extractedAmount','objectId','targetObjectId','targetContainerId','fromContainerId','toContainerId','targetProbeId','relayId','improvement','consumedItems'] as $key) {
            unset($payload[$key]);
        }
        return $payload;
    }

    private function assertOwnedTransition(int $affectedRows, ScheduledEvent $event, string $action): void
    {
        if ($affectedRows === 1) {
            return;
        }

        $this->throwLeaseLost($event, $action);
    }

    private function throwLeaseLost(ScheduledEvent $event, string $action): never
    {
        throw new ScheduledEventLeaseLostException(sprintf(
            'Cannot %s scheduled event %d: worker lease is no longer owned.',
            $action,
            $event->id,
        ));
    }
}
