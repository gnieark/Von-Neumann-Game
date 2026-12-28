<?php

declare(strict_types=1);

namespace VonNeumannGame\Service;

use VonNeumannGame\Repository\{DispatchRepository, TransportRepository};
use VonNeumannGame\Sector\{PlayerReferenceFrame, SectorGrid, SectorService};

final class InterventionWorker
{
    public const STRATEGY = 'attaque_brutale_avec_desengagement';
    private readonly string $key;

    public function __construct(
        private readonly DispatchRepository $repo,
        private readonly OthersService $others,
        private readonly SectorService $sectors,
        private readonly array $settings,
        private readonly array $config,
        private readonly OthersControlClient|\Closure $request,
    ) {
        $path = $config['keyFile'] ?? '';
        if (!is_file($path) || (fileperms($path) & 0077) || filesize($path) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
            throw new \RuntimeException('A private 32-byte dispatch key is required.');
        }
        $this->key = file_get_contents($path);
    }

    /** One durable transition per call. HTTP requests never hold a game transaction. */
    public function tick(?int $at = null): bool
    {
        $now = $at ?? time();
        $job = $this->repo->claim($now);
        if (!$job) { return false; }
        if ($job['instance_url'] && $job['instance_url'] !== $this->config['baseUrl']) {
            $this->repo->release($job,$job['state'],$now+60,'instance_mismatch');
            return true;
        }
        if ($job['state'] === 'prepare') {
            $this->prepareFleet($job,$now);
            return true;
        }
        $id = $job['directive_id'];
        $fleetPath = '/v1/fleets/'.rawurlencode($job['fleet_public_id']).'/directive';
        if ($job['state'] === 'stop') {
            if (!$id) {
                [$code,$data] = ($this->request)('GET',$fleetPath);
                if ($code === 404 && ($data['error']['code'] ?? null) === 'fleet_not_managed') {
                    $this->repo->release($job,'closed',$now,$job['last_error']);
                    return true;
                }
                if ($code !== 200 || !$this->matches($job,$data)) {
                    $this->repo->release($job,'stop',$now+30,'stop_lookup_failed');
                    return true;
                }
                $id = $data['directiveId'];
            }
            [$code,$data] = ($this->request)('POST','/v1/directives/'.rawurlencode($id).'/stop');
            $done = $code === 200 && ($data['directiveId'] ?? null) === $id
                && in_array($data['status'] ?? null,['stopped','failed','succeeded'],true);
            $this->repo->release($job,$done ? 'closed' : 'stop',$now+10,$job['last_error']);
            return true;
        }
        if ($job['state'] === 'send') {
            $box = base64_decode($job['encrypted_key'], true);
            $token = sodium_crypto_secretbox_open(substr($box,24),substr($box,0,24),$this->key);
            if ($token === false || !$this->settings['enabled']) {
                $this->repo->fail($job,$now,'dispatch_unavailable',$this->others);
                return true;
            }
            $payload = ['apiKey'=>$token,'type'=>self::STRATEGY,'fleetId'=>$job['fleet_public_id'],'targetSector'=>$this->target($job)];
            if (!$this->repo->sending($job,$now)) { return true; }
            [$code,$data] = ($this->request)('POST','/v1/directives',$payload,$job['request_key']);
            if (in_array($code,[400,401,403,413,415,422],true) || ($code===503 && ($data['error']['code'] ?? '')==='queue_full')) {
                $this->repo->fail($job,$now,'refused',$this->others);
            } else {
                $accepted = in_array($code,[200,202],true) && $this->matches($job,$data);
                $this->repo->release($job,'check',$now+10,$accepted ? null : 'post_uncertain',$accepted ? $data : null);
            }
            return true;
        }
        $unconfirmed = $job['state'] !== 'track';
        $initial = $job['state'] === 'check';
        [$code,$data] = ($this->request)('GET',$initial ? $fleetPath : '/v1/directives/'.rawurlencode($id));
        if ($code !== 200 || !$this->matches($job,$data)) {
            if ($initial) { $this->repo->fail($job,$now,'admission_failed',$this->others); }
            else { $this->repo->release($job,$job['state'],$now+30,'followup_failed'); }
        } elseif ($unconfirmed && in_array($data['status'],['queued','starting','running','retry_wait'],true)) {
            $this->repo->confirm($job,$now,$data);
        } elseif (in_array($data['status'],['failed','succeeded','stopped'],true)) {
            if ($unconfirmed) { $this->repo->fail($job,$now,'terminal_before_admission',$this->others); }
            else { $this->repo->release($job,'closed',$now,null,$data); }
        } else {
            $this->repo->release($job,$unconfirmed ? 'review' : 'track',$now+30,null,$data);
        }
        return true;
    }

    private function target(array $job): array
    {
        $owner = $this->repo->owner() ?? throw new \RuntimeException('Missing Others mission account.');
        return ['frame'=>'owner_home','relative'=>(new PlayerReferenceFrame($owner->homeSector))->globalToRelative(TransportRepository::sector($job))];
    }

    private function matches(array $job, array $data): bool
    {
        $expected = $this->target($job);
        $target = $data['targetSector'] ?? [];
        $relative = $target['relative'] ?? null;
        return is_string($data['directiveId'] ?? null) && $data['directiveId'] !== ''
            && (!$job['directive_id'] || $job['directive_id'] === $data['directiveId'])
            && ($data['type'] ?? null) === self::STRATEGY && ($data['fleetId'] ?? null) === $job['fleet_public_id']
            && in_array($data['status'] ?? null,['queued','starting','running','retry_wait','blocked','stopping','failed','stopped','succeeded'],true)
            && ($target['frame'] ?? null) === 'owner_home' && is_array($relative) && count($relative) === 3
            && array_replace($expected['relative'],$relative) === $expected['relative'];
    }

    public function ready(): bool
    {
        [$code,$health] = ($this->request)('GET','/health/ready');
        return $code === 200 && ($health['ready'] ?? false) === true && ($health['game'] ?? '') === 'available'
            && is_int($health['apiVersion'] ?? null) && $health['apiVersion'] >= 160;
    }

    private function prepareFleet(array $job, int $now): void
    {
        if (!$this->settings['enabled'] || $now >= $job['requested_at']+900) {
            $this->repo->fail($job,$now,'unavailable',$this->others);
            return;
        }
        $owner = $this->repo->owner();
        if ($owner?->canControlOthers && $this->ready()) {
            $neighbors = (new SectorGrid())->getNeighbors(TransportRepository::sector($job));
            shuffle($neighbors);
            foreach ($neighbors as $origin) {
                if (!$this->repo->available($origin) || $this->sectors->getOrCreateSector($origin)->hasBlackHole()) { continue; }
                $token = 'vng_'.rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
                $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
                $box = base64_encode($nonce.sodium_crypto_secretbox($token,$nonce,$this->key));
                $this->repo->prepareFleet($job,$now,$origin,$owner,$this->config['baseUrl'],$token,$box,$this->others,(int)$this->settings['cooldownSeconds']);
                return;
            }
        }
        $this->repo->release($job,'prepare',$now+15,'waiting_for_capacity');
    }
}
