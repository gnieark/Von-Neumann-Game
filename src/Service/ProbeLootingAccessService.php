<?php

declare(strict_types=1);

namespace VonNeumannGame\Service;

use VonNeumannGame\Domain\NeumannProbe;
use VonNeumannGame\Domain\Player;
use VonNeumannGame\Domain\ProbeStatus;
use VonNeumannGame\Repository\NeumannProbeRepository;
use VonNeumannGame\Repository\PlayerRepository;
use VonNeumannGame\Repository\PlayerProbeInspectionRepository;
use VonNeumannGame\Repository\StorageContainerRepository;

/** Internal authorization only. Callers retain ownership of stock/task transactions.
 * No eligibility lock, activity writer hook, inventory snapshot or cached decision.
 */
final class ProbeLootingAccessService
{
    private const INACTIVITY_SECONDS = 60 * 24 * 60 * 60;
    private readonly \Closure $clock;

    public function __construct(
        private readonly NeumannProbeRepository $probes,
        private readonly PlayerRepository $players,
        private readonly PlayerProbeInspectionRepository $inspections,
        private readonly StorageContainerRepository $containers,
        ?\Closure $clock = null,
    ) {
        $this->clock = $clock ?? static fn(): \DateTimeImmutable => new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    /** Inspecting an active or unknown-activity owner is allowed, without prior knowledge. */
    public function inspectionTarget(NeumannProbe $observer, int $targetId): NeumannProbe
    {
        return $this->context($observer, $targetId)['target'];
    }

    /** Must run in the caller's inspection completion transaction in V3.
     * Only this binary result belongs in a public report; no activity date is returned.
     */
    public function completeInspection(NeumannProbe $observer, int $targetId): string
    {
        $context = $this->context($observer, $targetId);
        $now = ($this->clock)();
        if (!$this->isInactive($context['owner'], $now)) { return 'active'; }
        $this->inspections->replace($observer->playerId, $targetId, $now->setTimezone(new \DateTimeZone('UTC'))->format('c'), $context['owner']->lastGameActionAt);
        return 'inactive';
    }

    /** Strict canonical identifier; parsing alone never grants access. */
    public static function parseSourceId(string $objectId): array
    {
        if (!preg_match('/\Aprobe-([1-9][0-9]*)-container-([^\x00-\x20\x7f\/]+)\z/D', $objectId, $matches)
            || strlen($matches[1]) > strlen((string) PHP_INT_MAX)
            || (strlen($matches[1]) === strlen((string) PHP_INT_MAX) && strcmp($matches[1], (string) PHP_INT_MAX) > 0)) {
            throw self::notFound();
        }
        return ['probeId' => (int) $matches[1], 'containerUid' => $matches[2]];
    }

    public static function sourceId(int $probeId, string $containerUid): string
    {
        $id = "probe-$probeId-container-$containerUid";
        self::parseSourceId($id);
        return $id;
    }

    /** Internal canonical pair, deliberately independent of knowledge/eligibility. */
    public function resolveSource(string $objectId): array
    {
        $identity = self::parseSourceId($objectId);
        $target = $this->probes->findById($identity['probeId']) ?? throw self::notFound();
        $container = $this->containers->findByUidForProbe($target->id, $identity['containerUid']) ?? throw self::notFound();
        return ['probe' => $target, 'container' => $container];
    }

    /** Re-read for every page, launch and settlement, including after rollback/retry.
     * $sourceActivityAt is the transfer's own immutable activity reference, when settling.
     * Returned data is INTERNAL; an API presenter must never serialize it wholesale.
     * This method does not clean up or throw after a cleanup that would then roll back.
     */
    public function requireSourceAccess(NeumannProbe $observer, string $objectId, ?string $sourceActivityAt = null, ?int $sourcePlayerId = null): array
    {
        $identity = self::parseSourceId($objectId);
        $source = $this->resolveSource($objectId);
        $context = $this->context($observer, $identity['probeId']);
        $owner = $context['owner'];
        if ($sourcePlayerId !== null && $sourcePlayerId !== $owner->id) { throw self::notFound(); }
        $knowledge = $this->inspections->findForPlayer($observer->playerId, [$identity['probeId']])[$identity['probeId']] ?? null;
        // A never-known storage must not reveal even its owner's activity state.
        if ($knowledge === null && $sourceActivityAt === null) { throw self::notFound(); }
        if (!$this->isInactive($owner, ($this->clock)())) {
            throw new MannyActionException(409, 'target_reactivated', 'Cette sonde est active. Son inventaire est inaccessible.');
        }
        if (($sourceActivityAt !== null && $sourceActivityAt !== $owner->lastGameActionAt)
            || ($knowledge !== null && $knowledge['observed_activity_at'] !== $owner->lastGameActionAt)) {
            throw new MannyActionException(409, 'inspection_required', 'Vous devez inspecter cette sonde à nouveau.');
        }
        if ($knowledge === null) { throw self::notFound(); }
        return $source + ['sourcePlayerId' => $owner->id, 'sourceActivityAt' => $owner->lastGameActionAt];
    }

    /** Optional explicit cleanup. V5 will couple transfer invalidation to its owning transaction.
     * No wake-up alert or reservation mutation belongs here.
     */
    public function forgetInspectionIfActivityMatches(int $playerId, int $targetId, string $observedActivityAt): bool
    {
        return $this->inspections->deleteIfActivityMatches($playerId, $targetId, $observedActivityAt);
    }

    /** Cargo classification only; availability and installed-item resolution remain stock checks. */
    public function assertCargoAllowed(array $resources, array $itemTypes): void
    {
        if (array_key_exists('deuterium', $resources)
            || array_intersect($itemTypes, ['manny', 'additional_container']) !== []) {
            throw new MannyActionException(422, 'protected_cargo', 'Vous ne pouvez prélever ni le deutérium en cuve, ni les Mannys, ni les containers eux-mêmes.');
        }
        if (array_diff(array_keys($resources), ['metals', 'ice', 'carbon_compounds']) !== []) {
            throw new MannyActionException(400, 'bad_request', 'Type de ressource inconnu.');
        }
    }

    private function context(NeumannProbe $observer, int $targetId): array
    {
        $current = $this->probes->findById($observer->id) ?? throw self::notFound();
        $target = $this->probes->findById($targetId) ?? throw self::notFound();
        if ($current->playerId !== $observer->playerId || $target->playerId === $current->playerId
            || !$current->currentSector->equals($target->currentSector)
            || !$this->isPresent($current) || !$this->isPresent($target)) { throw self::notFound(); }
        $owner = $this->players->findById($target->playerId) ?? throw self::notFound();
        return ['target' => $target, 'owner' => $owner];
    }

    private function isPresent(NeumannProbe $probe): bool
    {
        // Actor availability and movement visibility remain checked by the existing
        // inspection/transfer entry points. A terminal probe is never a valid source.
        return !in_array($probe->status, [ProbeStatus::Dead, ProbeStatus::TrappedByBlackHole], true);
    }

    /** Shared grouped-read policy. No authorization is inferred from an ID alone. */
    public function hasCurrentInspection(?string $activityAt, string $observedActivityAt): bool
    {
        return $activityAt === $observedActivityAt && $this->activityIsInactive($activityAt, ($this->clock)());
    }

    private function isInactive(Player $owner, \DateTimeImmutable $now): bool
    {
        return $this->activityIsInactive($owner->lastGameActionAt, $now);
    }

    private function activityIsInactive(?string $value, \DateTimeImmutable $now): bool
    {
        if ($value === null) { return false; }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:sP', $value);
        if ($date === false || $date->format('c') !== $value || !str_ends_with($value, '+00:00')) { return false; }
        return $now->getTimestamp() - $date->getTimestamp() > self::INACTIVITY_SECONDS;
    }

    private static function notFound(): MannyActionException
    {
        return new MannyActionException(404, 'not_found', 'Stockage introuvable.');
    }
}
