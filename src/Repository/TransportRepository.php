<?php

declare(strict_types=1);

namespace VonNeumannGame\Repository;

use PDO;
use VonNeumannGame\Database\StorageTransaction;
use VonNeumannGame\Domain\ScheduledEvent;
use VonNeumannGame\Sector\{SectorCoordinates, SectorService};

/** All changes of custody and risk decisions serialize on the delivery. */
final class TransportRepository
{
    private readonly string $lock;

    public function __construct(private readonly PDO $pdo)
    {
        $this->lock = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
    }

    private function query(string $sql, array $params = []): \PDOStatement
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    }

    public static function sector(array $row): SectorCoordinates
    {
        return new SectorCoordinates((int)$row['sector_x'], (int)$row['sector_y'], (int)$row['sector_z']);
    }

    private function schedule(int $stay, int $revision, int $milestone, int $at): void
    {
        (new ScheduledEventRepository($this->pdo))->schedule('reliquary.transport_risk', 'transport_stay', $stay,
            gmdate('c', $at), compact('revision', 'milestone'));
    }

    public function custody(int $id, ?int $probeId, int $now, bool $close = false): void
    {
        $stay = $this->query('SELECT * FROM reliquary_transport_stays WHERE current_delivery=?'.$this->lock, [$id])->fetch();
        $probe = $probeId ? $this->query('SELECT * FROM neumann_probes WHERE id=?', [$probeId])->fetch() : null;
        if ($stay) {
            $changed = $probe && self::sector($probe)->toArray() !== self::sector($stay)->toArray();
            if ($close || $changed || !$probe) {
                $elapsed = $stay['started_at'] === null ? 0 : max(0, $now - (int)$stay['started_at']);
                $this->query('UPDATE reliquary_transport_stays SET elapsed=elapsed+?,started_at=NULL,probe_id=NULL,
                    current_delivery=?,revision=revision+1 WHERE id=?', [$elapsed, ($close || $changed) ? null : $id, $stay['id']]);
                $stay = null;
            }
        }
        if (!$probe || $close) { return; }
        $sector = self::sector($probe);
        if ((new ReliquaryRepository($this->pdo))->destination($id)->toArray() === $sector->toArray()) { return; }
        if (!$stay) {
            $this->query('INSERT INTO reliquary_transport_stays(delivery_id,current_delivery,sector_x,sector_y,sector_z,probe_id,started_at,seed)
                VALUES(?,?,?,?,?,?,?,?)', [$id,$id,...array_values($sector->toArray()),$probeId,$now,bin2hex(random_bytes(32))]);
            $this->schedule((int)$this->pdo->lastInsertId(), 1, 1, $now);
        } elseif ((int)$stay['probe_id'] !== $probeId) {
            $this->query('UPDATE reliquary_transport_stays SET probe_id=?,started_at=COALESCE(started_at,?),revision=revision+1 WHERE id=?',
                [$probeId,$now,$stay['id']]);
            if (!$stay['engaged'] && $stay['milestone'] < 3) {
                $this->schedule((int)$stay['id'], $stay['revision'] + 1, $stay['milestone'] + 1, $now);
            }
        }
    }

    public function movedContainer(string $containerId, SectorCoordinates $sector): void
    {
        $rows = $this->query("SELECT s.* FROM detached_storage_container_items i JOIN reliquary_deliveries d ON i.uid=d.item_uid
            JOIN reliquary_transport_stays s ON s.current_delivery=d.id WHERE i.container_object_id=? AND i.type='ancestral_reliquary'
            AND d.status='active'".$this->lock, [$containerId])->fetchAll();
        foreach ($rows as $stay) {
            if (self::sector($stay)->toArray() !== $sector->toArray()) {
                $this->custody((int)$stay['delivery_id'],null,time(),true);
            }
        }
    }

    public function movement(int $probeId, int $at, bool $arrival): void
    {
        $rows = $this->query("SELECT d.id FROM reliquary_deliveries d JOIN probe_items i ON i.uid=d.item_uid
            WHERE i.probe_id=? AND d.status='active' ORDER BY d.id".$this->lock, [$probeId])->fetchAll();
        foreach ($rows as $row) {
            $this->custody((int)$row['id'], $arrival ? $probeId : null, $at, !$arrival);
        }
    }

    public function activate(int $now): int
    {
        return (new StorageTransaction($this->pdo))->run(function () use ($now) {
            $rows = $this->query("SELECT d.id,i.probe_id FROM reliquary_deliveries d JOIN probe_items i ON i.uid=d.item_uid
                WHERE d.status='active' AND NOT EXISTS (
                    SELECT 1 FROM reliquary_transport_stays s WHERE s.current_delivery=d.id AND
                    (s.milestone>0 OR EXISTS (SELECT 1 FROM scheduled_events e WHERE e.entity_type='transport_stay'
                        AND e.entity_id=s.id AND e.status IN ('pending','running'))))".$this->lock)->fetchAll();
            foreach ($rows as $row) {
                $this->custody((int)$row['id'], null, $now, true);
                $this->custody((int)$row['id'], (int)$row['probe_id'], $now);
            }
            return count($rows);
        });
    }

    public function eligible(array $stay, int $now, int $cooldown, int $except = 0): bool
    {
        if (!$stay['current_delivery'] || !$stay['probe_id'] || $stay['engaged']) { return false; }
        $probe = $this->query("SELECT p.* FROM reliquary_deliveries d JOIN probe_items i ON i.uid=d.item_uid
            JOIN neumann_probes p ON p.id=i.probe_id
            JOIN probe_operation_gates g ON g.probe_id=p.id AND g.closed=0 WHERE d.id=? AND d.status='active' AND p.id=?
            AND p.status NOT IN ('dead','trapped_by_black_hole','accelerating','cruising','decelerating')".$this->lock,
            [$stay['delivery_id'],$stay['probe_id']])->fetch();
        if (!$probe || self::sector($probe)->toArray() !== self::sector($stay)->toArray()) { return false; }
        $movement = (new ProbeMovementRepository($this->pdo))->findActiveByProbeId((int)$stay['probe_id']);
        if ($movement && strtotime($movement->preparationEndsAt) <= $now) { return false; }
        return !$this->query("SELECT 1 FROM others_interventions i JOIN reliquary_transport_stays s ON s.id=i.stay_id
            WHERE s.delivery_id=? AND i.id<>? AND i.failed_at IS NULL AND (i.confirmed_at IS NULL OR i.created_at>?) LIMIT 1",
            [$stay['delivery_id'], $except, $now-$cooldown])->fetchColumn();
    }

    public function process(ScheduledEvent $event, array $settings, SectorService $sectors, int $now): bool
    {
        if (empty($settings['enabled'])) { return true; }
        $id = $event->entityId;
        $row = $this->query('SELECT * FROM reliquary_transport_stays WHERE id=?', [$id])->fetch();
        if (!$row || $row['revision'] != $event->payload['revision'] || !$row['probe_id']) { return true; }
        $sector = self::sector($row);
        if ($sectors->getOrCreateSector($sector)->hasBlackHole()) { return true; }
        (new StorageTransaction($this->pdo))->run(function () use ($event,$settings,$now,$id,$row,$sector) {
            $this->query('SELECT id FROM reliquary_deliveries WHERE id=?'.$this->lock, [$row['delivery_id']])->fetch();
            $s = $this->query('SELECT * FROM reliquary_transport_stays WHERE id=?'.$this->lock, [$id])->fetch();
            $next = (int)$s['milestone'] + 1;
            if ($s['revision'] != $event->payload['revision'] || $next !== $event->payload['milestone']
                || !$s['probe_id'] || $s['engaged'] || $next > 3) { return; }
            $interval = max(1, (int)$settings['intervalSeconds']);
            $start = (int)$s['started_at'] - (int)$s['elapsed'];
            $due = min(3, intdiv(max(0,$now-$start), $interval));
            if ($due >= $next) {
                // Serialize competing reservations, including the first one for a sector.
                $this->query("SELECT player_id FROM system_accounts WHERE role_name='others_missions'".$this->lock)->fetch();
                $key = implode(',', $sector->toArray());
                $eligible = $this->eligible($s, $now, (int)$settings['cooldownSeconds']);
                $busy = $this->query('SELECT 1 FROM others_interventions WHERE target_key=?'.$this->lock, [$key])->fetchColumn();
                $trigger = $s['triggered_at'];
                for ($n=$next; $n<=$due; ++$n) {
                    $roll = null;
                    $outcome = 'expired';
                    if ($n === $due) {
                        $outcome = 'excluded';
                        if ($eligible && !$busy) {
                            if (!$trigger) {
                                $roll = hexdec(substr(hash_hmac('sha256', "$id:$n", $s['seed']),0,8)) % 100;
                                if ($roll < $settings['probabilityPercent']) { $trigger = $n; }
                            }
                            $outcome = !$trigger ? 'miss' : ($roll === null ? 'retry' : 'hit');
                            if ($trigger) {
                                $this->query('INSERT INTO others_interventions(stay_id,milestone,revision,target_key,requested_at) VALUES(?,?,?,?,?)',
                                    [$id,$n,$s['revision'],$key,$now]);
                                $this->query("INSERT INTO others_control_dispatches(intervention_id,request_key,state,next_at)
                                    VALUES(?,?,'prepare',?)", [$this->pdo->lastInsertId(),'intervention-'.bin2hex(random_bytes(16)),$now]);
                            }
                        }
                    }
                    $this->query('INSERT INTO reliquary_transport_checks(stay_id,milestone,outcome,roll,original_milestone,checked_at)
                        VALUES(?,?,?,?,?,?)', [$id,$n,$outcome,$roll,$trigger,$now]);
                }
                $this->query('UPDATE reliquary_transport_stays SET milestone=?,triggered_at=? WHERE id=?', [$due,$trigger,$id]);
                $next = $due+1;
            }
            if ($next <= 3) { $this->schedule($id,(int)$s['revision'],$next,$start+$interval*$next); }
        });
        return true;
    }
}
