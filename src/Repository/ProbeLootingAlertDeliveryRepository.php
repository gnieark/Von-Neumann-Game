<?php

declare(strict_types=1);

namespace VonNeumannGame\Repository;

use PDO;

/** Proof and alert must be committed together by the caller. Proofs outlive deleted alerts. */
final class ProbeLootingAlertDeliveryRepository
{
    public function __construct(private readonly PDO $pdo) {}

    public function deliverOnce(string $eventKey, int $probeId, string $now, callable $createAlert): bool
    {
        if (!$this->pdo->inTransaction()) { throw new \LogicException('Alert delivery requires an owning transaction.'); }
        $sql = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
            ? 'INSERT INTO probe_looting_alert_deliveries(event_key,probe_id,delivered_at) VALUES(?,?,?) ON DUPLICATE KEY UPDATE event_key=event_key'
            : 'INSERT INTO probe_looting_alert_deliveries(event_key,probe_id,delivered_at) VALUES(?,?,?) ON CONFLICT(event_key,probe_id) DO NOTHING';
        $query = $this->pdo->prepare($sql);
        $query->execute([$eventKey, $probeId, $now]);
        if ($query->rowCount() !== 1) { return false; }
        $createAlert();
        return true;
    }
}
