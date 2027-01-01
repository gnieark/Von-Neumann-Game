<?php

declare(strict_types=1);

use VonNeumannGame\Database\SchemaInitializer;

final class LogbookSharingFixture
{
    /** Keep foreign keys active and isolate each run, including on the development MariaDB. */
    public static function withSchema(PDO $connection, bool $legacy, callable $test): void
    {
        $prefix = 'logbook_test_' . bin2hex(random_bytes(6)) . '_';
        $tables = [];
        foreach (['sector_effect_locks', 'players', 'neumann_probes', 'probe_operation_gates', 'probe_logbook_pages'] as $name) {
            $tables[$name] = $prefix . $name;
        }
        $db = new StorageTestPdo($connection, $tables);
        $schema = new SchemaInitializer($db->getAttribute(PDO::ATTR_DRIVER_NAME));
        $statements = (new ReflectionMethod($schema, 'statements'))->invoke($schema);
        try {
            foreach ($statements as $sql) {
                if (!preg_match('/^(?:CREATE TABLE IF NOT EXISTS |CREATE INDEX IF NOT EXISTS \w+ ON )(\w+)/', $sql, $match)
                    || !isset($tables[$match[1]])) {
                    continue;
                }
                if ($legacy) {
                    if ($sql === $schema->logbookPublicIndexStatement()) {
                        continue;
                    }
                    $sql = preg_replace('/^ +(?:public|suspend_logbook_sharing_on_contact_loss) .+\n/m', '', $sql);
                }
                $db->exec($sql);
            }
            $test($db);
        } finally {
            foreach (array_reverse($tables) as $table) {
                $connection->exec("DROP TABLE IF EXISTS $table");
            }
        }
    }

    /** Alice's default probe and drone, with ties on both order and creation time. */
    public static function seed(PDO $db): void
    {
        $db->exec("INSERT INTO players (id, username, default_probe_id, created_at, updated_at)
            VALUES (1, 'Alice', 10, '2026-01-01', '2026-01-01')");
        $db->exec("INSERT INTO neumann_probes
            (id, player_id, name, sector_x, sector_y, sector_z, status, entered_current_sector_at, created_at, updated_at)
            VALUES (10, 1, 'Alice', 0, 0, 0, 'idle', '2026-01-01', '2026-01-01', '2026-01-01'),
                   (20, 1, 'Drone', 1, 1, 0, 'idle', '2026-01-02', '2026-01-02', '2026-01-02')");
        $db->exec("INSERT INTO probe_operation_gates (probe_id) VALUES (10), (20)");
        $db->exec("INSERT INTO probe_logbook_pages
            (id, probe_id, title, content, sort_order, created_at, updated_at)
            VALUES (7, 10, 'Home', 'À bord', 1, '2026-01-01', '2026-01-01'),
                   (45, 20, 'I', 'Départ', 1, '2026-01-02', '2026-01-03'),
                   (31, 20, 'II', '<b>Étoile</b>', 5, '2026-01-04', '2026-01-04'),
                   (39, 20, 'III', 'Privé', 5, '2026-01-04', '2026-01-05'),
                   (12, 20, 'IV', 'Fin', 5, '2026-01-06', '2026-01-07')");
    }

    public static function snapshot(PDO $db): array
    {
        return [
            $db->query('SELECT * FROM neumann_probes ORDER BY id')->fetchAll(),
            $db->query('SELECT * FROM probe_logbook_pages ORDER BY probe_id, sort_order, created_at, id')->fetchAll(),
        ];
    }
}
