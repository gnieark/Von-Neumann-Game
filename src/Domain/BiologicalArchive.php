<?php

declare(strict_types=1);

namespace VonNeumannGame\Domain;

/** Planet identities are public; absolute coordinates never travel with cargo. */
final class BiologicalArchive
{
    public const ORIGIN_KEY = 'originPlanetId';

    public static function origin(array $metadata): string
    {
        $origin = $metadata[self::ORIGIN_KEY] ?? null;
        if (!is_string($origin) || trim($origin) === '') {
            throw new \RuntimeException('Biological archive provenance is missing; run the explicit archive provenance migration.');
        }
        return $origin;
    }
}
