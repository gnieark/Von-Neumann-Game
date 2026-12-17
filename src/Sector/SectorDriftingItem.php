<?php

declare(strict_types=1);

namespace VonNeumannGame\Sector;

use VonNeumannGame\Domain\ProbeInventory;

final class SectorDriftingItem extends UniverseObject
{
    public static function reliquary(string $uid, float $space): self
    {
        return new self('drifting-reliquary-' . $uid, \VonNeumannGame\Domain\ProbeItem::RELIQUARY_NAME,
            \VonNeumannGame\Domain\ProbeItem::TYPE_RELIQUARY, 1, $space,
            description: 'A strange, hermetically sealed casket covered in undecipherable inscriptions. Its craftsmanship suggests a technology long since lost.');
    }

    public static function reliquaryUid(string $objectId): string
    {
        if (!preg_match('/^drifting-reliquary-(itm_[a-f0-9]{24})$/D', $objectId, $match)) {
            throw new \LogicException('Invalid Reliquary identity.');
        }
        return $match[1];
    }

    public static function objectIdForItemType(string $itemType, ?string $originPlanetId = null): string
    {
        return 'drifting-item-' . preg_replace('/[^a-z0-9_]+/', '-', strtolower($itemType))
            . ($itemType === \VonNeumannGame\Domain\ProbeItem::TYPE_BIOLOGICAL_ARCHIVE
                ? '-' . hash('sha256', \VonNeumannGame\Domain\BiologicalArchive::origin(['originPlanetId' => $originPlanetId])) : '');
    }

    public function __construct(
        string $id,
        ?string $name,
        private readonly string $itemType,
        private readonly int $quantity,
        private readonly float $containerSpace,
        private readonly string $capacityUnit = ProbeInventory::CAPACITY_UNIT,
        ?string $description = null,
        array $waypointBookmarks = [],
        private readonly ?string $originPlanetId = null,
    ) {
        if ($itemType === \VonNeumannGame\Domain\ProbeItem::TYPE_BIOLOGICAL_ARCHIVE) {
            \VonNeumannGame\Domain\BiologicalArchive::origin(['originPlanetId' => $originPlanetId]);
        }
        parent::__construct($id, $name, UniverseObjectType::DriftingItem, 0.0, 0.0, $description, $waypointBookmarks);
    }

    public function getOriginPlanetId(): ?string
    {
        return $this->originPlanetId;
    }

    public function getItemType(): string
    {
        return $this->itemType;
    }

    public function getQuantity(): int
    {
        return $this->quantity;
    }

    public function getContainerSpace(): float
    {
        return $this->containerSpace;
    }

    public function getCapacityUnit(): string
    {
        return $this->capacityUnit;
    }

    public function withQuantity(int $quantity): self
    {
        return new self(
            $this->getId(),
            $this->getName(),
            $this->itemType,
            max(0, $quantity),
            $this->containerSpace,
            $this->capacityUnit,
            $this->getDescription(),
            $this->getWaypointBookmarks(),
            $this->originPlanetId,
        );
    }

    public function toArray(): array
    {
        return parent::toArray() + [
            'itemType' => $this->itemType,
            'quantity' => $this->quantity,
            'containerSpace' => $this->containerSpace,
            'capacityUnit' => $this->capacityUnit,
        ] + ($this->originPlanetId === null ? [] : ['originPlanetId' => $this->originPlanetId]);
    }

    public static function fromArray(array $data): self
    {
        return new self(
            (string) $data['id'],
            $data['name'] ?? null,
            (string) ($data['itemType'] ?? ''),
            max(0, (int) ($data['quantity'] ?? 0)),
            round(max(0.0, (float) ($data['containerSpace'] ?? 0.0)), 4),
            (string) ($data['capacityUnit'] ?? ProbeInventory::CAPACITY_UNIT),
            $data['description'] ?? null,
            is_array($data['waypointBookmarks'] ?? null) ? $data['waypointBookmarks'] : [],
            $data['originPlanetId'] ?? null,
        );
    }
}
