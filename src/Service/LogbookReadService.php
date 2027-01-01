<?php

declare(strict_types=1);

namespace VonNeumannGame\Service;

use VonNeumannGame\Domain\NeumannProbe;
use VonNeumannGame\Domain\Player;
use VonNeumannGame\Domain\ProbeLogbookPage;
use VonNeumannGame\Domain\ProbeLogbookPageSummary;
use VonNeumannGame\Domain\ProbeStatus;
use VonNeumannGame\Repository\NeumannProbeRepository;
use VonNeumannGame\Repository\PlayerRepository;
use VonNeumannGame\Repository\ProbeAdmissionClosedException;
use VonNeumannGame\Repository\ProbeLogbookRepository;

final readonly class LogbookReadService
{
    public function __construct(
        private PlayerRepository $players,
        private NeumannProbeRepository $probes,
        private ProbeMovementService $movements,
        private ScutNetworkService $scut,
        private ProbeLogbookRepository $pages,
    ) {}

    /** @return array{pages: list<ProbeLogbookPageSummary>, total: int} */
    public function listPages(Player $player, int $authorId, ?int $readerId, int $limit, int $offset): array
    {
        $access = $this->access($player, $authorId, $readerId);
        if ($access === LogbookReadAccess::Suspended) {
            return ['pages' => [], 'total' => 0];
        }

        $publicOnly = $access === LogbookReadAccess::PublicPages;
        return [
            'pages' => $this->pages->listByProbe($authorId, $limit, $offset, $publicOnly),
            'total' => $this->pages->countByProbe($authorId, $publicOnly),
        ];
    }

    public function readPage(Player $player, int $authorId, ?int $readerId, int $pageId): ProbeLogbookPage
    {
        $access = $this->access($player, $authorId, $readerId);
        if ($access === LogbookReadAccess::Suspended) {
            throw $this->notFound();
        }

        return $this->pages->findByIdForProbe($pageId, $authorId, $access === LogbookReadAccess::PublicPages)
            ?? throw $this->notFound();
    }

    private function access(Player $player, int $authorId, ?int $readerId): LogbookReadAccess
    {
        $default = $this->currentProbe($player->defaultProbeId, $player->id) ?? throw $this->notFound();
        $readerId ??= $default->id;
        $reader = $readerId === $default->id ? $default : $this->currentProbe($readerId, $player->id);
        if ($reader === null) {
            throw $this->notFound();
        }

        $author = match ($authorId) {
            $default->id => $default,
            $reader->id => $reader,
            default => $this->currentProbe($authorId) ?? throw $this->notFound(),
        };
        $owner = $author->playerId === $player->id;
        if ($owner) {
            // A second drone cannot extend the owner's control range.
            if (!$this->inContact($default, $author)) {
                throw new ObservationAccessException('probe_not_in_same_sector',
                    'This probe can only be controlled when it is in the same sector as the default probe or inside the same SCUT network coverage.', 422);
            }
            $this->movements->ensureProbeOperational($author);
        }

        if (!$this->operational($default) || !$this->operational($reader) || !$this->inContact($default, $reader)) {
            throw $this->notFound();
        }
        if ($owner) {
            return LogbookReadAccess::Owner;
        }
        if (!$this->operational($author) || !$this->inContact($reader, $author)) {
            throw $this->notFound();
        }

        // The author's control link can use an entirely different network.
        if ($author->suspendLogbookSharingOnContactLoss) {
            $homeId = $this->players->findById($author->playerId)?->defaultProbeId;
            if ($homeId !== $author->id) {
                $home = $this->currentProbe($homeId, $author->playerId);
                if ($home === null || !$this->operational($home) || !$this->inContact($home, $author)) {
                    return LogbookReadAccess::Suspended;
                }
            }
        }
        return LogbookReadAccess::PublicPages;
    }

    private function currentProbe(?int $id, ?int $playerId = null): ?NeumannProbe
    {
        $probe = $id === null ? null : $this->probes->findById($id);
        if ($probe === null || ($playerId !== null && $probe->playerId !== $playerId)) {
            return null;
        }
        try {
            $current = $this->movements->refreshProbeMovementState($probe);
        } catch (ProbeAdmissionClosedException) {
            return null;
        }
        // Terminal movement can return a replacement. Never substitute it for a requested probe.
        return $current->id === $id ? $current : null;
    }

    private function operational(NeumannProbe $probe): bool
    {
        return !in_array($probe->status, [ProbeStatus::Dead, ProbeStatus::TrappedByBlackHole], true);
    }

    private function inContact(NeumannProbe $first, NeumannProbe $second): bool
    {
        return $this->scut->canSectorsCommunicate($first->currentSector, $second->currentSector);
    }

    private function notFound(): ObservationAccessException
    {
        return new ObservationAccessException('not_found', 'Logbook not found.', 404);
    }
}
