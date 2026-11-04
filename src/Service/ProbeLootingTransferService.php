<?php

declare(strict_types=1);

namespace VonNeumannGame\Service;

use VonNeumannGame\Database\StorageTransaction;
use VonNeumannGame\Domain\Manny;
use VonNeumannGame\Domain\NeumannProbe;
use VonNeumannGame\Repository\{NeumannProbeRepository, PlayerRepository, ProbeLootingAlertDeliveryRepository, ProbeDamageWarningRepository};
use VonNeumannGame\Repository\Storage\{SectorStorageTransferRepository, StorageLockRepository, InventoryTransferRepositoryFactory};

/** Probe-specific policy; stock mutation still uses the ordinary inventory ports. */
final class ProbeLootingTransferService
{
    public function __construct(
        private readonly ProbeLootingAccessService $access,
        private readonly ProbeInspectionService $presence,
        private readonly NeumannProbeRepository $probes,
        private readonly PlayerRepository $players,
        private readonly StorageTransaction $transaction,
        private readonly StorageLockRepository $locks,
        private readonly SectorStorageTransferRepository $transfers,
        private readonly InventoryTransferRepositoryFactory $inventories,
        private readonly ProbeLootingAlertDeliveryRepository $deliveries,
        private readonly ProbeDamageWarningRepository $alerts,
    ) {}

    public function source(NeumannProbe $observer, Manny $manny, string $objectId, ?array $transfer = null): array
    {
        if ($transfer !== null) {
            $owner = $this->players->findById((int) $transfer['source_player_id']);
            if ($owner !== null && $owner->lastGameActionAt !== $transfer['source_activity_at']) {
                throw new MannyActionException(409, 'target_reactivated', 'La cible s’est réveillée. Vous devez l’inspecter à nouveau après son inactivité.');
            }
        }
        $source = $this->access->requireSourceAccess($observer, $objectId, $transfer['source_activity_at'] ?? null,
            isset($transfer['source_player_id']) ? (int) $transfer['source_player_id'] : null);
        $this->presence->target($observer, $manny, 'probe-' . $source['probe']->id, new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
        if ($transfer !== null && $source['container']->id !== (int) $transfer['external_storage_id']) {
            throw new MannyActionException(404, 'not_found', 'Le container source n’est plus disponible.');
        }
        return $source;
    }

    public function cargo(array $resources, array $types): void { $this->access->assertCargoAllowed($resources, $types); }

    public function names(NeumannProbe $observer, Manny $manny, NeumannProbe $target, array $items): array
    {
        return ['mannyName' => self::publicName($manny->name, 'Manny'), 'probeName' => self::publicName($observer->name, 'Sonde')] + ['targetName' => self::publicName($target->name, 'Sonde'),
            'items' => array_map(static fn(array $item): array => ['id' => $item['id'], 'type' => $item['type'],
                'name' => self::publicName($item['name'], 'Objet')], $items)];
    }

    /** Crossing ownership must not publish the previous owner's audit/provenance metadata. */
    public function transportedItems(array $items): array
    {
        foreach ($items as &$item) {
            $item['name'] = self::publicName($item['name'], 'Objet');
            $metadata = [];
            foreach (['recipe', 'craftedByMannyId', 'craftedByMannyName', 'fabricator'] as $key) {
                if (isset($item['metadata'][$key])) { $metadata[$key] = self::publicName((string) $item['metadata'][$key], $key === 'craftedByMannyName' ? 'Manny' : ''); }
            }
            $at = $item['metadata']['craftedAt'] ?? null;
            $date = is_string($at) ? \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:sP', $at) : false;
            if ($date !== false && $date->format('c') === $at) { $metadata['craftedAt'] = $at; }
            if (($item['metadata']['capacityBonus'] ?? 0) > 0) {
                $metadata += ['capacityBonus' => (float) $item['metadata']['capacityBonus'], 'capacityBonusUnit' => 'earth_container_equivalent'];
            }
            $item['metadata'] = $metadata;
        }
        unset($item);
        return $items;
    }

    private static function publicName(string $name, string $fallback): string
    {
        return preg_match('/-?\d+\s*[:;,]\s*-?\d+\s*[:;,]\s*-?\d+|-?\d+-\d+-\d+|-?\d+\s+-?\d+\s+-?\d+/', $name) ? $fallback : $name;
    }

    /** Call before constructing a refusal. An outer command/batch keeps its transaction ownership. */
    public function cleanSource(string $objectId): void
    {
        $identity = ProbeLootingAccessService::parseSourceId($objectId);
        $target = $this->probes->findById($identity['probeId']);
        if ($target !== null) { $this->cleanPlayer($target->playerId); }
    }

    public function cleanPlayer(int $playerId, int $limit = 100): int
    {
        return $this->transaction->run(function () use ($playerId, $limit): int {
            $owner = $this->players->findById($playerId);
            if ($owner === null) { return 0; }
            $now = gmdate('c'); $count = 0; $rows = []; $containerIds = [];
            foreach ($this->transfers->staleForSourcePlayer($playerId, $owner->lastGameActionAt, $limit) as $candidate) {
                $row = $this->locks->lock('transfer', (int) $candidate['id']);
                if ($row === null || $row['status'] !== 'queued' || $row['reservations_released_at'] !== null) { continue; }
                $rows[] = $row;
                array_push($containerIds, (int) $row['external_storage_id'], (int) $row['container_id']);
            }
            // Lock the whole bounded batch in one inventory order, never a later
            // transfer after taking an earlier transfer's container locks.
            sort($containerIds, SORT_NUMERIC);
            foreach (array_unique($containerIds) as $id) { $this->locks->lock('container', $id); }
            foreach ($rows as $row) {
                $this->transfers->invalidateQueued((int) $row['id'], 'target_reactivated', $now);
                $this->transfers->releaseInvalidatedOnce((int) $row['id'], $now, fn() => $this->release($row, $now));
                $count++;
            }
            return $count;
        });
    }

    /** Stable physical inventory order, including reciprocal transfers. No victim probe/player lock. */
    public function lockContainers(array $row): void
    {
        $ids = [(int) $row['external_storage_id'], (int) $row['container_id']];
        sort($ids, SORT_NUMERIC);
        foreach (array_unique($ids) as $id) { $this->locks->lock('container', $id); }
    }

    public function release(array $row, string $now): void
    {
        foreach (array_unique([(int) $row['external_storage_id'], (int) $row['container_id']]) as $id) {
            if ($this->locks->lock('container', $id) === null) {
                $this->transfers->releaseMissingContainer((int) $row['id'], $id);
            } else {
                $this->transfers->forgetMissingResourceClaims((int) $row['id'], $id);
                $this->inventories->create('container', $id)->release((int) $row['id'], 0, $now);
            }
        }
    }

    public function notify(array $row, array $plan, array $result, string $now): void
    {
        $target = $this->probes->findById((int) $row['source_probe_id']);
        if ($target === null) { return; }
        $names = $plan['probeLooting'];
        $success = $result['outcome'] === 'delivered';
        if (!$success && $result['outcome'] !== 'target_reactivated') { return; }
        $sector = $this->presence->observableSector($target, new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
        if ($sector === null) { return; }
        $key = 'transfer:' . $row['public_id'] . ':' . ($success ? 'succeeded' : 'target_reactivated');
        if ($success) {
            $goods = [];
            $labels = ['metals' => 'métaux', 'ice' => 'glace', 'carbon_compounds' => 'composés carbonés'];
            foreach ($result['delivered']['resources'] as $type => $amount) { $goods[] = $amount . ' ECE de ' . $labels[$type]; }
            foreach ($names['items'] as $item) { if (in_array($item['id'], $result['delivered']['itemIds'], true)) { $goods[] = $item['name'] . ' (' . $item['type'] . ', ' . $item['id'] . ')'; } }
            $message = 'La Manny « ' . $names['mannyName'] . ' », de la sonde « ' . $names['probeName'] . ' », a prélevé : ' . implode(', ', $goods) . '.';
            $recipients = [$target];
        } else {
            $message = 'La sonde « ' . $names['targetName'] . ' » est redevenue active. Ses inventaires ne sont plus disponibles.';
            $recipients = array_filter($this->probes->findObservableCandidatesBySector($sector),
                fn(NeumannProbe $probe): bool => $probe->playerId === (int) $row['player_id']
                    && $this->presence->visibleIn($probe, $sector, new \DateTimeImmutable('now', new \DateTimeZone('UTC'))));
        }
        foreach ($recipients as $probe) {
            $this->deliveries->deliverOnce($key, $probe->id, $now, fn() => $this->alerts->createProbeInspectionAlert(
                $probe->id, $sector, 'probe-' . ($success ? $row['probe_id'] : $target->id),
                $success ? $names['probeName'] : $names['targetName'], $message, $now));
        }
    }
}
