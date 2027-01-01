<?php

declare(strict_types=1);

namespace VonNeumannGame\Domain;

final readonly class ProbeLogbookPage extends ProbeLogbookPageSummary
{
    public function __construct(
        int $id,
        int $probeId,
        string $title,
        int $sortOrder,
        string $createdAt,
        string $updatedAt,
        bool $public,
        public string $content,
    ) {
        parent::__construct($id, $probeId, $title, $sortOrder, $createdAt, $updatedAt, $public);
    }

    /** Identifies the text under review independently of visibility, rank and presentation. */
    public function contentReference(): string
    {
        return hash('sha256', json_encode([$this->probeId, $this->id, $this->title, $this->content], JSON_THROW_ON_ERROR));
    }
}
