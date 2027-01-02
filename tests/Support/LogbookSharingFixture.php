<?php

declare(strict_types=1);

use VonNeumannGame\AppFactory;
use VonNeumannGame\Database\SchemaInitializer;
use VonNeumannGame\Repository\NeumannProbeRepository;
use VonNeumannGame\Repository\PlayerRepository;
use VonNeumannGame\Repository\ProbeDamageWarningRepository;
use VonNeumannGame\Repository\ScutNetworkRepository;
use VonNeumannGame\Repository\ScutRelayRepository;
use VonNeumannGame\Repository\StorageContainerRepository;
use VonNeumannGame\Sector\SectorCoordinates;
use VonNeumannGame\Service\ScutNetworkService;

final class LogbookSharingFixture
{
    public static function factory(string $root): AppFactory
    {
        mkdir("$root/config", 0700, true);
        foreach (['app' => ['universePath' => 'universe'], 'redis' => ['rateLimit' => ['enabled' => false]],
            'gameplay' => [], 'universe' => [], 'database' => ['driver' => 'sqlite', 'path' => 'game.sqlite']] as $name => $config) {
            file_put_contents("$root/config/$name.json", json_encode($config, JSON_THROW_ON_ERROR));
        }
        return new AppFactory($root);
    }

    /** Alice on A, her drone on A and B, Bob on B, Chloé and David together outside both networks. */
    public static function api(string $root): array
    {
        $factory = self::factory($root);
        $db = $factory->pdo(initializeSchema: true);
        $players = new PlayerRepository($db);
        $probes = new NeumannProbeRepository($db);
        $auth = $factory->authService($db);
        $scut = new ScutNetworkService(new ScutRelayRepository($db), new ScutNetworkRepository($db), $probes, new ProbeDamageWarningRepository($db));
        $center = new SectorCoordinates(12004, 4006, 12);
        foreach (['A' => -8, 'B' => 8] as $name => $offset) {
            $scut->turnOnRelay($scut->createOffRelay($center->add($offset, 0, 0))->id, $name);
        }
        $ships = $headers = [];
        foreach (['Alice' => -16, 'Bob' => 16, 'Chloe' => 50, 'David' => 50] as $name => $offset) {
            $player = $players->createPlayer($name, null, homeSector: $center->add($offset, 0, 0));
            $ships[$name] = $probes->createForPlayer($player->id, $name, $player->homeSector);
            $headers[$name] = ['Authorization' => 'Bearer ' . $auth->createSessionForPlayer($player)['token']];
        }
        $ships['drone'] = $probes->createForPlayer($ships['Alice']->playerId, 'Drone', $center);
        $containers = new StorageContainerRepository($db);
        foreach ($ships as $ship) {
            $containers->ensureCoreContainer($ship);
        }
        return [$factory->apiKernel($db), $db, $ships, $headers, $scut];
    }

    /** Keep foreign keys active and isolate each run, including on the development MariaDB. */
    public static function withSchema(PDO $connection, bool $legacy, callable $test, bool $withScut = false, bool $fullSchema = false): void
    {
        $prefix = 'log_' . bin2hex(random_bytes(6)) . '_';
        $schema = new SchemaInitializer($connection->getAttribute(PDO::ATTR_DRIVER_NAME));
        $statements = (new ReflectionMethod($schema, 'statements'))->invoke($schema);
        $tables = [];
        $names = ['sector_effect_locks', 'players', 'neumann_probes', 'probe_operation_gates', 'probe_logbook_pages'];
        if ($withScut) {
            array_push($names, 'probe_movements', 'scut_networks', 'scut_relays', 'scut_covered_sectors');
        }
        foreach ($statements as $sql) {
            if (preg_match('/^CREATE TABLE IF NOT EXISTS (\w+)/', $sql, $match)
                && ($fullSchema || in_array($match[1], $names, true))) {
                $tables[$match[1]] = $prefix . $match[1];
            }
        }
        $db = new StorageTestPdo($connection, $tables);
        try {
            foreach ($statements as $sql) {
                if (!preg_match('/^(?:CREATE TABLE IF NOT EXISTS |CREATE (?:UNIQUE )?INDEX IF NOT EXISTS \w+ ON )(\w+)/', $sql, $match)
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
