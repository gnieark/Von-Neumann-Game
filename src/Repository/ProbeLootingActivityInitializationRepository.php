<?php

declare(strict_types=1);

namespace VonNeumannGame\Repository;

use PDO;
use VonNeumannGame\Database\StorageTransaction;

final class ProbeLootingActivityInitializationRepository
{
    private const KEY = 'probe-looting-launch';
    public function __construct(private readonly PDO $pdo) {}

    public function status(): ?array
    {
        $query = $this->pdo->prepare('SELECT * FROM probe_looting_activity_initialization WHERE initialization_key=?');
        $query->execute([self::KEY]);
        return $query->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** Maintenance only. The unique insert also serializes concurrent initialization attempts. */
    public function initialize(string $now): array
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:sP', $now);
        if ($date === false || $date->format('c') !== $now || !str_ends_with($now, '+00:00')) {
            throw new \InvalidArgumentException('Initialization requires a canonical UTC timestamp.');
        }
        return (new StorageTransaction($this->pdo))->run(function () use ($now): array {
            if ($this->status() !== null) { throw new \RuntimeException('Activity was already initialized; refusing a second reset.'); }
            $count = (int) $this->pdo->query('SELECT COUNT(*) FROM players')->fetchColumn();
            $this->pdo->prepare('INSERT INTO probe_looting_activity_initialization(initialization_key,initialized_at,player_count) VALUES(?,?,?)')
                ->execute([self::KEY, $now, $count]);
            $this->pdo->prepare('UPDATE players SET last_game_action_at=?')->execute([$now]);
            return $this->status();
        });
    }
}
