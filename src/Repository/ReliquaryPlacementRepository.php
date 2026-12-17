<?php

declare(strict_types=1);

namespace VonNeumannGame\Repository;

use PDO;
use VonNeumannGame\Sector\SectorCoordinates;

final class ReliquaryPlacementRepository
{
    public function __construct(private readonly PDO $pdo) {}

    /** @return \Generator<int, array{SectorCoordinates, int}> */
    public function exclusions(SectorCoordinates $center, int $radius, bool $lock): \Generator
    {
        $suffix = $lock && $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
        $tables = ['visited_sectors', 'others_visited_sectors', 'reliquary_worlds', 'neumann_probes', 'mannies',
            'detached_storage_containers', 'scut_relays', 'others_ships', 'others_auxiliaries', 'germination_depots',
            'others_projectiles', 'missile_launches', 'probe_movements', 'others_movements', 'asteroid_trajectories', 'sector_effects'];
        foreach ($tables as $table) {
            $margin = str_ends_with($table, 'visited_sectors') ? 2 : 0;
            $prefix = match ($table) {
                'probe_movements', 'others_movements' => 'target',
                'asteroid_trajectories' => 'current_sector',
                default => 'sector',
            };
            $range = $radius + $margin;
            $conditions = [];
            $params = [];
            foreach ($center->toArray() as $axis => $value) {
                $conditions[] = "{$prefix}_$axis BETWEEN ? AND ?";
                array_push($params, $value - $range, $value + $range);
            }
            if ($table === 'sector_effects') { $conditions[] = "status <> 'applied'"; }
            $stmt = $this->pdo->prepare("SELECT {$prefix}_x,{$prefix}_y,{$prefix}_z FROM $table WHERE " . implode(' AND ', $conditions) . $suffix);
            $stmt->execute($params);
            while ($row = $stmt->fetch(PDO::FETCH_NUM)) {
                $point = new SectorCoordinates(...array_map('intval', $row));
                yield [$point, $margin];
            }
        }
    }
}
