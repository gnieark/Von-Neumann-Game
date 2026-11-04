<?php

declare(strict_types=1);

namespace VonNeumannGame\Repository;

use PDO;
use VonNeumannGame\Sector\SectorCoordinates;

/** Canonical SQL reads only; authorization and public presentation belong to the service. */
final class ProbeLootingStorageRepository
{
    public function __construct(private readonly PDO $pdo) {}

    private function presenceSelect(): string
    {
        return "SELECT p.*, m.acceleration_ends_at, m.cruise_ends_at, m.deceleration_ends_at,
            m.origin_x,m.origin_y,m.origin_z,m.target_x,m.target_y,m.target_z";
    }

    private function movementJoin(): string
    {
        return " LEFT JOIN probe_movements m ON m.id=(SELECT MAX(pm.id) FROM probe_movements pm
            WHERE pm.probe_id=p.id AND pm.status IN ('preparing','accelerating','cruising','decelerating'))";
    }

    public function presence(array $ids): array
    {
        $result = [];
        foreach (array_chunk(array_values(array_unique($ids)), 200) as $chunk) {
            $marks = implode(',', array_fill(0, count($chunk), '?'));
            $query = $this->pdo->prepare($this->presenceSelect() . ' FROM neumann_probes p' . $this->movementJoin() . " WHERE p.id IN ($marks)");
            $query->execute($chunk);
            foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) { $result[(int) $row['id']] = $row; }
        }
        return $result;
    }

    public function knownTargets(int $playerId, SectorCoordinates $sector): array
    {
        $query = $this->pdo->prepare($this->presenceSelect() . ', o.last_game_action_at, i.observed_activity_at
            FROM player_probe_inspections i JOIN neumann_probes p ON p.id=i.probe_id JOIN players o ON o.id=p.player_id'
            . $this->movementJoin() . ' WHERE i.player_id=? AND p.player_id<>? AND p.sector_x=? AND p.sector_y=? AND p.sector_z=? ORDER BY p.id');
        $query->execute([$playerId, $playerId, $sector->getX(), $sector->getY(), $sector->getZ()]);
        return $query->fetchAll(PDO::FETCH_ASSOC);
    }

    public function containersForProbes(array $ids): array
    {
        $rows = [];
        foreach (array_chunk(array_values($ids), 200) as $chunk) {
            $marks = implode(',', array_fill(0, count($chunk), '?'));
            $query = $this->pdo->prepare("SELECT id,probe_id,uid,label FROM storage_containers WHERE probe_id IN ($marks) ORDER BY probe_id,sort_order,id");
            $query->execute($chunk);
            array_push($rows, ...$query->fetchAll(PDO::FETCH_ASSOC));
        }
        return $rows;
    }

    public function inventoryRows(int $probeId, int $containerId, int $after, int $limit): array
    {
        $query = $this->pdo->prepare("SELECT resource_type,amount,reserved_amount FROM storage_container_resources
            WHERE container_id=? AND resource_type IN ('metals','ice','carbon_compounds') ORDER BY resource_type");
        $query->execute([$containerId]);
        $resources = $query->fetchAll(PDO::FETCH_ASSOC);
        $query = $this->pdo->prepare("SELECT id,uid,type,name,container_space,reserved_transfer_id,recipe,crafted_at,fabricator,
            crafted_by_manny_id,crafted_by_manny_name,capacity_bonus FROM probe_items
            WHERE probe_id=? AND storage_container_id=? AND id>? AND type NOT IN ('additional_container','manny') ORDER BY id LIMIT " . ($limit + 1));
        $query->execute([$probeId, $containerId, $after]);
        $items = $query->fetchAll(PDO::FETCH_ASSOC);
        $more = count($items) > $limit;
        if ($more) { array_pop($items); }
        return compact('resources', 'items', 'more');
    }
}
