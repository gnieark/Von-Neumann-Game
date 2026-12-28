<?php

declare(strict_types=1);

namespace VonNeumannGame\Service;

use VonNeumannGame\Domain\Manny;
use VonNeumannGame\Database\SchedulerRetryPolicy;
use VonNeumannGame\Domain\ScheduledEvent;
use VonNeumannGame\Repository\NeumannProbeRepository;
use VonNeumannGame\Repository\ProbeMovementRepository;
use VonNeumannGame\Repository\ScheduledEventRepository;
use VonNeumannGame\Repository\ScheduledEventLeaseLostException;
use VonNeumannGame\Service\AsteroidTrajectory\AsteroidTrajectoryPhaseProcessor;

final class SchedulerService
{
    private readonly \VonNeumannGame\Repository\MannyTaskRecoveryRepository $storageRecovery;

    public const PROBE_MOVEMENT_PHASE = 'probe.movement.phase';
    public const PROBE_BLACK_HOLE_TRAP = 'probe.black_hole.trap';
    public const PROBE_STORAGE_CONTAINER_BREAK = 'probe.storage_container.break';
    public const MANNY_TASK = 'manny.task';
    public const ASTEROID_TRAJECTORY_PHASE = 'asteroid.trajectory.phase';
    public const OTHERS_ACTION = 'others.action';
    public const MISSILE_PROJECTILE = 'missile.projectile';

    public function __construct(
        private readonly ScheduledEventRepository $events,
        private readonly NeumannProbeRepository $probes,
        private readonly ProbeMovementRepository $movements,
        private readonly ProbeMovementService $movementService,
        private readonly ?MannyService $mannyService = null,
        private readonly ?AsteroidTrajectoryPhaseProcessor $asteroidTrajectoryProcessor = null,
        private readonly ?OthersService $othersService = null,
        private readonly ?SectorEffectService $sectorEffects = null,
        private readonly ?AnomalyBroadcastService $anomalyBroadcasts = null,
        private readonly SchedulerRetryPolicy $miningRetries = new SchedulerRetryPolicy(),
        private readonly ?\Closure $miningObserver = null,
        private readonly SchedulerRetryPolicy $craftingRetries = new SchedulerRetryPolicy(),
        private readonly ?\Closure $craftingObserver = null,
        private readonly SchedulerRetryPolicy $storageRetries = new SchedulerRetryPolicy(),
        private readonly ?\Closure $storageObserver = null,
        private readonly ?\Closure $transportRisk = null,
    ) { $this->storageRecovery = $events->storageRecovery(); }

    /**
     * @return array{due:int, processed:int, deferred:int, failed:int}
     */
    public function processDueEvents(int $limit = 100): array
    {
        $due = $this->events->findDuePending(gmdate('c'), $limit);
        $stats = [
            'due' => count($due),
            'processed' => 0,
            'deferred' => 0,
            'failed' => 0,
        ];

        foreach ($due as $event) {
            $claimed = null;
            $before = clone $event;
            $context = null;
            $contextLoaded = false;
            $retrySafe = false;
            $attempt = null;
            $started = hrtime(true);
            $timings = [];
            try {
                $context = $this->events->retryableTaskContext($event);
                $contextLoaded = true;
                // Before processing, only admission and claim can have run (both SQL-only).
                $retrySafe = $context !== null;
                if ($context['storage_task'] ?? false) {
                    $attempt = $this->storageRecovery->beginAttempt($before, $context);
                    if ($attempt === null) { $stats['deferred']++; continue; }
                }
                $result = $this->events->withAdmission($event, function () use ($event, &$claimed, &$retrySafe, $attempt): ?bool {
                    $claimed = $this->events->claim($event);
                    if ($claimed === null) { return null; }
                    $retrySafe = false;
                    if ($attempt !== null) {
                        $retrySafe = true;
                        $this->storageRecovery->lockOwned($attempt);
                    }
                    $done = $this->process($claimed, $retrySafe, $attempt['cleanup'] ?? false);
                    if ($done) { $this->events->markDone($claimed); }
                    if ($attempt !== null) { $this->storageRecovery->finish($attempt); }
                    return $done;
                }, $timings);
                if ($result !== null) { $stats[$result ? 'processed' : 'deferred']++; }
                if ($context !== null && $retrySafe && $result !== null) {
                    $this->observeTask($context, 'success', ['event_id' => $event->id, 'manny' => $context['manny'], 'object_id' => $context['object_id'],
                        'recovered_conflicts' => $before->conflictCount, 'completed' => $result] + $timings, $started);
                }
            } catch (\VonNeumannGame\Repository\ProbeAdmissionClosedException) {
                // The loss event owns cancellation and reservation release.
                $stats['deferred']++;
            } catch (ScheduledEventLeaseLostException $error) {
                if ($attempt !== null) {
                    // The whole claim rolled back. A recall/replacement owns the task;
                    // leave its state and the durable recovery token to the next owner.
                    $stats['deferred']++;
                    continue;
                }
                throw $error;
            } catch (\Throwable $error) {
                if (!$contextLoaded) { throw $error; }
                if ($retrySafe && $context !== null) {
                    if ($context['storage_task']) {
                        $conflict = SchedulerRetryPolicy::conflict($error, $this->events->databaseDriver(), 'storage_task_transaction');
                        if ($attempt !== null) {
                            $report = $this->storageRecovery->report($attempt, $before, $context, $conflict, $this->storageRetries, $error);
                            if ($report !== null) {
                                $this->observeTask($context, $report['outcome'], $report['diagnostic'] + $timings, $started);
                                $stats[$conflict !== null ? 'deferred' : 'failed']++;
                            }
                        } elseif ($conflict !== null) {
                            $diagnostic = $this->events->deferTaskConflict($before, $context, $conflict, $this->storageRetries);
                            if ($diagnostic !== null) { $this->observeTask($context, 'sql_conflict', $diagnostic + $timings, $started); }
                            $stats['deferred']++;
                        } else {
                            // Intent could not be persisted: no business execution has begun.
                            // Surface the outage/configuration failure; keep the original pending work.
                            throw $error;
                        }
                        continue;
                    }
                    $mining = $context['task_type'] === Manny::TASK_MINING;
                    $conflict = SchedulerRetryPolicy::conflict($error, $this->events->databaseDriver(), $mining ? 'mining_transaction' : 'crafting_transaction');
                    if ($conflict !== null) {
                        $diagnostic = $this->events->deferTaskConflict($before, $context, $conflict, $mining ? $this->miningRetries : $this->craftingRetries);
                        if ($diagnostic !== null) { $this->observeTask($context, 'sql_conflict', $diagnostic + $timings, $started); }
                        $stats['deferred']++;
                    } else {
                        if ($this->events->failRolledBackTask($before, $context, $error)) {
                            $this->observeTask($context, 'permanent_failure', ['event_id' => $event->id, 'manny' => $context['manny'],
                                'object_id' => $context['object_id'], 'error_class' => get_class($error)] + $timings, $started);
                            $stats['failed']++;
                        }
                    }
                    continue;
                }
                if ($event->type === 'probe.loss') {
                    $this->events->release($event, gmdate('c', time() + 30), $event->payload);
                    error_log('Probe loss ' . $event->entityId . ' deferred: ' . $error->getMessage());
                    $stats['deferred']++;
                    continue;
                }
                // A rolled-back claim is still pending. Reclaim only to record its failure.
                $current = $this->events->findById($event->id);
                if ($current?->status === 'pending') { $claimed = $this->events->claim($current); }
                if ($claimed !== null && $current !== null) { $this->events->markFailed($claimed, $error); }
                $stats['failed']++;
            }
        }

        return $stats;
    }

    private function observeTask(array $context, string $outcome, array $data, int $started): void
    {
        $mining = $context['task_type'] === Manny::TASK_MINING;
        $metric = $context['storage_task'] ? 'scheduler_storage' : ($mining ? 'scheduler_mining' : 'scheduler_crafting');
        $observer = $context['storage_task'] ? $this->storageObserver : ($mining ? $this->miningObserver : $this->craftingObserver);
        $record = ['metric' => $metric, 'outcome' => $outcome, 'task_type' => $context['task_type'],
            'crafting_run_id' => $context['crafting_run_id'],
            'duration_ms' => round((hrtime(true) - $started) / 1e6, 3)] + $data;
        // Observation must never turn a committed delivery into a failed/replayed operation.
        try {
            if ($observer !== null) { ($observer)($record); }
            else { error_log(json_encode($record, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)); }
        } catch (\Throwable) { error_log($metric . ' observer failed'); }
    }

    public function recoverExpiredRunningEvents(int $leaseSeconds): int
    {
        $this->events->recoverExpiredAdmissions();
        $leaseSeconds = max(60, $leaseSeconds);
        $expiredBefore = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))
            ->modify('-' . $leaseSeconds . ' seconds')
            ->format('c');

        return $this->events->recoverExpiredLeases($expiredBefore);
    }

    private function process(ScheduledEvent $event, bool &$retrySafe, bool $cleanup = false): bool
    {
        return match ($event->type) {
            'probe.loss' => $this->processProbeLoss($event),
            self::PROBE_MOVEMENT_PHASE => $this->processProbeMovementPhase($event),
            self::PROBE_BLACK_HOLE_TRAP => $this->processProbeBlackHoleTrap($event),
            self::PROBE_STORAGE_CONTAINER_BREAK => $this->processProbeStorageContainerBreak($event),
            self::MANNY_TASK => $this->processMannyTask($event, $retrySafe, $cleanup),
            self::ASTEROID_TRAJECTORY_PHASE => $this->processAsteroidTrajectoryPhase($event),
            'sector.effect' => $this->processSectorEffect($event),
            'anomaly.broadcast' => $this->processAnomalyBroadcast($event),
            'reliquary.transport_risk' => ($this->transportRisk ?? throw new \LogicException('Transport scheduler missing.'))($event),
            self::OTHERS_ACTION => $this->processOthersAction($event),
            self::MISSILE_PROJECTILE => $this->processMissileProjectile($event),
            default => throw new \RuntimeException('Unsupported scheduled event type: ' . $event->type),
        };
    }

    private function processProbeLoss(ScheduledEvent $event): bool
    {
        $done = $this->movementService->resumeProbeLoss($event->entityId);
        if ($done) { return true; }
        $this->events->release($event, gmdate('c', time() + 5), $event->payload);
        return false;
    }

    private function processSectorEffect(ScheduledEvent $event): bool
    {
        if ($this->sectorEffects === null || $event->entityType !== 'sector_effect') { throw new \RuntimeException('Sector effect service unavailable or invalid event.'); }
        return $this->sectorEffects->applyScheduled($event);
    }

    private function processAnomalyBroadcast(ScheduledEvent $event): bool
    {
        if ($this->anomalyBroadcasts === null || $event->entityType !== 'anomaly_broadcast') { throw new \RuntimeException('Anomaly service unavailable or invalid event.'); }
        $this->anomalyBroadcasts->deliverPage($event->entityId);
        return true;
    }

    private function processProbeMovementPhase(ScheduledEvent $event): bool
    {
        if ($event->entityType !== 'probe_movement') {
            throw new \RuntimeException('Invalid entity type for movement event: ' . $event->entityType);
        }

        $movement = $this->movements->findById($event->entityId);
        if ($movement === null) {
            return true;
        }

        $probe = $this->probes->findById($movement->probeId);
        if ($probe === null) {
            return true;
        }

        $this->movementService->refreshProbeMovementState($probe, persistIntermediatePhase: true);

        return true;
    }

    private function processProbeBlackHoleTrap(ScheduledEvent $event): bool
    {
        if ($event->entityType !== 'probe') {
            throw new \RuntimeException('Invalid entity type for black hole trap event: ' . $event->entityType);
        }

        $probe = $this->probes->findById($event->entityId);
        if ($probe === null) {
            return true;
        }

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
        if ($this->othersService?->processScheduledMannyMissile($event) === true) {
            return true;
        }
        if ($this->mannyService === null) {
            throw new \RuntimeException('Manny scheduler is unavailable.');
        }

        $miningResult = $this->mannyService->processScheduledMiningTask($event, $retrySafe);
        if ($miningResult !== null) { return $miningResult; }

        $manny = $this->mannyService->refreshScheduledMannyTask($event, $retrySafe, $cleanup);
        if ($manny === null || $manny->currentTask === null || $manny->taskScheduledEventId !== $event->id) {
            return true;
        }

        $runAt = is_string($manny->taskPayload[Manny::TASK_SCHEDULED_RUN_AT_PAYLOAD_KEY] ?? null)
            ? $manny->taskPayload[Manny::TASK_SCHEDULED_RUN_AT_PAYLOAD_KEY]
            : ($manny->taskEndsAt ?? ScheduledEventRepository::UNSCHEDULED_RUN_AT);
        if ($runAt <= gmdate('c')) {
            $runAt = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))
                ->modify('+60 seconds')
                ->format('c');
        }
        $this->events->release($event, $runAt, $manny->taskPayload);

        return false;
    }

    private function processAsteroidTrajectoryPhase(ScheduledEvent $event): bool
    {
        if ($event->entityType !== 'asteroid_trajectory' || $this->asteroidTrajectoryProcessor === null) {
            throw new \RuntimeException('Asteroid trajectory scheduler is unavailable.');
        }
        $expectedStatus = $event->payload['expectedStatus'] ?? null;
        if (!is_string($expectedStatus) || $expectedStatus === '') {
            throw new \RuntimeException('Asteroid trajectory event is missing expectedStatus.');
        }
        $expectedSectorsCrossed = $event->payload['expectedSectorsCrossed'] ?? null;
        if ($expectedSectorsCrossed !== null && !is_int($expectedSectorsCrossed)) {
            throw new \RuntimeException('Asteroid trajectory event has an invalid expectedSectorsCrossed value.');
        }
        $this->asteroidTrajectoryProcessor->process($event->entityId, $expectedStatus, $expectedSectorsCrossed);

        return true;
    }

    private function processOthersAction(ScheduledEvent $event): bool
    {
        if ($event->entityType !== 'others_action' || $this->othersService === null) {
            throw new \RuntimeException('Others action scheduler is unavailable.');
        }
        $this->othersService->processScheduledAction($event);
        return true;
    }

    private function processMissileProjectile(ScheduledEvent $event): bool
    {
        if ($event->entityType !== 'missile_projectile' || $this->othersService === null) {
            throw new \RuntimeException('Missile projectile scheduler is unavailable.');
        }
        $this->othersService->processScheduledProjectile($event);
        return true;
    }
}
