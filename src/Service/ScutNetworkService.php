<?php

declare(strict_types=1);

namespace VonNeumannGame\Service;

use VonNeumannGame\Domain\NeumannProbe;
use VonNeumannGame\Domain\ScutNetwork;
use VonNeumannGame\Domain\ScutRelay;
use VonNeumannGame\Repository\NeumannProbeRepository;
use VonNeumannGame\Repository\ProbeDamageWarningRepository;
use VonNeumannGame\Repository\ScutNetworkRepository;
use VonNeumannGame\Repository\ScutRelayRepository;
use VonNeumannGame\Sector\SectorCoordinates;
use VonNeumannGame\Sector\SectorGrid;

final class ScutNetworkService
{
    private readonly SectorGrid $grid;

    public function __construct(
        private readonly ScutRelayRepository $relays,
        private readonly ScutNetworkRepository $networks,
        private readonly NeumannProbeRepository $probes,
        private readonly ProbeDamageWarningRepository $alerts,
        ?SectorGrid $grid = null,
    ) {
        $this->grid = $grid ?? new SectorGrid();
    }

    public function createOffRelay(SectorCoordinates $sector, ?int $createdByProbeId = null): ScutRelay
    {
        return $this->relays->create($createdByProbeId, $sector);
    }

    public function relayById(int $id): ?ScutRelay
    {
        return $this->relays->findById($id);
    }

    /**
     * @return array<ScutRelay>
     */
    public function relaysInSector(SectorCoordinates $sector): array
    {
        return $this->relays->findBySector($sector);
    }

    public function turnOnRelay(int $relayId, ?string $requestedNetworkName = null): ScutRelay
    {
        return $this->relays->withActivationLock($relayId, function (?ScutRelay $relay) use ($requestedNetworkName): ScutRelay {
            if ($relay === null) {
                throw new MannyActionException(404, 'scut_relay_not_found', 'SCUT relay not found.');
            }

            return $this->activateRelay($relay, $requestedNetworkName);
        });
    }

    private function activateRelay(ScutRelay $relay, ?string $requestedNetworkName): ScutRelay
    {
        if ($relay->isOn()) {
            throw new MannyActionException(409, 'scut_relay_already_on', 'SCUT relay is already on.');
        }

        $now = gmdate('c');
        $relay->status = ScutRelay::STATUS_ON;
        $relay->activatedAt = $now;
        $relay->coveredSectors = $this->coverageFor($relay->sector);

        $candidateRelays = $this->relays->findOnRelaysCoveringSector($relay->sector);
        $candidateNetworkIds = array_values(array_unique(array_filter(
            array_map(static fn(ScutRelay $candidate): ?int => $candidate->networkId, $candidateRelays),
            static fn(?int $id): bool => $id !== null,
        )));

        if ($candidateNetworkIds === []) {
            $networkName = trim((string) $requestedNetworkName);
            if ($networkName === '') {
                $networkName = 'scut network';
            }
            $network = $this->networks->create($networkName, $relay->coveredSectors, $relay->activatedAt);
            $relay->networkId = $network->id;
            $this->relays->save($relay);

            return $this->relays->findById($relay->id) ?? $relay;
        }

        $networks = $this->networksByDominance($candidateNetworkIds);
        $dominant = $networks[0] ?? throw new \RuntimeException('SCUT network merge target missing.');
        $participants = count($networks) > 1 ? $this->probes->scutMergeParticipants($candidateNetworkIds) : [];
        foreach (array_slice($networks, 1) as $absorbed) {
            $this->relays->reassignNetwork($absorbed->id, $dominant->id);
            $this->networks->delete($absorbed->id);
        }

        $relay->networkId = $dominant->id;
        $this->relays->save($relay);
        // Coverage lives in scut_covered_sectors. Only the oldest activation needs carrying over.
        $dominant->createdAt = min($now, ...array_column($networks, 'createdAt'));
        $this->networks->save($dominant);
        if ($participants !== []) {
            $this->notifyMerge($participants, $networks, $relay->id, $now);
        }

        return $this->relays->findById($relay->id) ?? $relay;
    }

    public function installTransitBeacon(int $relayId): ScutRelay
    {
        $relay = $this->relays->findById($relayId)
            ?? throw new MannyActionException(404, 'scut_relay_not_found', 'SCUT relay not found.');
        if (!$relay->isOn()) {
            throw new MannyActionException(422, 'scut_relay_not_active', 'SCUT relay must be active before installing a transit beacon.');
        }
        if ($relay->isTransitBeacon) {
            throw new MannyActionException(409, 'scut_transit_beacon_already_installed', 'SCUT relay already has a transit beacon.');
        }

        $relay->isTransitBeacon = true;
        $this->relays->save($relay);

        return $this->relays->findById($relay->id) ?? $relay;
    }

    /**
     * @return array<ScutNetwork>
     */
    public function networksCoveringSector(SectorCoordinates $sector): array
    {
        $networkIds = array_values(array_unique(array_filter(
            array_map(
                static fn(ScutRelay $relay): ?int => $relay->networkId,
                $this->relays->findOnRelaysCoveringSector($sector),
            ),
            static fn(?int $id): bool => $id !== null,
        )));

        return $this->networks->findSummariesByIds($networkIds);
    }

    public function networkCoversSector(int $networkId, SectorCoordinates $sector): bool
    {
        foreach ($this->relays->findOnRelaysCoveringSector($sector) as $relay) {
            if ($relay->networkId === $networkId) {
                return true;
            }
        }

        return false;
    }

    public function canSectorsCommunicate(SectorCoordinates $a, SectorCoordinates $b): bool
    {
        if ($a->equals($b)) {
            return true;
        }

        $aNetworks = array_fill_keys(
            array_map(static fn(ScutNetwork $network): int => $network->id, $this->networksCoveringSector($a)),
            true,
        );
        foreach ($this->networksCoveringSector($b) as $network) {
            if (isset($aNetworks[$network->id])) {
                return true;
            }
        }

        return false;
    }

    /** @return list<int> */
    public function sharedActiveNetworkIds(SectorCoordinates $a, SectorCoordinates $b): array
    {
        $aNetworkIds = array_fill_keys(
            array_map(static fn(ScutNetwork $network): int => $network->id, $this->networksCoveringSector($a)),
            true,
        );
        $shared = [];
        foreach ($this->networksCoveringSector($b) as $network) {
            if (isset($aNetworkIds[$network->id])) {
                $shared[] = $network->id;
            }
        }
        sort($shared);

        return $shared;
    }

    public function hasTransitBeaconCorridor(SectorCoordinates $a, SectorCoordinates $b): bool
    {
        if ($a->equals($b)) {
            return true;
        }

        $originNetworkIds = $this->transitBeaconNetworkIdsInSector($a);
        if ($originNetworkIds === []) {
            return false;
        }

        foreach (array_keys($this->transitBeaconNetworkIdsInSector($b)) as $networkId) {
            if (isset($originNetworkIds[$networkId])) {
                return true;
            }
        }

        return false;
    }

    public function networkById(int $id): ?ScutNetwork
    {
        return $this->networks->findById($id);
    }

    public function networkSummaryById(int $id): ?ScutNetwork
    {
        return $this->networks->findSummaryById($id);
    }

    public function coveredSectorCount(int $networkId): int
    {
        return $this->networks->countCoveredSectors($networkId);
    }

    public function deleteRelay(int $id): void
    {
        $this->relays->delete($id);
    }

    /**
     * @return array<ScutRelay>
     */
    public function relaysForNetwork(int $networkId): array
    {
        return $this->relays->findByNetworkId($networkId);
    }

    /**
     * @return array<ScutRelay>
     */
    public function relaySummariesForNetwork(int $networkId): array
    {
        return $this->relays->findSummariesByNetworkId($networkId);
    }

    /**
     * @return array<NeumannProbe>
     */
    public function probesCoveredByNetwork(int $networkId): array
    {
        return $this->networks->findSummaryById($networkId) === null
            ? []
            : $this->probes->findCoveredByScutNetworkId($networkId);
    }

    /**
     * @return array<array{x:int,y:int,z:int}>
     */
    private function coverageFor(SectorCoordinates $sector): array
    {
        return array_map(
            static fn(SectorCoordinates $covered): array => $covered->toArray(),
            $this->grid->getSectorsWithinDistance($sector, ScutRelay::RADIUS_SECTORS),
        );
    }

    /**
     * @return array<int, true>
     */
    private function transitBeaconNetworkIdsInSector(SectorCoordinates $sector): array
    {
        $networkIds = [];
        foreach ($this->relays->findBySector($sector) as $relay) {
            if ($relay->isOn() && $relay->isTransitBeacon && $relay->networkId !== null) {
                $networkIds[$relay->networkId] = true;
            }
        }

        return $networkIds;
    }

    /**
     * @param list<int> $networkIds
     * @return list<ScutNetwork>
     */
    private function networksByDominance(array $networkIds): array
    {
        $relayCounts = [];
        foreach ($this->relays->findSummariesByNetworkIds($networkIds) as $relay) {
            if ($relay->networkId !== null) {
                $relayCounts[$relay->networkId] = ($relayCounts[$relay->networkId] ?? 0) + 1;
            }
        }

        $networks = $this->networks->findSummariesByIds($networkIds);
        usort(
            $networks,
            static fn(ScutNetwork $a, ScutNetwork $b): int => [-(int) ($relayCounts[$a->id] ?? 0), $a->createdAt, $a->id]
                <=> [-(int) ($relayCounts[$b->id] ?? 0), $b->createdAt, $b->id],
        );
        return $networks;
    }

    /**
     * @param array<int, array{name:string, sector:SectorCoordinates, networks:array<int,true>}> $participants
     * @param non-empty-list<ScutNetwork> $networks
     */
    private function notifyMerge(array $participants, array $networks, int $relayId, string $now): void
    {
        $counts = array_count_values(array_column($networks, 'name'));
        $labels = array_map(
            static fn(ScutNetwork $network): string => $counts[$network->name] > 1
                ? $network->name . ' #' . $network->id
                : $network->name,
            $networks,
        );
        $dominant = array_shift($labels);

        // Identical memberships share a contact list. The query orders memberships by network id.
        $groups = [];
        foreach ($participants as $probeId => $member) {
            $key = implode(',', array_keys($member['networks']));
            $groups[$key]['networks'] = $member['networks'];
            $groups[$key]['recipients'][$probeId] = $member['sector'];
        }
        foreach ($groups as $group) {
            $contacts = [];
            foreach ($participants as $other) {
                if (array_intersect_key($group['networks'], $other['networks']) === []) {
                    $contacts[] = $other['name'];
                }
            }
            sort($contacts, SORT_NATURAL | SORT_FLAG_CASE);
            $this->alerts->createScutMergeAlerts($group['recipients'], $relayId, $dominant, $labels, $contacts, $now);
        }
    }
}
