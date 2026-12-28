<?php

declare(strict_types=1);

namespace VonNeumannGame\Repository;

use PDO;
use VonNeumannGame\Database\StorageTransaction;
use VonNeumannGame\Domain\Mission;
use VonNeumannGame\Sector\SectorCoordinates;

/** The delivery row serializes all contacts and changes of custody across players. */
final class ReliquaryRepository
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

    public function register(SectorCoordinates $source, string $sender, SectorCoordinates $target, string $recipient): void
    {
        $this->pdo->exec("INSERT INTO reliquary_deliveries(status) VALUES('available')");
        $id = (int) $this->pdo->lastInsertId();
        foreach ([['source', $source, $sender], ['destination', $target, $recipient]] as [$role, $sector, $planet]) {
            $this->query('INSERT INTO reliquary_worlds(delivery_id,world_role,sector_x,sector_y,sector_z,planet_id)
                VALUES(?,?,?,?,?,?)', [$id, $role, ...array_values($sector->toArray()), $planet]);
        }
    }

    public function world(SectorCoordinates $sector): ?array
    {
        return $this->query('SELECT * FROM reliquary_worlds WHERE sector_x=? AND sector_y=? AND sector_z=?',
            array_values($sector->toArray()))->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function destination(int $id): SectorCoordinates
    {
        $world = $this->query("SELECT * FROM reliquary_worlds WHERE delivery_id=? AND world_role='destination'", [$id])->fetch(PDO::FETCH_ASSOC);
        if (!$world) { throw new \LogicException('Missing sister world.'); }
        return new SectorCoordinates((int) $world['sector_x'], (int) $world['sector_y'], (int) $world['sector_z']);
    }

    public function destinationReady(int $id): bool
    {
        $effects = new Storage\SectorEffectRepository($this->pdo);
        return !$effects->pendingInSector($this->destination($id))->valid();
    }

    public function atSource(SectorCoordinates $sector, string $planetId, callable $action): mixed
    {
        return (new StorageTransaction($this->pdo))->run(function () use ($sector, $planetId, $action) {
            $world = $this->world($sector);
            if (!$world || $world['planet_id'] !== $planetId || $world['world_role'] !== 'source') { return null; }
            $row = $this->query('SELECT * FROM reliquary_deliveries WHERE id=?' . $this->lock, [$world['delivery_id']])->fetch(PDO::FETCH_ASSOC);
            return $action($row);
        });
    }

    public function contact(int $id, int $player): ?array
    {
        return $this->query('SELECT * FROM reliquary_contacts WHERE delivery_id=? AND player_id=?' . $this->lock,
            [$id, $player])->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function recordContact(int $id, int $player, string $decision, ?int $movement, ?int $message = null): void
    {
        if ($this->contact($id, $player) === null) {
            $this->query('INSERT INTO reliquary_contacts(delivery_id,player_id,decision) VALUES(?,?,?)', [$id, $player, $decision]);
        }
        $this->query('UPDATE reliquary_contacts SET decision=?,last_movement_id=?,message_id=?,informed_at=? WHERE delivery_id=? AND player_id=?',
            [$decision, $movement, $message, in_array($decision, ['informed','superseded','carrier'], true) ? gmdate('c') : null, $id, $player]);
    }

    public function closeForm(int $message): void
    {
        $this->query("UPDATE probe_messages SET expected_answers='[]',updated_at=? WHERE id=?", [gmdate('c'), $message]);
    }

    public function openForms(int $id): array
    {
        return $this->query('SELECT c.*,m.recipient_probe_id FROM reliquary_contacts c JOIN probe_messages m ON m.id=c.message_id
            WHERE c.delivery_id=? ORDER BY c.player_id' . $this->lock, [$id])->fetchAll(PDO::FETCH_ASSOC);
    }

    public function launch(int $id, int $player, string $uid): void
    {
        $now = gmdate('c');
        if ($this->query("UPDATE reliquary_deliveries SET status='active',volunteer_id=?,item_uid=?,accepted_at=?
                WHERE id=? AND status='available'", [$player, $uid, $now, $id])->rowCount() !== 1) {
            throw new \LogicException('Delivery already claimed.');
        }
        $this->join($id, $player, false);
        $this->recordLocation($uid, 'drifting');
    }

    public function participated(int $id, int $player): bool
    {
        return (bool) $this->query('SELECT 1 FROM reliquary_participants WHERE delivery_id=? AND player_id=?' . $this->lock, [$id, $player])->fetchColumn();
    }

    private function join(int $id, int $player, bool $carried): void
    {
        $now = gmdate('c');
        $missionId = $this->query('SELECT mission_id FROM reliquary_participants WHERE delivery_id=? AND player_id=?' . $this->lock,
            [$id, $player])->fetchColumn();
        if ($missionId !== false) {
            $this->query("UPDATE probe_missions SET status='active',abandoned_at=NULL,updated_at=? WHERE id=? AND status='abandoned'", [$now, $missionId]);
            $this->query('UPDATE reliquary_participants SET first_carried_at=COALESCE(first_carried_at,?) WHERE mission_id=?', [$now, $missionId]);
            return;
        }

        $mission = (new MissionRepository($this->pdo))->create(
            $player, 'first_contact.ancestral_reliquary', 'Le Reliquaire ancestral',
            'Transportez le Reliquaire ancestral jusqu’à la planète sœur.',
            Mission::STEP_ORDER_SEQUENTIAL,
            ['scenario' => 'ancestral_reliquary', 'destinationSector' => $this->destination($id)->toArray()],
        );
        $this->query('INSERT INTO reliquary_participants(delivery_id,player_id,mission_id,first_carried_at) VALUES(?,?,?,?)',
            [$id, $player, $mission->id, $carried ? $now : null]);
    }

    /** Called only by the transaction that changes the physical inventory, never by a read or a reservation for looting. */
    public function recordLocation(string $uid, string $kind, ?int $probeId = null): void
    {
        if (!$this->pdo->inTransaction()) { throw new \LogicException('Custody requires the inventory transaction.'); }
        $id = $this->query("SELECT id FROM reliquary_deliveries WHERE item_uid=? AND status='active'" . $this->lock, [$uid])->fetchColumn();
        if ($id === false) { throw new \LogicException('Unknown or lost Reliquary.'); }
        $id = (int) $id;
        $last = $this->query('SELECT location_kind,probe_id FROM reliquary_custody WHERE delivery_id=? ORDER BY id DESC LIMIT 1' . $this->lock,
            [$id])->fetch(PDO::FETCH_ASSOC);
        if ($last && $last['location_kind'] === $kind && (int) $last['probe_id'] === (int) $probeId) { return; }
        $player = $probeId === null ? null : (int) $this->query('SELECT player_id FROM neumann_probes WHERE id=?', [$probeId])->fetchColumn();
        $now = gmdate('c');
        $this->query('INSERT INTO reliquary_custody(delivery_id,location_kind,probe_id,player_id,created_at) VALUES(?,?,?,?,?)',
            [$id, $kind, $probeId, $player, $now]);
        $transport = new TransportRepository($this->pdo);
        $transport->custody($id, $kind === 'onboard' ? $probeId : null, time(), $kind === 'black_hole_trap');
        if ($kind === 'onboard') {
            $contact = $this->contact($id, $player);
            if (!$contact || $contact['decision'] === 'informed') {
                $source = $this->query("SELECT w.* FROM reliquary_worlds w JOIN neumann_probes p
                    ON p.sector_x=w.sector_x AND p.sector_y=w.sector_y AND p.sector_z=w.sector_z
                    WHERE p.id=? AND w.delivery_id=? AND w.world_role='source'", [$probeId, $id])->fetch(PDO::FETCH_ASSOC);
                if ($source) {
                    $sector = TransportRepository::sector($source);
                    (new ProbeMessageRepository($this->pdo))->createForEndpoints(
                        \VonNeumannGame\Domain\ProbeMessage::ENDPOINT_PLANET, $source['planet_id'], null, null,
                        \VonNeumannGame\Domain\ProbeMessage::ENDPOINT_PROBE, (string) $probeId, null, $probeId, $sector,
                        \VonNeumannGame\I18n\ReliquaryText::CARRIER);
                    $this->recordContact($id, $player, 'carrier', null);
                }
            }
            $this->join($id, $player, true);
        } elseif ($kind === 'black_hole_trap') {
            $this->query("UPDATE reliquary_deliveries SET status='failed',failure_reason=?,failed_at=? WHERE id=?", [$kind, $now, $id]);
            $this->query("UPDATE probe_missions SET status='failed',failed_at=?,updated_at=?
                WHERE status='active' AND id IN (SELECT mission_id FROM reliquary_participants WHERE delivery_id=?)", [$now, $now, $id]);
        }
    }
}
