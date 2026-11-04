<?php

declare(strict_types=1);
require_once __DIR__ . '/ProbeLootingTransferFixture.php';

/** Faults run after the actual SQL statement, on either engine, including isolated table names. */
final class StorageRetryFaults
{
    public ?Closure $after = null;
    public function __construct(public array $tables = []) {}
    public function once(string $fragment, int $code, ?Closure $then = null): void
    {
        $this->after = function (string $sql) use ($fragment, $code, $then): void {
            if (!str_contains($sql, $fragment)) { return; }
            $this->after = $then;
            $error = new PDOException('PRIVATE SQL payload must not escape');
            $error->errorInfo = ['HY000', $code, 'PRIVATE'];
            throw $error;
        };
    }
}
final class StorageRetryStatement extends PDOStatement
{
    protected function __construct(private StorageRetryFaults $faults) {}
    public function execute(?array $params = null): bool
    {
        $ok = parent::execute($params);
        if ($this->faults->after !== null) { ($this->faults->after)(strtr($this->queryString, array_flip($this->faults->tables)), $params); }
        return $ok;
    }
}
function storageRetryScheduler(PDO $db, array $f, ?Closure $observer = null): \VonNeumannGame\Service\SchedulerService
{
    $movements = new \VonNeumannGame\Repository\ProbeMovementRepository($db);
    $movement = new \VonNeumannGame\Service\ProbeMovementService($f['probes'], $movements, new \VonNeumannGame\Repository\VisitedSectorRepository($db), $f['events'], $f['sectors']);
    return new \VonNeumannGame\Service\SchedulerService($f['events'], $f['probes'], $movements, $movement, $f['mining'], storageObserver: $observer);
}
