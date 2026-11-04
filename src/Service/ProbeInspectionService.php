<?php

declare(strict_types=1);

namespace VonNeumannGame\Service;

use VonNeumannGame\Domain\Manny;
use VonNeumannGame\Domain\NeumannProbe;
use VonNeumannGame\Repository\ProbeDamageWarningRepository;
use VonNeumannGame\Repository\ProbeLootingAlertDeliveryRepository;
use VonNeumannGame\Repository\ProbeMovementRepository;
use VonNeumannGame\Sector\SectorCoordinates;

/** SQL-only probe inspection branch. The Manny scheduler owns the transaction. */
final class ProbeInspectionService
{
    public function __construct(
        private readonly ProbeLootingAccessService $access,
        private readonly ProbeLootingAlertDeliveryRepository $deliveries,
        private readonly ProbeDamageWarningRepository $alerts,
        private readonly ProbeMovementRepository $movements,
        private readonly \VonNeumannGame\Database\StorageTransaction $transaction,
    ) {}

    public static function targetId(string $objectId): int
    {
        if (!preg_match('/\Aprobe-([1-9][0-9]*)\z/D', $objectId, $matches)
            || strlen($matches[1]) > strlen((string) PHP_INT_MAX)
            || (strlen($matches[1]) === strlen((string) PHP_INT_MAX) && strcmp($matches[1], (string) PHP_INT_MAX) > 0)) {
            throw new MannyActionException(404, 'not_found', 'Sonde introuvable.');
        }
        return (int) $matches[1];
    }

    public function target(NeumannProbe $observer, Manny $manny, string $objectId, \DateTimeImmutable $now): NeumannProbe
    {
        $target = $this->access->inspectionTarget($observer, self::targetId($objectId));
        if (!$manny->isInSameSectorAs($observer)
            || !$this->visibleIn($observer, $observer->currentSector, $now)
            || !$this->visibleIn($target, $observer->currentSector, $now)) {
            throw new MannyActionException(404, 'not_found', 'Les deux sondes et la Manny doivent être présentes dans le même secteur.');
        }
        return $target;
    }

    public function publicTarget(NeumannProbe $target): array
    {
        return ['id' => 'probe-' . $target->id, 'type' => 'probe',
            'name' => $this->publicName($target->name, $target->currentSector, 'Sonde')];
    }

    public function actorNames(NeumannProbe $observer, Manny $manny): array
    {
        return ['mannyName' => $this->publicName($manny->name, $observer->currentSector, 'Manny'),
            'probeName' => $this->publicName($observer->name, $observer->currentSector, 'Sonde')];
    }

    /** Null means that this event has already delivered its result. No knowledge is re-granted. */
    public function complete(NeumannProbe $observer, Manny $manny, string $objectId, \DateTimeImmutable $now): ?array
    {
        if (!$this->transaction->isActive()) { throw new \LogicException('Inspection completion requires the owning scheduler transaction.'); }
        // The handler may convert not_found into a terminal business result.
        // Roll back all partial rights/proofs/alerts before it catches that refusal.
        return $this->transaction->isolated(fn(): ?array => $this->completeInTransaction($observer, $manny, $objectId, $now));
    }

    private function completeInTransaction(NeumannProbe $observer, Manny $manny, string $objectId, \DateTimeImmutable $now): ?array
    {
        $target = $this->target($observer, $manny, $objectId, $now);
        $eventId = $manny->taskScheduledEventId ?? throw new \LogicException('Inspection requires its scheduled event.');
        $key = 'inspection:' . $eventId;
        $report = null;
        $this->deliveries->deliverOnce($key, $target->id, $now->format('c'), function () use ($observer, $manny, $target, $objectId, $now, $key, &$report): void {
            $status = $this->access->completeInspection($observer, $target->id);
            $message = $status === 'inactive'
                ? 'Cette sonde est inactive. Vous pouvez consulter ses containers et envoyer une Manny récupérer leur contenu.'
                : 'Cette sonde est active. Vous ne pouvez pas accéder à son inventaire.';
            $report = ['activityStatus' => $status, 'message' => $message];
            $names = $manny->taskPayload['inspectionActor'];
            $this->alerts->createProbeInspectionAlert($target->id, $target->currentSector, 'probe-' . $observer->id,
                $names['probeName'], 'La Manny « ' . $names['mannyName'] . ' », de la sonde « ' . $names['probeName']
                . ' », vient d’inspecter votre sonde. Nous vous conseillons d’effectuer une action pour réveiller les systèmes de sécurité de votre sonde.', $now->format('c'));
            $this->deliveries->deliverOnce($key, $observer->id, $now->format('c'), function () use ($observer, $target, $objectId, $message, $now): void {
                $this->alerts->createProbeInspectionAlert($observer->id, $observer->currentSector, $objectId,
                    $this->publicTarget($target)['name'], $message, $now->format('c'));
            });
        });
        return $report;
    }

    public function visibleIn(NeumannProbe $probe, SectorCoordinates $sector, \DateTimeImmutable $now): bool
    {
        return $this->observableSector($probe, $now)?->equals($sector) ?? false;
    }

    public function observableSector(NeumannProbe $probe, \DateTimeImmutable $now): ?SectorCoordinates
    {
        if (in_array($probe->status, [\VonNeumannGame\Domain\ProbeStatus::Dead, \VonNeumannGame\Domain\ProbeStatus::TrappedByBlackHole], true)) { return null; }
        $movement = $this->movements->findActiveByProbeId($probe->id);
        if ($movement === null) { return $probe->currentSector; }
        // Same visibility as movement telemetry, without advancing or locking it.
        return $now < new \DateTimeImmutable($movement->accelerationEndsAt) ? $movement->origin
            : ($now < new \DateTimeImmutable($movement->cruiseEndsAt) ? null
                : ($now < new \DateTimeImmutable($movement->decelerationEndsAt) ? $movement->target : $probe->currentSector));
    }

    private function publicName(string $name, SectorCoordinates $sector, string $fallback): string
    {
        $key = $sector->toKey();
        return str_contains($name, $key) || str_contains($name, str_replace(':', '-', $key))
            || str_contains($name, str_replace(':', ' ', $key))
            || preg_match('/-?\d+[:-]-?\d+[:-]-?\d+|-?\d+\s+-?\d+\s+-?\d+/', $name)
            ? $fallback : $name;
    }
}
