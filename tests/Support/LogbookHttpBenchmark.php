<?php

declare(strict_types=1);

use VonNeumannGame\Http\ApiKernel;
use VonNeumannGame\Repository\NeumannProbeRepository;
use VonNeumannGame\Repository\PlayerRepository;
use VonNeumannGame\Repository\StorageContainerRepository;
use VonNeumannGame\Sector\SectorContent;
use VonNeumannGame\Sector\SectorCoordinates;
use VonNeumannGame\Sector\SectorFileRepository;

// Exercise the real authenticated routes and JSON encoding without network transport.
// For a comparison run, preload the unmodified kernel from the previous commit.
function benchmarkLogbookResponses(StorageTestPdo $db, int $pdoId, bool $reference): void
{
    $root = sys_get_temp_dir() . '/logbook-http-' . bin2hex(random_bytes(6));
    try {
        $factory = LogbookSharingFixture::factory($root);
        (new SectorFileRepository("$root/universe"))->save(new SectorContent(SectorCoordinates::origin()));
        $now = gmdate('c');
        $db->exec("INSERT INTO players (id, username, default_probe_id, created_at, updated_at)
            VALUES (10001, 'Reader', 10001, '$now', '$now')");
        $db->exec("INSERT INTO neumann_probes (id, player_id, name, sector_x, sector_y, sector_z, status, entered_current_sector_at, created_at, updated_at)
            VALUES (10001, 10001, 'Reader', 0, 0, 0, 'idle', '$now', '$now', '$now')");
        $db->exec('INSERT INTO probe_operation_gates (probe_id) VALUES (10001)');
        (new StorageContainerRepository($db))->ensureCoreContainer((new NeumannProbeRepository($db))->findById(10001));
        $player = (new PlayerRepository($db))->findById(10001);
        $headers = ['Authorization' => 'Bearer ' . $factory->authService($db)->createSessionForPlayer($player)['token']];
        $api = $factory->apiKernel($db);
        echo 'API v' . ApiKernel::API_VERSION . " | median ms, peak KiB, SQL executions, movement reads, journal queries\n";
        echo "N owners pages | SCUT default | SCUT selected | local default | local selected\n";
        $fixed = [];
        foreach ([10, 100, 1000] as $n) {
            foreach ([1, $n] as $owners) {
                foreach ([4, 100] as $pages) {
                    $expected = seedJournals($db, $n, $owners, $pages);
                    echo "$n $owners $pages";
                    foreach (['network' => 'scut-network/2', 'sector' => 'sector'] as $key => $endpoint) {
                        $flags = $key === 'network' ? $expected + [10001 => false] : $expected;
                        foreach (['/api/probe', '/api/probe/10001'] as $prefix) {
                            $path = "$prefix/$endpoint";
                            echo measureLogbookResponse($api, $db, $pdoId, $headers, $path, $key, $flags, $reference, $fixed);
                        }
                    }
                    echo "\n";
                }
            }
        }
    } finally {
        if (is_dir($root)) {
            $files = new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS);
            foreach (new RecursiveIteratorIterator($files, RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
                $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
            }
            rmdir($root);
        }
    }
}

function measureLogbookResponse(
    ApiKernel $api, StorageTestPdo $db, int $pdoId, array $headers, string $path,
    string $key, array $flags, bool $reference, array &$fixed,
): string {
    $times = $peaks = [];
    for ($run = 0; $run <= 5; ++$run) {
        $db->metrics->reset();
        $movements = $journals = 0;
        $db->metrics->onExecute = static function (int $id, string $sql) use ($pdoId, &$movements, &$journals): void {
            verify($id === $pdoId, 'Unexpected connection');
            if (str_contains($sql, 'probe_logbook_pages')) {
                ++$journals;
                verify(str_contains($sql, 'has_public_logbook'), 'Unexpected journal read');
            } elseif (str_contains($sql, 'probe_movements') && str_starts_with($sql, 'SELECT * FROM')) {
                ++$movements;
            }
        };
        memory_reset_peak_usage();
        $base = memory_get_usage();
        $start = hrtime(true);
        $response = $api->handle('GET', $path, $headers);
        $body = json_encode($response->body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        if ($run > 0) {
            $times[] = (hrtime(true) - $start) / 1e6;
            $peaks[] = memory_get_peak_usage() - $base;
        }
        $db->metrics->onExecute = null;
        verify($response->status === 200, "$path HTTP $response->status");
        $rows = json_decode($body, true, flags: JSON_THROW_ON_ERROR)[$key]['probes'];
        verify(array_column($rows, 'id') === array_keys($flags), "$path unexpected membership or duplicates");
        verify($journals === ($reference ? 0 : 1), "$path unexpected journal query count");
        if (!$reference) {
            verify(array_column($rows, 'hasPublicLogbook', 'id') === $flags, "$path wrong visibility");
        }
        $queries = $db->metrics->queries;
        $candidateReads = $key === 'sector' ? 2 * count($flags) : 0;
        verify($movements >= $candidateReads, "$path missing movement reads");
        if ($run > 0) {
            $fixed[$path] ??= $queries - $candidateReads;
            verify($queries - $candidateReads === $fixed[$path], "$path non-constant SQL overhead ($queries queries)");
        }
        unset($rows, $body, $response);
    }
    sort($times);
    return sprintf(' | %.2f %.1f %d %d %d', $times[2], max($peaks) / 1024, $queries, $movements, $journals);
}
