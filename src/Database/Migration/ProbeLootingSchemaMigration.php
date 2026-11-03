<?php

declare(strict_types=1);

namespace VonNeumannGame\Database\Migration;

use PDO;
use VonNeumannGame\Database\SchemaInitializer;

/** Explicit offline upgrade. Never updates player activity or historical transfer payloads. */
final class ProbeLootingSchemaMigration
{
    public function __construct(private readonly PDO $pdo) {}

    public function run(bool $apply): array
    {
        if ($this->pdo->inTransaction()) { throw new \LogicException('Schema migration requires a maintenance connection.'); }
        $mysql = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $schema = new SchemaInitializer($mysql ? 'mysql' : 'sqlite');
        $columns = $mysql
            ? array_column($this->pdo->query('SHOW COLUMNS FROM sector_storage_transfers')->fetchAll(PDO::FETCH_ASSOC), 'Field')
            : array_column($this->pdo->query('PRAGMA table_info(sector_storage_transfers)')->fetchAll(PDO::FETCH_ASSOC), 'name');
        if ($columns === []) { throw new \RuntimeException('Missing canonical sector storage schema.'); }
        $this->pdo->query('SELECT last_game_action_at FROM players LIMIT 0');
        $this->pdo->query('SELECT id FROM neumann_probes LIMIT 0');
        $invalid = $this->pdo->query("SELECT COUNT(*) FROM sector_storage_transfers WHERE external_storage_kind NOT IN ('depot','detached','container')")->fetchColumn();
        if ((int) $invalid !== 0) { throw new \RuntimeException('Unknown external storage kind.'); }
        $missing = array_diff_key($schema->probeLootingTransferColumns(), array_flip($columns));
        if (!$mysql && $this->pdo->query('PRAGMA foreign_key_check')->fetch() !== false) { throw new \RuntimeException('Existing foreign key violation.'); }
        $missingTables = [];
        $requiredTables = [
            'player_probe_inspections' => 'player_id,probe_id,inspected_at,observed_activity_at',
            'probe_looting_alert_deliveries' => 'event_key,probe_id,delivered_at',
            'probe_looting_activity_initialization' => 'initialization_key,initialized_at,player_count',
        ];
        foreach ($requiredTables as $table => $requiredColumns) {
            $exists = $mysql
                ? $this->pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='$table'")->fetchColumn()
                : $this->pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='$table'")->fetchColumn();
            if ((int) $exists === 0) { $missingTables[] = $table; }
            else { $this->pdo->query("SELECT $requiredColumns FROM $table LIMIT 0"); }
        }
        $checks = $mysql ? $this->checks() : [];
        $constraintReady = $mysql
            ? count($checks) === 1 && str_contains($checks[0]['CHECK_CLAUSE'], "'container'")
            : str_contains((string) $this->pdo->query("SELECT sql FROM sqlite_master WHERE name='sector_storage_transfers'")->fetchColumn(), "'container'");
        $indexNames = $mysql
            ? array_column($this->pdo->query('SHOW INDEX FROM sector_storage_transfers')->fetchAll(PDO::FETCH_ASSOC), 'Key_name')
            : $this->pdo->query("SELECT name FROM sqlite_master WHERE type='index' AND tbl_name='sector_storage_transfers'")->fetchAll(PDO::FETCH_COLUMN);
        $missingIndexes = array_diff(['idx_sector_transfers_source_probe', 'idx_sector_transfers_source_player'], $indexNames);
        $plan = ['apply' => $apply, 'missingColumns' => array_keys($missing), 'missingTables' => $missingTables,
            'missingIndexes' => array_values($missingIndexes), 'constraintReady' => $constraintReady,
            'changeRequired' => $missing !== [] || $missingTables !== [] || $missingIndexes !== [] || !$constraintReady, 'activityReset' => false];
        if (!$apply) { return $plan; }
        foreach ($missing as $name => $definition) { $this->pdo->exec("ALTER TABLE sector_storage_transfers ADD COLUMN $name $definition"); }
        if ($mysql) {
            $checks = $this->checks();
            if (count($checks) !== 1 || !str_contains($checks[0]['CHECK_CLAUSE'], "'container'")) {
                // Redefinition removes MariaDB's inline column constraint. A rerun
                // after any committed DDL repairs the remaining missing pieces.
                $this->pdo->exec('ALTER TABLE sector_storage_transfers MODIFY COLUMN external_storage_kind VARCHAR(255) COLLATE utf8mb4_bin NOT NULL');
                foreach ($this->checks() as $check) {
                    if (!preg_match('/^[a-zA-Z0-9_]+$/D', $check['CONSTRAINT_NAME'])) { throw new \RuntimeException('Unexpected constraint name.'); }
                    $this->pdo->exec('ALTER TABLE sector_storage_transfers DROP CONSTRAINT `' . $check['CONSTRAINT_NAME'] . '`');
                }
                $this->pdo->exec("ALTER TABLE sector_storage_transfers ADD CONSTRAINT chk_sector_external_kind CHECK(external_storage_kind IN ('depot','detached','container'))");
            }
        } else {
            $this->rebuildSqliteConstraint();
        }
        foreach ($schema->probeLootingStatements() as $statement) { $this->pdo->exec($statement); }
        return ['apply' => true, 'addedColumns' => array_keys($missing), 'activityReset' => false];
    }

    private function rebuildSqliteConstraint(): void
    {
        $ddl = $this->pdo->query("SELECT sql FROM sqlite_master WHERE name='sector_storage_transfers' AND type='table'")->fetchColumn();
        if (str_contains($ddl, "'container'")) { return; }
        $next = preg_replace('/CREATE TABLE (?:IF NOT EXISTS )?["`]?sector_storage_transfers["`]?/i', 'CREATE TABLE sector_storage_transfers_looting_next', $ddl, 1);
        $next = preg_replace('/CHECK\s*\(\s*external_storage_kind\s+IN\s*\([^)]*\)\s*\)/i', "CHECK(external_storage_kind IN ('depot','detached','container'))", $next, 1, $count);
        if ($count !== 1) { throw new \RuntimeException('Unexpected external storage constraint.'); }
        $indexes = $this->pdo->query("SELECT sql FROM sqlite_master WHERE type IN ('index','trigger') AND tbl_name='sector_storage_transfers' AND sql IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN);
        $sequence = $this->pdo->query("SELECT seq FROM sqlite_sequence WHERE name='sector_storage_transfers'")->fetchColumn();
        $foreignKeys = (int) $this->pdo->query('PRAGMA foreign_keys')->fetchColumn();
        $this->pdo->exec('PRAGMA foreign_keys=OFF');
        $this->pdo->beginTransaction();
        try {
            $this->pdo->exec($next);
            $this->pdo->exec('INSERT INTO sector_storage_transfers_looting_next SELECT * FROM sector_storage_transfers');
            $this->pdo->exec('DROP TABLE sector_storage_transfers');
            $this->pdo->exec('ALTER TABLE sector_storage_transfers_looting_next RENAME TO sector_storage_transfers');
            foreach ($indexes as $index) { $this->pdo->exec($index); }
            if ($sequence !== false) { $this->pdo->prepare("UPDATE sqlite_sequence SET seq=MAX(seq,?) WHERE name='sector_storage_transfers'")->execute([$sequence]); }
            if ($this->pdo->query('PRAGMA foreign_key_check')->fetch() !== false) { throw new \RuntimeException('Foreign key validation failed.'); }
            $this->pdo->commit();
        } catch (\Throwable $error) {
            if ($this->pdo->inTransaction()) { $this->pdo->rollBack(); }
            throw $error;
        } finally { $this->pdo->exec('PRAGMA foreign_keys=' . $foreignKeys); }
    }

    private function checks(): array
    {
        $rows = $this->pdo->query("SELECT c.CONSTRAINT_NAME,c.CHECK_CLAUSE FROM information_schema.CHECK_CONSTRAINTS c JOIN information_schema.TABLE_CONSTRAINTS t ON t.CONSTRAINT_SCHEMA=c.CONSTRAINT_SCHEMA AND t.CONSTRAINT_NAME=c.CONSTRAINT_NAME WHERE t.CONSTRAINT_SCHEMA=DATABASE() AND t.TABLE_NAME='sector_storage_transfers'")->fetchAll(PDO::FETCH_ASSOC);
        return array_values(array_filter($rows, static fn(array $row): bool => str_contains($row['CHECK_CLAUSE'], 'external_storage_kind')));
    }
}
