<?php

declare(strict_types=1);

namespace VonNeumannGame\Repository\Others;

use PDO;

/** All mutations run in the command, scheduler or dispatch transaction. */
final class FleetLifecycle
{
    private readonly string $lock;

    public function __construct(private readonly PDO $pdo)
    {
        $this->lock = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
    }

    private function query(string $sql, array $params): \PDOStatement
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    }

    public function intervention(string $fleet, bool $lock = false): ?array
    {
        return $this->query('SELECT * FROM others_interventions WHERE fleet_public_id=?'.($lock ? $this->lock : ''),
            [$fleet])->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function gone(string $fleet, int $owner): bool
    {
        return (bool)$this->query('SELECT 1 FROM others_gone_fleets WHERE public_id=? AND player_id=?',
            [$fleet,$owner])->fetchColumn();
    }

    public function remember(array $fleet): void
    {
        if (!$this->gone($fleet['public_id'], (int)$fleet['player_id'])) {
            $this->query('INSERT INTO others_gone_fleets(public_id,player_id,gone_at) VALUES(?,?,?)',
                [$fleet['public_id'],$fleet['player_id'],time()]);
        }
    }

    public function fleet(int $id): ?array
    {
        return $this->query('SELECT * FROM others_fleets WHERE id=?'.$this->lock, [$id])->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function withdrawing(int $id): bool
    {
        return (bool)$this->query('SELECT i.withdrawal_at FROM others_interventions i JOIN others_fleets f
            ON i.fleet_public_id=f.public_id WHERE f.id=?'.$this->lock, [$id])->fetchColumn();
    }

    public function blocksCommand(string $path, int $player): bool
    {
        if (!preg_match('#^/api/others/(ships|fleets)/([^/]+)/#', $path, $match)) { return false; }
        $from = $match[1] === 'ships' ? 'JOIN others_ships s ON s.fleet_id=f.id WHERE s.public_id=?' : 'WHERE f.public_id=?';
        return (bool)$this->query("SELECT i.withdrawal_at FROM others_interventions i JOIN others_fleets f
            ON i.fleet_public_id=f.public_id $from AND f.player_id=?".$this->lock, [rawurldecode($match[2]),$player])->fetchColumn();
    }

    public function beginWithdrawal(int $id, int $count, int $now): void
    {
        $this->query('UPDATE others_interventions SET withdrawal_at=?,withdrawal_count=? WHERE id=?', [$now,$count,$id]);
    }

    public function preserveDeparture(int $action, string $now): void
    {
        $move = $this->query("SELECT m.depart_at,a.scheduled_event_id FROM others_movements m
            JOIN others_actions a ON a.id=m.action_id WHERE a.id=? AND a.status='cancel_requested'".$this->lock, [$action])->fetch();
        if (!$move) { return; }
        $this->query("UPDATE others_actions SET status='queued',ends_at=(SELECT arrive_at FROM others_movements WHERE action_id=?),
            updated_at=? WHERE id=?", [$action,$now,$action]);
        $this->query("UPDATE scheduled_events SET run_at=?,payload_json=?,updated_at=? WHERE id=? AND status='pending'",
            [$move['depart_at'],json_encode(['expectedStatus'=>'queued']),$now,$move['scheduled_event_id']]);
    }

    public function interrupt(int $ship, string $now): void
    {
        $this->query("UPDATE scheduled_events SET status='cancelled',processed_at=?,updated_at=? WHERE entity_type='others_action'
            AND status='pending' AND entity_id IN (SELECT id FROM others_actions WHERE ship_id=? AND type<>'ship_move')", [$now,$now,$ship]);
        $this->query("UPDATE others_actions SET status='canceled',completed_at=?,updated_at=? WHERE ship_id=?
            AND type<>'ship_move' AND status IN ('queued','running','cancel_requested')", [$now,$now,$ship]);
        $this->query("UPDATE others_ships SET current_action_id=NULL,status='inactive',deuterium_reserved=0,inventory_reserved=0
            WHERE id=? AND destroyed_at IS NULL", [$ship]);
        $this->query("UPDATE others_auxiliaries SET current_action_id=NULL,status='inactive' WHERE ship_id=? AND destroyed_at IS NULL", [$ship]);
    }

    public function finishLeg(int $id, int $ship, string $now): void
    {
        $this->query("UPDATE others_ships SET status='removed',destroyed_at=?,current_action_id=NULL WHERE id=?", [$now,$ship]);
        $this->finishIfEmpty($id);
    }

    public function finishIfEmpty(int $id): void
    {
        $fleet = $this->fleet($id);
        if (!$fleet || $this->query("SELECT 1 FROM others_ships WHERE fleet_id=? AND destroyed_at IS NULL AND status<>'removed' LIMIT 1".$this->lock, [$id])->fetchColumn()) {
            return;
        }
        $this->remember($fleet);
        if ($this->intervention($fleet['public_id'], true)) { $this->purge($fleet, false); }
    }

    public function confirm(int $id, int $now): void
    {
        $this->query('UPDATE others_interventions SET confirmed_at=COALESCE(confirmed_at,?) WHERE id=?', [$now,$id]);
        $this->query('UPDATE reliquary_transport_stays SET engaged=1 WHERE id=(SELECT stay_id FROM others_interventions WHERE id=?)', [$id]);
    }

    public function purge(array $fleet, bool $failed): void
    {
        $row = $this->intervention($fleet['public_id'], true);
        if (!$row || $row['purged_at']) { return; }
        $id = (int)$fleet['id'];
        $now = time();
        $this->remember($fleet);
        if (!$failed) { $this->confirm((int)$row['id'], $now); }
        $this->query('UPDATE others_interventions SET purged_at=?,failed_at=?,target_key=NULL WHERE id=?',
            [$now,$failed ? $now : null,$row['id']]);
        $this->query('UPDATE api_keys SET revoked_at=? WHERE id=(SELECT key_id FROM others_control_dispatches WHERE intervention_id=?)',
            [gmdate('c',$now),$row['id']]);
        $this->query("UPDATE others_control_dispatches SET encrypted_key=NULL,state='stop',next_at=?,lease_token=NULL,lease_until=NULL
            WHERE intervention_id=?", [$now,$row['id']]);

        // Projectiles have their own launch, target and scheduled impact. Keep them independent of the pilot.
        $actions = 'SELECT id FROM others_actions WHERE fleet_id=?';
        $this->query("UPDATE others_projectiles SET action_id=NULL WHERE action_id IN ($actions)", [$id]);
        $this->query("DELETE FROM missile_launches WHERE status='queued' AND others_action_id IN ($actions)", [$id]);
        $this->query("UPDATE missile_launches SET others_action_id=NULL,others_item_id=NULL WHERE others_action_id IN ($actions)", [$id]);
        $this->query("DELETE FROM scheduled_events WHERE entity_type='others_action' AND entity_id IN ($actions)", [$id]);
        foreach (['others_cross_store_operations','others_swarm_participants','others_inventory_transfers','others_crafts',
            'others_harvests','others_laser_locks','others_movements'] as $table) {
            $this->query("DELETE FROM $table WHERE action_id IN ($actions)", [$id]);
        }
        $this->query('DELETE FROM others_actions WHERE fleet_id=?', [$id]);
        // Some SQLite connections run without foreign key cascades.
        foreach (['others_auxiliaries','others_inventory_items','others_inventory_resources'] as $table) {
            $this->query("DELETE FROM $table WHERE ship_id IN (SELECT id FROM others_ships WHERE fleet_id=?)", [$id]);
        }
        foreach (['others_visited_sectors','others_known_depots','others_ships'] as $table) {
            $this->query("DELETE FROM $table WHERE fleet_id=?", [$id]);
        }
        $this->query('DELETE FROM others_fleets WHERE id=?', [$id]);
    }
}
