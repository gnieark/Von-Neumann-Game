<?php

declare(strict_types=1);

namespace VonNeumannGame\Repository;

use PDO;
use VonNeumannGame\Database\{StorageTransaction, SchedulerRetryPolicy};
use VonNeumannGame\Domain\ScheduledEvent;

/** Durable intent precedes the atomic claim. Unknown rollback can only recover cleanup. */
final class MannyTaskRecoveryRepository
{
    public function __construct(private readonly PDO $pdo, private readonly ScheduledEventRepository $events) {}

    public function beginAttempt(ScheduledEvent $before, array $context, int $leaseSeconds = 60): ?array
    {
        if ($this->pdo->inTransaction()) { throw new \LogicException('Execution intent must commit before the task transaction.'); }
        return (new StorageTransaction($this->pdo, maxAttempts: 1))->run(function () use ($before, $context, $leaseSeconds): ?array {
            $this->events->findById($before->id, lock: true);
            if (!$this->events->matchesTaskSnapshot($before, $context)) { return null; }
            $previous = $this->find($before->id, true);
            $same = $previous !== null && $previous['task_identity'] === $context['task_identity'];
            if ($same && $previous['owner_token'] !== null && (int) $previous['expires_at'] > time()) { return null; }
            // A marker survives only a failed/uncertain attempt: success deletes it atomically.
            $cleanup = $same;
            $token = bin2hex(random_bytes(24));
            $now = gmdate('c');
            if ($previous !== null) { $this->pdo->prepare('DELETE FROM manny_task_recoveries WHERE event_id=?')->execute([$before->id]); }
            $this->pdo->prepare('INSERT INTO manny_task_recoveries(event_id,task_identity,transfer_public_id,state,owner_token,expires_at,error_class,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?)')
                ->execute([$before->id, $context['task_identity'], $context['transfer_id'], $cleanup ? 'cleanup' : 'executing',
                    $token, time()+max(1, $leaseSeconds), $same ? $previous['error_class'] : null, $same ? $previous['created_at'] : $now, $now]);
            return ['event_id' => $before->id, 'task_identity' => $context['task_identity'], 'owner_token' => $token, 'cleanup' => $cleanup];
        });
    }

    /** Called inside the same transaction as claim, business writes and acknowledgement. */
    public function lockOwned(array $attempt): void
    {
        $row = $this->find($attempt['event_id'], true);
        if (!$this->owns($row, $attempt) || (int) $row['expires_at'] <= time()) {
            throw new ScheduledEventLeaseLostException('Storage task execution intent is no longer owned.');
        }
        $event = $this->events->findById($attempt['event_id']);
        $context = $event === null ? null : $this->events->retryableTaskContext($event);
        if (($context['task_identity'] ?? null) !== $attempt['task_identity']) {
            throw new ScheduledEventLeaseLostException('Storage task was replaced before execution.');
        }
    }

    public function finish(array $attempt): void
    {
        if (!$this->pdo->inTransaction()) { throw new \LogicException('Finish intent in the task transaction.'); }
        $query = $this->pdo->prepare('DELETE FROM manny_task_recoveries WHERE event_id=? AND task_identity=? AND owner_token=?');
        $query->execute([$attempt['event_id'], $attempt['task_identity'], $attempt['owner_token']]);
        if ($query->rowCount() !== 1) { throw new ScheduledEventLeaseLostException('Storage task intent was replaced.'); }
    }

    /** A reporting outage leaves the precommitted intent, never an unguarded delivery retry. */
    public function report(array $attempt, ScheduledEvent $before, array $context, ?array $conflict, SchedulerRetryPolicy $policy, \Throwable $error): ?array
    {
        if ($this->pdo->inTransaction()) { throw new \LogicException('Rollback execution before reporting its failure.'); }
        return (new StorageTransaction($this->pdo, maxAttempts: 1))->run(function () use ($attempt, $before, $context, $conflict, $policy, $error): ?array {
            $this->events->findById($before->id, lock: true);
            $row = $this->find($before->id, true);
            if (!$this->owns($row, $attempt)) { return null; }
            if (!$this->events->matchesTaskSnapshot($before, $context)) {
                // A recall/replacement/committed newer worker owns the result now.
                $this->finish($attempt);
                return null;
            }
            if ($conflict !== null) {
                $diagnostic = $this->events->writeTaskConflict($before, $context, $conflict, $policy);
                if ($diagnostic === null) { return null; }
                if (!$attempt['cleanup']) { $this->finish($attempt); }
                else { $this->releaseForCleanup($attempt, get_class($error)); }
                return ['outcome' => 'sql_conflict', 'diagnostic' => $diagnostic];
            }
            // A failed cleanup remains durable and backs off; it never re-enters delivery.
            $delay = $attempt['cleanup'] ? 60 : 1;
            if (!$this->events->scheduleStorageCleanup($before, $context, get_class($error), $delay)) { return null; }
            $this->releaseForCleanup($attempt, get_class($error));
            return ['outcome' => 'permanent_failure', 'diagnostic' => ['event_id' => $before->id,
                'manny' => $context['manny'], 'object_id' => $context['object_id'], 'error_class' => get_class($error),
                'cleanup_pending' => true, 'retry_delay_seconds' => $delay]];
        });
    }

    private function releaseForCleanup(array $attempt, string $errorClass): void
    {
        $query = $this->pdo->prepare("UPDATE manny_task_recoveries SET state='cleanup',owner_token=NULL,expires_at=0,error_class=?,updated_at=?
            WHERE event_id=? AND task_identity=? AND owner_token=?");
        $query->execute([$errorClass, gmdate('c'), $attempt['event_id'], $attempt['task_identity'], $attempt['owner_token']]);
        if ($query->rowCount() !== 1) { throw new ScheduledEventLeaseLostException('Cannot release a replaced storage task intent.'); }
    }

    public function find(int $eventId, bool $lock = false): ?array
    {
        if ($lock && !$this->pdo->inTransaction()) { throw new \LogicException('Recovery locks require a transaction.'); }
        $query = $this->pdo->prepare('SELECT * FROM manny_task_recoveries WHERE event_id=?'
            . ($lock && $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : ''));
        $query->execute([$eventId]);
        return $query->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private function owns(?array $row, array $attempt): bool
    {
        return $row !== null && $row['task_identity'] === $attempt['task_identity'] && $row['owner_token'] === $attempt['owner_token'];
    }
}
