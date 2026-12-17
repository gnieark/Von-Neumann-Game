<?php

declare(strict_types=1);

namespace VonNeumannGame\Service;

use VonNeumannGame\Database\StorageTransaction;
use VonNeumannGame\Repository\{ReliquaryRepository, ReliquaryPlacementRepository};
use VonNeumannGame\Repository\Storage\SectorEffectRepository;
use VonNeumannGame\Sector\{Planet, SectorContent, SectorCoordinates, SectorFileRepository, SectorGrid, SectorService, Star};

/** Game-master operation only. No generation or write while enumerating candidates. */
final class ReliquaryPlacement
{
    public function __construct(
        private readonly ReliquaryRepository $deliveries,
        private readonly ReliquaryPlacementRepository $locations,
        private readonly StorageTransaction $transaction,
        private readonly SectorEffectRepository $effects,
        private readonly SectorEffectService $outbox,
        private readonly SectorService $sectors,
        private readonly SectorFileRepository $files,
    ) {}

    public function place(SectorCoordinates $source, ?string $backup = null): SectorCoordinates
    {
        $previous = $this->deliveries->world($source);
        if ($previous) {
            if ($previous['world_role'] !== 'source') { throw new \RuntimeException('Source is already a destination.'); }
            $target = $this->deliveries->destination((int) $previous['delivery_id']);
            if ($backup !== null) { $this->publish([$target, $source]); }
            return $target;
        }
        $this->checkSource($source);
        $target = $this->choose($source);
        if ($backup === null) { return $target; }

        $this->transaction->run(function () use ($source, $target, $backup): void {
            $pair = [$source, $target];
            usort($pair, static fn($a, $b) => strcmp($a->toKey(), $b->toKey()));
            foreach ($pair as $sector) {
                $this->effects->lockSector($sector);
                if ($this->effects->pendingInSector($sector, currentRead: true)->valid()) {
                    throw new \RuntimeException('Pending sector publication. Retry after publication.');
                }
            }
            $this->checkSource($source);
            if ($this->excluded($target, 0, true) !== [] || !$this->replaceable($target)) {
                throw new \RuntimeException('Destination changed. Run a fresh preview.');
            }

            $old = $this->files->exists($target) ? $this->files->load($target) : null;
            $stocks = $this->sectors->mineableStocks();
            $locked = $stocks->lockMany($old?->mineableIds() ?? []);
            $this->backup($backup, $source, $target, $locked);

            $sender = self::planet('Asteria');
            $recipient = self::planet('Hesperia');
            $this->deliveries->register($source, $sender->getId(), $target, $recipient->getId());
            $star = new Star('star-' . bin2hex(random_bytes(12)), 'Hesper', 'G', 1, 5778, 1, 1);
            if ($old === null) {
                $now = gmdate('c');
                $this->sectors->preparePlacedSector(new SectorContent($target, [$star, $recipient], $now, $now, 5, 'manual'));
            } else {
                $this->sectors->changeObjectsAfterCommit($target, static function (SectorContent $sector) use ($star, $recipient): void {
                    foreach ($sector->getObjects() as $object) { $sector->removeObjectById($object->getId()); }
                    $sector->addObject($star);
                    $sector->addObject($recipient);
                });
                foreach (array_keys($locked) as $uid) { $stocks->delete($uid); }
            }
            $this->sectors->changeObjectsAfterCommit($source, static function (SectorContent $sector) use ($sender): void {
                if ($sector->hasBlackHole()) { throw new \RuntimeException('Source contains a black hole.'); }
                $sector->addObject($sender);
            });
        });
        $this->publish([$target, $source]);
        return $target;
    }

    private static function planet(string $name): Planet
    {
        return new Planet(ReliquaryService::PLANET_PREFIX . bin2hex(random_bytes(12)), $name, 'terrestrial',
            1, 1, true, 0.85, intelligentLife: true);
    }

    private function publish(array $pair): void
    {
        foreach ($pair as $sector) {
            foreach ($this->effects->pendingInSector($sector) as $effect) {
                $this->outbox->deliverAfterCommit((int) $effect['id']);
            }
        }
    }

    private function checkSource(SectorCoordinates $source): void
    {
        $content = $this->files->exists($source) ? $this->files->load($source) : $this->sectors->previewGeneration($source);
        if ($content->hasBlackHole()) {
            throw new \RuntimeException('Source contains a black hole.');
        }
    }

    private function backup(string $path, SectorCoordinates $source, SectorCoordinates $target, array $stocks): void
    {
        $data = ['mineableStocks' => $stocks];
        foreach ([$source, $target] as $sector) {
            $data['sectors'][$sector->toKey()] = $this->files->exists($sector)
                ? file_get_contents($this->files->getPath($sector)) : null;
            if ($data['sectors'][$sector->toKey()] === false) { throw new \RuntimeException('Unable to back up sector.'); }
        }
        $json = json_encode($data, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT);
        $stream = fopen($path, 'xb');
        if (!$stream) { throw new \RuntimeException('A new backup path is required.'); }
        try {
            if (fwrite($stream, $json) !== strlen($json) || !fflush($stream) || !fsync($stream)) {
                throw new \RuntimeException('Incomplete sector backup.');
            }
        } finally { fclose($stream); }
    }

    private function choose(SectorCoordinates $source): SectorCoordinates
    {
        for ($distance = 25; ; $distance++) {
            $blocked = $this->excluded($source, $distance);
            foreach (self::shell($source, $distance) as $candidate) {
                if (!isset($blocked[$candidate->toKey()]) && $this->replaceable($candidate)) { return $candidate; }
            }
        }
    }

    /** Partition the six faces by the first axis reaching the Chebyshev radius. */
    public static function shell(SectorCoordinates $center, int $radius): \Generator
    {
        for ($axis = 0; $axis < 3; $axis++) {
            $a = $radius - ($axis > 0 ? 1 : 0);
            $b = $radius - ($axis > 1 ? 1 : 0);
            foreach ([-$radius, $radius] as $fixed) {
                for ($i = -$a; $i <= $a; $i++) {
                    for ($j = -$b; $j <= $b; $j++) {
                        if (($fixed + $i + $j) % 2 !== 0) { continue; }
                        yield match ($axis) {
                            0 => $center->add($fixed, $i, $j),
                            1 => $center->add($i, $fixed, $j),
                            2 => $center->add($i, $j, $fixed),
                        };
                    }
                }
            }
        }
    }

    /** Batch the whole shell. On apply use current locking reads for the selected destination only. */
    private function excluded(SectorCoordinates $center, int $radius, bool $lock = false): array
    {
        $blocked = [];
        $grid = new SectorGrid();
        foreach ($this->locations->exclusions($center, $radius, $lock) as [$point, $margin]) {
            if (abs($grid->getDistance($center, $point) - $radius) > $margin) { continue; }
            if ($lock) { return [$center->toKey() => true]; }
            $blocked[$point->toKey()] = true;
            for ($r = 1; $r <= $margin; $r++) {
                foreach (self::shell($point, $r) as $neighbor) { $blocked[$neighbor->toKey()] = true; }
            }
        }
        return $blocked;
    }

    private function replaceable(SectorCoordinates $sector): bool
    {
        if (!$this->files->exists($sector)) { return true; }
        $descriptor = $this->files->load($sector)->toDescriptor();
        if ($descriptor['returnToSpaceProgramMaterialDonations'] !== []) { return false; }
        return $this->naturalObjects($descriptor['objects']);
    }

    private function naturalObjects(array $data): bool
    {
        if (!empty($data['waypointBookmarks']) || !empty($data['harvestedByOthers'])
            || !empty($data['motorized']) || !empty($data['distinctiveFeature'])) { return false; }
        if (isset($data['type']) && !in_array($data['type'],
            ['star', 'solar_system', 'planet', 'asteroid', 'dust_cloud', 'black_hole'], true)) { return false; }
        foreach ($data as $child) {
            if (is_array($child) && !$this->naturalObjects($child)) { return false; }
        }
        return true;
    }
}
