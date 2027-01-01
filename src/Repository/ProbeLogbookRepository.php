<?php

declare(strict_types=1);

namespace VonNeumannGame\Repository;

use PDO;
use VonNeumannGame\Domain\ProbeLogbookPage;
use VonNeumannGame\Domain\ProbeLogbookPageSummary;

final class ProbeLogbookRepository
{
    private const SUMMARY_COLUMNS = 'id, probe_id, title, sort_order, created_at, updated_at, public';

    public function __construct(private readonly PDO $pdo) {}

    public function create(int $probeId, string $title, string $content, bool $public = false): ProbeLogbookPage
    {
        $now = gmdate('c');
        $sortOrder = $this->nextSortOrder($probeId);
        $stmt = $this->pdo->prepare(
            'INSERT INTO probe_logbook_pages
             (probe_id, title, content, sort_order, created_at, updated_at, public)
             VALUES (:probe_id, :title, :content, :sort_order, :created_at, :updated_at, :public)'
        );
        $stmt->execute([
            'probe_id' => $probeId,
            'title' => $title,
            'content' => $content,
            'sort_order' => $sortOrder,
            'created_at' => $now,
            'updated_at' => $now,
            'public' => (int) $public,
        ]);

        return $this->findByIdForProbe((int) $this->pdo->lastInsertId(), $probeId) ?? throw new \RuntimeException('Logbook page creation failed.');
    }

    public function findByIdForProbe(int $id, int $probeId, bool $publicOnly = false): ?ProbeLogbookPage
    {
        // Compute the rank in the same snapshot as the public detail, including ties.
        $rank = $publicOnly ? ',
            (SELECT COUNT(*) FROM probe_logbook_pages earlier
             WHERE earlier.probe_id = p.probe_id AND earlier.public = 1
               AND (earlier.sort_order, earlier.created_at, earlier.id) < (p.sort_order, p.created_at, p.id)
            ) + 1 AS public_rank' : '';
        $stmt = $this->pdo->prepare(
            'SELECT ' . self::SUMMARY_COLUMNS . ', content' . $rank . ' FROM probe_logbook_pages p
             WHERE id = :id AND ' . $this->probeFilter($publicOnly)
        );
        $stmt->execute([
            'id' => $id,
            'probe_id' => $probeId,
        ]);
        $row = $stmt->fetch();

        if (!$row) {
            return null;
        }
        if ($publicOnly) {
            $row['sort_order'] = $row['public_rank'];
        }
        return new ProbeLogbookPage(...$this->metadata($row), content: (string) $row['content']);
    }

    /**
     * @return list<ProbeLogbookPageSummary>
     */
    public function listByProbe(int $probeId, int $limit = 10, int $offset = 0, bool $publicOnly = false): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT ' . self::SUMMARY_COLUMNS . ' FROM probe_logbook_pages
             WHERE ' . $this->probeFilter($publicOnly) . '
             ORDER BY sort_order ASC, created_at ASC, id ASC
             LIMIT :limit OFFSET :offset'
        );
        $stmt->bindValue(':probe_id', $probeId, PDO::PARAM_INT);
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        $pages = [];
        foreach ($stmt->fetchAll() as $position => $row) {
            if ($publicOnly) {
                $row['sort_order'] = $offset + $position + 1;
            }
            $pages[] = new ProbeLogbookPageSummary(...$this->metadata($row));
        }
        return $pages;
    }

    public function countByProbe(int $probeId, bool $publicOnly = false): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM probe_logbook_pages WHERE ' . $this->probeFilter($publicOnly));
        $stmt->execute(['probe_id' => $probeId]);

        return (int) $stmt->fetchColumn();
    }

    private function probeFilter(bool $publicOnly): string
    {
        return $publicOnly ? 'probe_id = :probe_id AND public = 1' : 'probe_id = :probe_id';
    }

    public function update(
        ProbeLogbookPage $page,
        ?string $title = null,
        ?string $content = null,
        ?bool $public = null,
    ): ProbeLogbookPage {
        $changes = array_filter([
            'title' => $title,
            'content' => $content,
            'public' => $public === null ? null : (int) $public,
        ], static fn($value): bool => $value !== null);
        if (!$changes) {
            throw new \InvalidArgumentException('A logbook update requires at least one field.');
        }
        $changes['updated_at'] = gmdate('c');
        $assignments = array_map(static fn(string $column): string => "$column = :$column", array_keys($changes));
        $stmt = $this->pdo->prepare(
            'UPDATE probe_logbook_pages SET ' . implode(', ', $assignments) . '
             WHERE id = :id AND probe_id = :probe_id'
        );
        $stmt->execute($changes + ['id' => $page->id, 'probe_id' => $page->probeId]);

        return $this->findByIdForProbe($page->id, $page->probeId) ?? throw new \RuntimeException('Logbook page update failed.');
    }

    public function delete(ProbeLogbookPage $page): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM probe_logbook_pages WHERE id = :id AND probe_id = :probe_id');
        $stmt->execute([
            'id' => $page->id,
            'probe_id' => $page->probeId,
        ]);
    }

    private function nextSortOrder(int $probeId): int
    {
        $stmt = $this->pdo->prepare('SELECT COALESCE(MAX(sort_order), 0) + 1 FROM probe_logbook_pages WHERE probe_id = :probe_id');
        $stmt->execute(['probe_id' => $probeId]);

        return max(1, (int) $stmt->fetchColumn());
    }

    private function metadata(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'probeId' => (int) $row['probe_id'],
            'title' => (string) $row['title'],
            'sortOrder' => (int) $row['sort_order'],
            'createdAt' => (string) $row['created_at'],
            'updatedAt' => (string) $row['updated_at'],
            'public' => (bool) $row['public'],
        ];
    }
}
