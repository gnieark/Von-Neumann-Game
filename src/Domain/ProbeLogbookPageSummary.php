<?php

declare(strict_types=1);

namespace VonNeumannGame\Domain;

readonly class ProbeLogbookPageSummary
{
    public function __construct(
        public int $id,
        public int $probeId,
        public string $title,
        public int $sortOrder,
        public string $createdAt,
        public string $updatedAt,
        public bool $public,
    ) {}
}
