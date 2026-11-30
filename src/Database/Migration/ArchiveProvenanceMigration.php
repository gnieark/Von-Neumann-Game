<?php
declare(strict_types=1);

namespace VonNeumannGame\Database\Migration;

use PDO;
use VonNeumannGame\Domain\ProbeItem;
use VonNeumannGame\Sector\SectorCoordinates;
use VonNeumannGame\Sector\SectorDriftingItem;
use VonNeumannGame\Sector\SectorFileRepository;

/** Offline, explicit migration. No inference is performed by the running game. */
final class ArchiveProvenanceMigration
{
    private array $missions;
    private array $issues = [];
    private array $assignments = [];
    private array $changes = [];
    private array $deposits = [];
    private array $inferences = [];
    private array $approximations = [];

    public function __construct(private readonly PDO $pdo, private readonly string $universePath, private readonly array $overrides = [], private readonly float $minimumHabitability = 0.5, private readonly bool $assignNearest = false) {}

    public function plan(): array
    {
        $this->issues = $this->assignments = $this->changes = $this->deposits = $this->inferences = $this->approximations = [];
        $this->missions = $this->pdo->query("SELECT * FROM probe_missions WHERE type='first_contact.oracle' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($this->missions as &$mission) { $mission['metadata'] = json_decode($mission['metadata_json'], true, 512, JSON_THROW_ON_ERROR); }
        unset($mission);
        $seen = [];
        foreach ($this->missions as $mission) {
            $key = $mission['player_id'] . ':' . ($mission['metadata']['planetId'] ?? '');
            if (isset($seen[$key])) { $this->issues[] = ['reason' => 'Multiple Oracle missions for one player and planet', 'missionIds' => [$seen[$key], $mission['id']]]; }
            $seen[$key] = $mission['id'];
        }
        // Finish/recall these with the old code before stopping writers. Their snapshots
        // must not be interpreted with partially migrated sector identities.
        foreach ([
            'scheduled_events' => "SELECT id FROM scheduled_events WHERE status IN ('pending','running','failed') AND payload_json LIKE '%biological_archive%'",
            'sector_effects' => "SELECT id FROM sector_effects WHERE status <> 'applied' AND payload_json LIKE '%biological_archive%'",
            'asteroid_trajectories' => "SELECT id FROM asteroid_trajectories WHERE status IN ('accelerating','coasting','crossing_sector','orbiting_black_hole') AND attachments_snapshot_json LIKE '%biological_archive%'",
        ] as $table => $sql) {
            foreach ($this->pdo->query($sql)->fetchAll(PDO::FETCH_COLUMN) as $id) {
                $this->issues[] = ['reason' => 'Drain archive tasks/effects before migration', 'id' => $id, 'table' => $table];
            }
        }

        $sources = [
            ['probe_items', 'uid', 'audit_metadata_json', 'probe_id'],
            ['detached_storage_container_items', 'uid', 'audit_metadata_json', null],
            ['manny_task_consumed_items', 'uid', 'metadata_json', null],
            ['germination_depot_items', 'public_id', 'metadata_json', null],
            ['others_inventory_items', 'public_id', 'metadata_json', null],
        ];
        foreach ($sources as [$table, $uidColumn, $metadataColumn, $probeColumn]) {
            foreach ($this->pdo->query("SELECT * FROM $table WHERE type='biological_archive' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $metadata = json_decode($row[$metadataColumn], true, 512, JSON_THROW_ON_ERROR);
                $uid = $row[$uidColumn];
                $container = null;
                $probeId = $probeColumn === null ? null : (int) $row[$probeColumn];
                if ($table === 'detached_storage_container_items') {
                    $q = $this->pdo->prepare('SELECT * FROM detached_storage_containers WHERE object_id=?');
                    $q->execute([$row['container_object_id']]);
                    $container = $q->fetch(PDO::FETCH_ASSOC);
                    $probeId = isset($container['origin_probe_id']) ? (int) $container['origin_probe_id'] : null;
                }
                $origin = $metadata['originPlanetId'] ?? $this->overrides['items'][$uid] ?? $this->inferItem($uid, $metadata, $probeId);
                if ($origin === null && $this->assignNearest) {
                    $origin = $this->approximateItem($uid, $metadata, $probeId, $container ?: null);
                }
                if (!$this->validOrigin($origin)) {
                    $this->issues[] = ['reason' => 'Unresolved archive origin', 'table' => $table, 'uid' => $uid];
                    continue;
                }
                if (isset($this->assignments[$uid]) && $this->assignments[$uid] !== $origin) { throw new \RuntimeException('Conflicting archive origins for ' . $uid); }
                $this->assignments[$uid] = $origin;
                $metadata['originPlanetId'] = $origin;
                $this->change($table, 'id', $row['id'], $metadataColumn, $row[$metadataColumn], $this->json($metadata));
                if ($container !== null && $container['mode'] === 'dropped_on_planet') {
                    $this->deposits[] = ['uid' => $uid, 'origin' => $origin, 'container' => $container];
                }
            }
        }

        $files = [];
        $directory = rtrim($this->universePath, '/') . '/sectors';
        if (!is_dir($directory)) { $this->issues[] = ['reason' => 'Universe sectors directory is missing']; }
        else {
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $file) {
                if ($file->getExtension() !== 'json') { continue; }
                if ($file->isLink()) { throw new \RuntimeException('Sector migration does not follow symlinks.'); }
                $before = file_get_contents($file->getPathname());
                if (!str_contains($before, 'biological_archive')) { continue; }
                $data = json_decode($before, true, 512, JSON_THROW_ON_ERROR);
                $changed = false;
                foreach ($data['objects'] as &$object) {
                    if (($object['itemType'] ?? null) !== ProbeItem::TYPE_BIOLOGICAL_ARCHIVE) { continue; }
                    $key = substr($file->getPathname(), strlen(rtrim($this->universePath, '/')) + 1) . '#' . $object['id'];
                    $origin = $object['originPlanetId'] ?? $this->overrides['drifting'][$key] ?? null;
                    if ($origin === null && $this->assignNearest) {
                        $origin = $this->nearestOrigin(['key' => $key, 'quantity' => $object['quantity'] ?? null],
                            [['sector' => $data['coordinates'], 'basis' => 'drifting_sector']], null, null, null);
                    }
                    if (!$this->validOrigin($origin)) {
                        // A drifting pile might have been jettisoned from another world.
                        // A nearby Oracle planet alone is not sufficient proof.
                        $this->issues[] = ['reason' => 'Explicit assignment required for legacy drifting archives', 'key' => $key];
                        continue;
                    }
                    $id = SectorDriftingItem::objectIdForItemType(ProbeItem::TYPE_BIOLOGICAL_ARCHIVE, $origin);
                    $changed = $changed || ($object['originPlanetId'] ?? null) !== $origin || $object['id'] !== $id;
                    $object['originPlanetId'] = $origin;
                    $object['id'] = $id;
                }
                unset($object);
                if ($changed) {
                    $ids = array_column($data['objects'], 'id');
                    if (count($ids) !== count(array_unique($ids))) { $this->issues[] = ['reason' => 'Sector object identity collision', 'file' => $file->getPathname()]; continue; }
                    $files[] = ['path' => $file->getPathname(), 'before' => $before, 'after' => $this->json($data)];
                }
            }
        }
        $this->repairActiveProgress();
        return ['format' => 'archive-provenance-v1', 'issues' => $this->issues, 'assignments' => $this->assignments,
            'inferences' => $this->inferences, 'approximations' => $this->approximations, 'sql' => $this->changes, 'files' => $files];
    }

    /** Explicit operator-approved approximation, never used by the running game. */
    private function approximateItem(string $uid, array $metadata, ?int $probeId, ?array $container): ?string
    {
        $probeIds = $probeId === null ? [] : [$probeId];
        if (isset($metadata['recoveredByMannyId'])) {
            $q = $this->pdo->prepare('SELECT probe_id FROM mannies WHERE uid=?');
            $q->execute([$metadata['recoveredByMannyId']]);
            $collectorProbe = $q->fetchColumn();
            if ($collectorProbe) { $probeIds[] = (int) $collectorProbe; }
        }
        $playerId = isset($container['owner_player_id']) ? (int) $container['owner_player_id'] : null;
        $historical = $current = [];
        $at = $metadata['recoveredAt'] ?? null;
        foreach (array_unique($probeIds) as $id) {
            $q = $this->pdo->prepare('SELECT * FROM neumann_probes WHERE id=?');
            $q->execute([$id]);
            $probe = $q->fetch(PDO::FETCH_ASSOC);
            if ($probe) {
                $playerId ??= (int) $probe['player_id'];
                $current[] = ['sector' => ['x' => (int) $probe['sector_x'], 'y' => (int) $probe['sector_y'], 'z' => (int) $probe['sector_z']], 'basis' => 'current_probe_sector', 'probeId' => $id];
            }
            if ($at === null) { continue; }
            $q = $this->pdo->prepare("SELECT * FROM probe_movements WHERE probe_id=? AND status='arrived' AND arrival_at<=? ORDER BY arrival_at DESC,id DESC LIMIT 1");
            $q->execute([$id, $at]);
            $arrival = $q->fetch(PDO::FETCH_ASSOC);
            if ($arrival) {
                $historical[] = ['sector' => ['x' => (int) $arrival['target_x'], 'y' => (int) $arrival['target_y'], 'z' => (int) $arrival['target_z']],
                    'basis' => 'last_arrival_before_recovery', 'probeId' => $id, 'movementId' => $arrival['id']];
            }
        }
        // A container is a better last-resort location than its carrier's current position.
        if ($container !== null) {
            $current = [['sector' => ['x' => (int) $container['sector_x'], 'y' => (int) $container['sector_y'], 'z' => (int) $container['sector_z']], 'basis' => 'container_sector']];
        }
        return $this->nearestOrigin(['uid' => $uid, 'recoveredAt' => $at], $historical ?: $current, $playerId, $at,
            ($container['mode'] ?? null) === 'dropped_on_planet' ? $container['target_object_id'] : null);
    }

    private function nearestOrigin(array $identity, array $references, ?int $playerId, ?string $at, ?string $excludedPlanet): ?string
    {
        if ($references === []) { return null; }
        $candidates = array_filter($this->missions, fn(array $m): bool =>
            $this->validOrigin($m['metadata']['planetId'] ?? null)
            && $m['metadata']['planetId'] !== $excludedPlanet
            && ($at === null || $m['created_at'] <= $at));
        $owned = $playerId === null ? [] : array_filter($candidates, fn(array $m): bool => (int) $m['player_id'] === $playerId);
        $scope = $owned === [] ? 'all_players' : 'owner';
        $candidates = $owned ?: $candidates;
        $ranked = [];
        $grid = new \VonNeumannGame\Sector\SectorGrid();
        foreach ($candidates as $mission) {
            $s = $mission['metadata']['sector'];
            $destination = new SectorCoordinates((int) $s['x'], (int) $s['y'], (int) $s['z']);
            foreach ($references as $reference) {
                $r = $reference['sector'];
                $distance = $grid->getDistance(new SectorCoordinates((int) $r['x'], (int) $r['y'], (int) $r['z']), $destination);
                $ranked[] = ['missionId' => (int) $mission['id'], 'originPlanetId' => $mission['metadata']['planetId'], 'distance' => $distance, 'reference' => $reference];
            }
        }
        usort($ranked, fn(array $a, array $b): int => [$a['distance'], $a['missionId']] <=> [$b['distance'], $b['missionId']]);
        if ($ranked === []) { return null; }
        $best = $ranked[0];
        $ties = array_values(array_unique(array_column(array_filter($ranked, fn(array $r): bool => $r['distance'] === $best['distance']), 'originPlanetId')));
        $this->approximations[] = $identity + $best + ['candidateScope' => $scope, 'equallyNearOrigins' => $ties];
        return $best['originPlanetId'];
    }

    private function validOrigin(mixed $origin): bool
    {
        // A verified explicit assignment may refer to a world whose first player
        // account (and mission rows) was deleted. Runtime will report unmatched.
        return is_string($origin) && trim($origin) !== '' && strlen($origin) <= 255;
    }

    private function inferItem(string $uid, array $metadata, ?int $probeId): ?string
    {
        if ($probeId === null || ($metadata['source'] ?? null) !== 'salvaged_drifting_item'
            || !isset($metadata['recoveredByMannyId'], $metadata['recoveredAt'])) { return null; }
        $q = $this->pdo->prepare('SELECT m.probe_id,p.player_id FROM mannies m JOIN neumann_probes p ON p.id=m.probe_id WHERE m.uid=?');
        $q->execute([$metadata['recoveredByMannyId']]);
        $actor = $q->fetch(PDO::FETCH_ASSOC);
        if (!$actor || (int) $actor['probe_id'] !== $probeId) { return null; }
        $at = $metadata['recoveredAt'];
        $q = $this->pdo->prepare("SELECT * FROM probe_movements WHERE probe_id=? AND status='arrived' AND arrival_at<=? ORDER BY arrival_at DESC LIMIT 1");
        $q->execute([$probeId, $at]);
        $arrival = $q->fetch(PDO::FETCH_ASSOC);
        if (!$arrival) { return null; }
        $q = $this->pdo->prepare("SELECT COUNT(*) FROM probe_movements WHERE probe_id=? AND started_at>=? AND started_at<=? AND status<>'cancelled' AND id<>?");
        $q->execute([$probeId, $arrival['arrival_at'], $at, $arrival['id']]);
        if ((int) $q->fetchColumn() !== 0) { return null; }
        $matches = [];
        foreach ($this->missions as $mission) {
            $sector = $mission['metadata']['sector'];
            if ((int) $mission['player_id'] !== (int) $actor['player_id'] || $mission['created_at'] > $at
                || (int) $sector['x'] !== (int) $arrival['target_x'] || (int) $sector['y'] !== (int) $arrival['target_y'] || (int) $sector['z'] !== (int) $arrival['target_z']) { continue; }
            $q = $this->pdo->prepare("SELECT COUNT(*) FROM probe_messages WHERE sender_type='planet' AND sender_id=? AND recipient_probe_id=? AND created_at<=? AND body LIKE 'To you, listening to this.%'");
            $q->execute([$mission['metadata']['planetId'], $probeId, $at]);
            if ((int) $q->fetchColumn() === 1) { $matches[] = $mission; }
        }
        if (count($matches) !== 1) { return null; }
        $this->inferences[] = ['uid' => $uid, 'missionId' => $matches[0]['id'], 'probeId' => $probeId, 'movementId' => $arrival['id'], 'recoveredAt' => $at];
        return $matches[0]['metadata']['planetId'];
    }

    private function repairActiveProgress(): void
    {
        $repository = new SectorFileRepository($this->universePath);
        foreach ($this->missions as $mission) {
            $metadata = $mission['metadata'];
            // Acquired Oracles and failed/abandoned missions retain their history.
            if ($mission['status'] !== 'active') {
                $metadata['deliveredBiologicalArchives'] ??= 0;
                $metadata['deliveredArchiveUids'] ??= [];
            } else {
                $uids = array_fill_keys($metadata['deliveredArchiveUids'] ?? [], true);
                if (!isset($metadata['deliveredArchiveUids']) && (int) ($metadata['deliveredBiologicalArchives'] ?? 0) > 0
                    && !$this->hasHistoricalDeliveryEvidence($mission)) {
                    $this->issues[] = ['reason' => 'Historical mission credit lacks surviving delivery evidence; manual review required', 'missionId' => $mission['id']];
                    continue;
                }
                $last = null;
                foreach ($this->deposits as $deposit) {
                    $c = $deposit['container'];
                    if ((int) $c['owner_player_id'] !== (int) $mission['player_id'] || $deposit['origin'] !== $metadata['planetId']) { continue; }
                    if ($c['target_object_id'] === $metadata['planetId']) {
                        $this->issues[] = ['reason' => 'Historical delivery to requesting planet requires manual review', 'missionId' => $mission['id']]; continue;
                    }
                    $coordinates = new SectorCoordinates((int) $c['sector_x'], (int) $c['sector_y'], (int) $c['sector_z']);
                    $path = $repository->getPath($coordinates);
                    if (!is_file($path)) { $this->issues[] = ['reason' => 'Delivery destination sector missing', 'container' => $c['object_id']]; continue; }
                    $descriptor = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
                    $planets = $this->findPlanets($descriptor['objects'], $c['target_object_id']);
                    if (count($planets) !== 1 || (float) ($planets[0]['habitabilityScore'] ?? 0) <= $this->minimumHabitability) {
                        $this->issues[] = ['reason' => 'Historical delivery destination is not admissible', 'container' => $c['object_id']]; continue;
                    }
                    $uids[$deposit['uid']] = true;
                    $last = $c;
                }
                $metadata['deliveredArchiveUids'] = array_slice(array_keys($uids), 0, 2);
                $metadata['deliveredBiologicalArchives'] = count($metadata['deliveredArchiveUids']);
                if ($uids === []) { unset($metadata['destinationPlanetId'], $metadata['destinationSector']); }
                if ($last !== null) {
                    $metadata['destinationPlanetId'] = $last['target_object_id'];
                    $metadata['destinationSector'] = ['x' => (int) $last['sector_x'], 'y' => (int) $last['sector_y'], 'z' => (int) $last['sector_z']];
                }
            }
            $this->change('probe_missions', 'id', $mission['id'], 'metadata_json', $mission['metadata_json'], $this->json($metadata));
        }
    }

    private function findPlanets(array $data, string $id): array
    {
        if (($data['id'] ?? null) === $id && ($data['type'] ?? null) === 'planet') { return [$data]; }
        $matches = [];
        foreach ($data as $value) { if (is_array($value)) { array_push($matches, ...$this->findPlanets($value, $id)); } }
        return $matches;
    }

    private function hasHistoricalDeliveryEvidence(array $mission): bool
    {
        $metadata = $mission['metadata'];
        $player = (new \VonNeumannGame\Repository\PlayerRepository($this->pdo))->findById((int) $mission['player_id']);
        $s = $metadata['sector'];
        $relative = (new \VonNeumannGame\Sector\PlayerReferenceFrame($player->homeSector))->globalToRelative(new SectorCoordinates((int) $s['x'], (int) $s['y'], (int) $s['z']));
        $needle = sprintf('relative sector (%d, %d, %d)', $relative['x'], $relative['y'], $relative['z']);
        $q = $this->pdo->prepare("SELECT a.object_id FROM probe_damage_warnings a JOIN neumann_probes p ON p.id=a.probe_id WHERE p.player_id=? AND a.container_id='oracle_mission' AND a.created_at>=? AND a.created_at<=? AND a.message LIKE ?");
        $q->execute([$mission['player_id'], $mission['created_at'], $mission['updated_at'], '%' . $needle . '%']);
        $alerts = $q->fetchAll(PDO::FETCH_COLUMN);
        if ($alerts === []) { return false; }
        $containers = array_fill_keys(array_map(fn(array $d): string => $d['container']['object_id'], $this->deposits), true);
        foreach ($alerts as $id) { if (!isset($containers[$id])) { return false; } }
        return true;
    }

    private function change(string $table, string $key, mixed $id, string $column, string $before, string $after): void
    {
        if (json_decode($before, true, 512, JSON_THROW_ON_ERROR) === json_decode($after, true, 512, JSON_THROW_ON_ERROR)) { return; }
        $this->changes[] = compact('table', 'key', 'id', 'column', 'before', 'after');
    }

    private function json(array $value): string { return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR); }

    /** Requires stopped API/workers and a saved plan backup. Never accept plans from untrusted sources. */
    public function apply(array $plan): void
    {
        $this->validatePlan($plan);
        if ($plan['issues'] !== []) { throw new \RuntimeException('Unresolved provenance or migration prerequisites; no changes applied.'); }
        $written = [];
        $this->pdo->beginTransaction();
        try {
            foreach ($plan['sql'] as $change) {
                ['table' => $table, 'key' => $key, 'column' => $column] = $change;
                $q = $this->pdo->prepare("SELECT $column FROM $table WHERE $key=?" . ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : ''));
                $q->execute([$change['id']]);
                if ($q->fetchColumn() !== $change['before']) { throw new \RuntimeException('SQL state changed since planning.'); }
                $q = $this->pdo->prepare("UPDATE $table SET $column=? WHERE $key=?");
                $q->execute([$change['after'], $change['id']]);
            }
            foreach ($plan['files'] as $file) {
                if (file_get_contents($file['path']) !== $file['before']) { throw new \RuntimeException('Sector changed since planning.'); }
                $this->writeFile($file['path'], $file['after']);
                $written[] = $file;
            }
            $this->pdo->commit();
        } catch (\Throwable $error) {
            if ($this->pdo->inTransaction()) { $this->pdo->rollBack(); }
            foreach (array_reverse($written) as $file) { $this->writeFile($file['path'], $file['before']); }
            throw $error;
        }
    }

    private function writeFile(string $path, string $contents): void
    {
        MaintenanceFiles::write($path, $contents);
    }

    /** Builds an exact rollback, also after a crash between filesystem and SQL commit. */
    public function rollbackPlan(array $backup): array
    {
        $this->validatePlan($backup);
        $plan = ['format' => 'archive-provenance-v1', 'issues' => [], 'sql' => [], 'files' => []];
        foreach ($backup['sql'] as $change) {
            $q = $this->pdo->prepare("SELECT {$change['column']} FROM {$change['table']} WHERE id=?");
            $q->execute([$change['id']]);
            $current = $q->fetchColumn();
            if ($current === $change['before']) { continue; }
            if ($current !== $change['after']) { throw new \RuntimeException('SQL state changed after migration; refusing rollback.'); }
            $plan['sql'][] = array_replace($change, ['before' => $change['after'], 'after' => $change['before']]);
        }
        foreach ($backup['files'] as $file) {
            $current = file_get_contents($file['path']);
            if ($current === $file['before']) { continue; }
            if ($current !== $file['after']) { throw new \RuntimeException('Sector changed after migration; refusing rollback.'); }
            $plan['files'][] = array_replace($file, ['before' => $file['after'], 'after' => $file['before']]);
        }
        return $plan;
    }

    private function validatePlan(array $plan): void
    {
        if (($plan['format'] ?? null) !== 'archive-provenance-v1') { throw new \RuntimeException('Invalid archive migration plan.'); }
        $columns = ['probe_items' => 'audit_metadata_json', 'detached_storage_container_items' => 'audit_metadata_json',
            'manny_task_consumed_items' => 'metadata_json', 'germination_depot_items' => 'metadata_json',
            'others_inventory_items' => 'metadata_json', 'probe_missions' => 'metadata_json'];
        foreach ($plan['sql'] as $change) {
            if (($columns[$change['table']] ?? null) !== $change['column'] || $change['key'] !== 'id') { throw new \RuntimeException('Invalid SQL migration target.'); }
        }
        $root = realpath($this->universePath);
        foreach ($plan['files'] as $file) {
            $path = realpath($file['path']);
            if ($root === false || $path === false || !str_starts_with($path, $root . '/sectors/') || is_link($file['path'])) { throw new \RuntimeException('Invalid sector migration target.'); }
        }
    }
}
