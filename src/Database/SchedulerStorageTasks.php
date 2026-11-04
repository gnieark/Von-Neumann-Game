<?php

declare(strict_types=1);

namespace VonNeumannGame\Database;

use VonNeumannGame\Domain\Manny;

/** Only these storage/inspection branches and their empty-cargo returns are SQL-only. */
final class SchedulerStorageTasks
{
    public static function supports(?string $task, array $payload): bool
    {
        if ($task === 'transferring_sector_storage') { return true; }
        if ($task === Manny::TASK_INSPECTING_SECTOR_OBJECT) { return ($payload['target']['type'] ?? null) === 'probe'; }
        if (!in_array($task, [Manny::TASK_RETURNING, Manny::TASK_WAITING_FOR_SPACE], true)) { return false; }
        return ($payload['lastTask'] ?? null) === 'transferring_sector_storage'
            || (($payload['lastTask'] ?? null) === Manny::TASK_INSPECTING_SECTOR_OBJECT && ($payload['target']['type'] ?? null) === 'probe');
    }
}
