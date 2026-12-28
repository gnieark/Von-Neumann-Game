<?php

declare(strict_types=1);

namespace VonNeumannGame\Repository;

use PDO;
use VonNeumannGame\Database\StorageTransaction;
use VonNeumannGame\Domain\Player;
use VonNeumannGame\Sector\SectorCoordinates;
use VonNeumannGame\Service\OthersService;

final class DispatchRepository
{
    private readonly string $lock;
    private readonly StorageTransaction $transaction;
    private readonly OthersRepository $others;

    public function __construct(private readonly PDO $pdo)
    {
        $this->lock = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
        $this->transaction = new StorageTransaction($pdo);
        $this->others = new OthersRepository($pdo);
    }

    private function query(string $sql, array $params = []): \PDOStatement
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    }

    public function owner(): ?Player
    {
        $id = $this->query("SELECT player_id FROM system_accounts WHERE role_name='others_missions'")->fetchColumn();
        return $id ? (new PlayerRepository($this->pdo))->findById((int)$id) : null;
    }

    public function claim(int $now): ?array
    {
        return $this->transaction->run(function () use ($now) {
            $row = $this->query("SELECT d.*,i.stay_id,i.revision,i.fleet_public_id,i.requested_at,i.owner_id,
                s.sector_x,s.sector_y,s.sector_z FROM others_control_dispatches d
                JOIN others_interventions i ON i.id=d.intervention_id JOIN reliquary_transport_stays s ON s.id=i.stay_id
                WHERE d.state<>'closed' AND d.next_at<=? AND (d.lease_until IS NULL OR d.lease_until<=?)
                ORDER BY d.next_at,d.intervention_id LIMIT 1".$this->lock, [$now,$now])->fetch(PDO::FETCH_ASSOC);
            if (!$row) { return null; }
            $row['lease_token'] = bin2hex(random_bytes(16));
            $this->query('UPDATE others_control_dispatches SET lease_token=?,lease_until=?,attempts=attempts+1 WHERE intervention_id=?',
                [$row['lease_token'],$now+30,$row['intervention_id']]);
            return $row;
        });
    }

    private function locked(array $job, int $now): ?array
    {
        return $this->query('SELECT i.* FROM others_interventions i JOIN others_control_dispatches d ON d.intervention_id=i.id
            WHERE i.id=? AND d.lease_token=? AND d.lease_until>?'.$this->lock,
            [$job['intervention_id'],$job['lease_token'],$now])->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function release(array $job, string $state, int $next, ?string $error = null, ?array $directive = null): void
    {
        $this->query('UPDATE others_control_dispatches SET state=?,next_at=?,lease_token=NULL,lease_until=NULL,
            last_error=?,directive_id=COALESCE(?,directive_id),phase=COALESCE(?,phase) WHERE intervention_id=? AND lease_token=?',
            [$state,$next,$error,$directive['directiveId'] ?? null,$directive['status'] ?? null,$job['intervention_id'],$job['lease_token']]);
    }

    public function available(SectorCoordinates $origin, bool $lock = false): bool
    {
        foreach (['neumann_probes','others_ships','germination_depots','scut_relays','reliquary_worlds',
            'detached_storage_containers','mannies','others_auxiliaries'] as $table) {
            $sql = "SELECT 1 FROM $table WHERE sector_x=? AND sector_y=? AND sector_z=? LIMIT 1";
            if ($this->query($sql.($lock ? $this->lock : ''), array_values($origin->toArray()))->fetchColumn()) { return false; }
        }
        return true;
    }

    public function prepareFleet(array $job, int $now, SectorCoordinates $origin, Player $owner, string $url,
        string $token, string $encrypted, OthersService $service, int $cooldown): void
    {
        $this->transaction->run(function () use ($job,$now,$origin,$owner,$url,$token,$encrypted,$service,$cooldown) {
            $i = $this->locked($job,$now);
            if (!$i) { return; }
            $s = $this->query('SELECT * FROM reliquary_transport_stays WHERE id=?'.$this->lock, [$i['stay_id']])->fetch();
            if ($s['revision'] != $i['revision'] || !(new TransportRepository($this->pdo))->eligible($s,$now,$cooldown,(int)$i['id'])) {
                $this->fail($job,$now,'custody_changed',$service);
                return;
            }
            if (!$this->available($origin,true)) {
                $this->release($job,'prepare',$now+5,'origin_busy');
                return;
            }
            $rows = $this->query("SELECT id FROM neumann_probes WHERE sector_x=? AND sector_y=? AND sector_z=?
                AND status NOT IN ('dead','trapped_by_black_hole','accelerating','cruising','decelerating') AND integrity_percent>0".$this->lock,
                array_values(TransportRepository::sector($s)->toArray()))->fetchAll(PDO::FETCH_COLUMN);
            $probes = 0;
            foreach ($rows as $id) {
                $move = (new ProbeMovementRepository($this->pdo))->findActiveByProbeId((int)$id);
                if (!$move || strtotime($move->preparationEndsAt)>$now) { ++$probes; }
            }
            $escorts = $probes + random_int(2,5);
            $fleet = $this->others->createFleet($owner->id, ...array_values($origin->toArray()));
            $mother = $fleet['ship'];
            for ($n=0; $n<=$escorts; ++$n) {
                $ship = $n === 0 ? $mother : $this->others->createStandardShip($mother);
                $this->others->fillShipDeuteriumTank($ship['public_id']);
                if ($n > 1) { $this->others->createAuxiliary((int)$mother['id']); }
                $count = $n === 0 ? 6*$escorts : 1;
                if ($count*2 > $ship['inventory_capacity']) { throw new \RuntimeException('Fleet capacity exceeded'); }
                for ($j=0; $j<$count; ++$j) { $service->createCraftedMissileItem((int)$ship['id'],gmdate('c',$now)); }
            }
            (new OthersAuditRepository($this->pdo))->record($owner->id,'mission','create_fleet','accepted',
                $fleet['public_id'], compact('escorts','probes'));
            $key = (new ApiKeyRepository($this->pdo))->createKey($owner->id,$token,$fleet['public_id']);
            $this->query('UPDATE others_interventions SET owner_id=?,fleet_public_id=?,created_at=?,origin_sector=?,probes=?,escorts=? WHERE id=?',
                [$owner->id,$fleet['public_id'],$now,implode(',', $origin->toArray()),$probes,$escorts,$i['id']]);
            $this->query('UPDATE others_control_dispatches SET key_id=?,encrypted_key=?,instance_url=? WHERE intervention_id=?',
                [$key->id,$encrypted,$url,$i['id']]);
            $this->release($job,'send',$now);
        });
    }

    public function sending(array $job, int $now): bool
    {
        // Commit the deadline before the HTTP call. A crashed sender resumes with GET only.
        return $this->query("UPDATE others_control_dispatches SET state='check',sent_at=?,next_at=?,lease_until=?
            WHERE intervention_id=? AND lease_token=? AND state='send' AND lease_until>?",
            [$now,$now+10,$now+10,$job['intervention_id'],$job['lease_token'],$now])->rowCount() === 1;
    }

    public function confirm(array $job, int $now, array $directive): void
    {
        $this->transaction->run(function () use ($job,$now,$directive) {
            if (!$this->locked($job,$now)) { return; }
            $this->others->lifecycle()->confirm((int)$job['intervention_id'],$now);
            $this->release($job,'track',$now+30,null,$directive);
        });
    }

    public function fail(array $job, int $now, string $reason, OthersService $service): void
    {
        $this->transaction->run(function () use ($job,$now,$reason,$service) {
            $row = $this->locked($job,$now);
            if (!$row || $row['confirmed_at'] || $row['purged_at']) { return; }
            if ($row['withdrawal_at']) {
                $this->others->lifecycle()->confirm((int)$row['id'],$now);
                $this->release($job,'closed',$now);
                return;
            }
            if (!$row['fleet_public_id']) {
                $this->query('UPDATE others_interventions SET failed_at=?,target_key=NULL WHERE id=?', [$now,$row['id']]);
                $this->release($job,'closed',$now,$reason);
                return;
            }
            $fleet = $this->others->findFleetByPublicId($row['fleet_public_id']);
            if ($fleet) {
                $this->query('UPDATE others_control_dispatches SET last_error=? WHERE intervention_id=?', [$reason,$row['id']]);
                $service->discardUnconfirmedFleet($fleet);
            }
        });
    }
}
