<?php

declare(strict_types=1);

namespace VonNeumannGame\Repository;

use PDO;

final class PlayerProbeInspectionRepository
{
    public function __construct(private readonly PDO $pdo) {}

    /** @return array<int,array> Indexed by target probe ID; no eligibility locks. */
    public function findForPlayer(int $playerId, array $probeIds): array
    {
        $result = [];
        foreach (array_chunk(array_values(array_unique($probeIds)), 200) as $chunk) {
            $marks = implode(',', array_fill(0, count($chunk), '?'));
            $query = $this->pdo->prepare("SELECT * FROM player_probe_inspections WHERE player_id=? AND probe_id IN ($marks)");
            $query->execute([$playerId, ...$chunk]);
            foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) { $result[(int) $row['probe_id']] = $row; }
        }
        return $result;
    }

    public function replace(int $playerId, int $probeId, string $inspectedAt, string $activityAt): void
    {
        $suffix = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
            ? ' ON DUPLICATE KEY UPDATE inspected_at=VALUES(inspected_at),observed_activity_at=VALUES(observed_activity_at)'
            : ' ON CONFLICT(player_id,probe_id) DO UPDATE SET inspected_at=excluded.inspected_at,observed_activity_at=excluded.observed_activity_at';
        $this->pdo->prepare('INSERT INTO player_probe_inspections(player_id,probe_id,inspected_at,observed_activity_at) VALUES(?,?,?,?)' . $suffix)
            ->execute([$playerId, $probeId, $inspectedAt, $activityAt]);
    }

    public function deleteIfActivityMatches(int $playerId, int $probeId, string $activityAt): bool
    {
        $query = $this->pdo->prepare('DELETE FROM player_probe_inspections WHERE player_id=? AND probe_id=? AND observed_activity_at=?');
        $query->execute([$playerId, $probeId, $activityAt]);
        return $query->rowCount() === 1;
    }
}
