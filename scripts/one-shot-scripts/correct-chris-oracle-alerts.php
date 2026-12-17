<?php
declare(strict_types=1);

use VonNeumannGame\AppFactory;
use VonNeumannGame\Domain\BiologicalArchive;
use VonNeumannGame\Repository\PlayerRepository;
use VonNeumannGame\Sector\PlayerReferenceFrame;
use VonNeumannGame\Sector\SectorCoordinates;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

// Audited legacy delivery alerts, linked to surviving, provenance-migrated containers.
// Only their message is changed. Their identities, timestamps and read state stay intact.
$targets = [4391 => 167, 4420 => 167, 8367 => 954, 8461 => 863, 9172 => 764,
    12094 => 1140, 12493 => 1139, 12494 => 1139, 12495 => 1138, 12497 => 1139, 12498 => 1138];
$options = ['database-config' => 'config/database.json'];
$apply = false;
foreach (array_slice($argv, 1) as $argument) {
    if ($argument === '--apply') { $apply = true; }
    elseif ($argument === '--dry-run') { $apply = false; }
    elseif ($argument === '--help') {
        echo "Usage: php scripts/one-shot-scripts/correct-chris-oracle-alerts.php [--database-config=PATH] [--dry-run | --apply --backup=NEW_JSON]\n";
        exit(0);
    } elseif (preg_match('/^--(database-config|backup)=(.+)$/', $argument, $match)) { $options[$match[1]] = $match[2]; }
    else { throw new InvalidArgumentException('Unknown argument: ' . $argument); }
}
if ($apply && !isset($options['backup'])) { throw new InvalidArgumentException('--apply requires --backup=NEW_JSON.'); }

$pdo = (new AppFactory(dirname(__DIR__, 2)))->pdo($options['database-config'], initializeSchema: false);
$lock = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
$pdo->beginTransaction();
try {
    $player = (new PlayerRepository($pdo))->findById(167);
    if ($player === null || $player->username !== 'Chris') { throw new RuntimeException('Chris identity does not match the audited player.'); }
    $frame = new PlayerReferenceFrame($player->homeSector);
    $missions = [];
    foreach ($pdo->query("SELECT id,metadata_json FROM probe_missions WHERE player_id=167 AND type='first_contact.oracle'")->fetchAll(PDO::FETCH_ASSOC) as $mission) {
        $metadata = json_decode($mission['metadata_json'], true, 512, JSON_THROW_ON_ERROR);
        $origin = $metadata['planetId'];
        if (isset($missions[$origin])) { throw new RuntimeException('Multiple missions for one origin.'); }
        $s = $metadata['sector'];
        $relative = $frame->globalToRelative(new SectorCoordinates((int) $s['x'], (int) $s['y'], (int) $s['z']));
        $missions[$origin] = ['missionId' => (int) $mission['id'], 'relative' => $relative];
    }
    $template = 'Both biological archives have been delivered. The mission appears complete, but it will take decades before communication with this planet becomes possible. Returning to the requesting planet in relative sector (%d, %d, %d) would be advisable.';
    $legacyPattern = '/^' . str_replace('%d', '-?\d+', preg_quote($template, '/')) . '$/D';
    $changes = [];
    foreach ($targets as $id => $probeId) {
        $q = $pdo->prepare('SELECT a.* FROM probe_damage_warnings a JOIN neumann_probes p ON p.id=a.probe_id WHERE a.id=? AND a.probe_id=? AND p.player_id=167' . $lock);
        $q->execute([$id, $probeId]);
        $alert = $q->fetch(PDO::FETCH_ASSOC);
        if (!$alert || $alert['type'] !== 'manny_report' || $alert['phase'] !== 'manny_report' || $alert['container_id'] !== 'oracle_mission') {
            throw new RuntimeException('Unexpected alert identity: ' . $id);
        }
        $q = $pdo->prepare("SELECT * FROM detached_storage_containers WHERE object_id=? AND owner_player_id=167 AND mode='dropped_on_planet'");
        $q->execute([$alert['object_id']]);
        if (!$q->fetch(PDO::FETCH_ASSOC)) { throw new RuntimeException('Missing Chris delivery container: ' . $id); }
        $q = $pdo->prepare("SELECT uid,audit_metadata_json FROM detached_storage_container_items WHERE container_object_id=? AND type='biological_archive' ORDER BY id");
        $q->execute([$alert['object_id']]);
        $groups = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $item) {
            $origin = BiologicalArchive::origin(json_decode($item['audit_metadata_json'], true, 512, JSON_THROW_ON_ERROR));
            if (!isset($missions[$origin])) { throw new RuntimeException('Missing Oracle mission for archive ' . $item['uid']); }
            $groups[$origin][] = $item['uid'];
        }
        if ($id === 12498) {
            if (count($groups) !== 2 || array_map('count', array_values($groups)) !== [1, 1]) {
                throw new RuntimeException('Mixed delivery contents changed.');
            }
            $descriptions = [];
            foreach ($groups as $origin => $uids) {
                $r = $missions[$origin]['relative'];
                $descriptions[] = sprintf('planet %s in relative sector (%d, %d, %d)', $origin, $r['x'], $r['y'], $r['z']);
            }
            $after = 'This container delivered one biological archive from each of two requesting planets: ' . implode('; ', $descriptions)
                . '. Each mission received 1/2 archives from this deposit. Deliver the second archive of each origin to a suitable planet before returning to its requesting planet.';
        } else {
            if (count($groups) !== 1) { throw new RuntimeException('Expected one archive origin for alert ' . $id); }
            $r = $missions[array_key_first($groups)]['relative'];
            $after = sprintf($template, $r['x'], $r['y'], $r['z']);
        }
        if ($alert['message'] === $after) { continue; }
        if (!preg_match($legacyPattern, $alert['message'])) { throw new RuntimeException('Unexpected existing message for alert ' . $id); }
        $origins = [];
        foreach ($groups as $origin => $uids) { $origins[] = ['planetId' => $origin, 'archiveUids' => $uids] + $missions[$origin]; }
        $changes[] = ['before' => $alert, 'afterMessage' => $after, 'origins' => $origins];
    }
    echo json_encode(['apply' => $apply, 'changes' => array_map(static fn(array $c): array =>
        ['alertId' => $c['before']['id'], 'origins' => $c['origins'], 'message' => $c['afterMessage']], $changes)], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), "\n";
    if (!$apply || $changes === []) { $pdo->rollBack(); echo "No changes applied.\n"; exit(0); }

    $json = json_encode(['format' => 'chris-oracle-alerts-v1', 'savedAt' => gmdate('c'), 'changes' => $changes], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
    $mask = umask(0077);
    try { $file = fopen($options['backup'], 'x'); } finally { umask($mask); }
    if ($file === false) { throw new RuntimeException('Cannot create exclusive backup.'); }
    try {
        if (fwrite($file, $json) !== strlen($json) || !fflush($file) || !fsync($file)) { throw new RuntimeException('Incomplete backup; no changes applied.'); }
    } finally { fclose($file); }
    $update = $pdo->prepare('UPDATE probe_damage_warnings SET message=? WHERE id=? AND message=?');
    $verify = $pdo->prepare('SELECT * FROM probe_damage_warnings WHERE id=?');
    foreach ($changes as $change) {
        $before = $change['before'];
        $update->execute([$change['afterMessage'], $before['id'], $before['message']]);
        if ($update->rowCount() !== 1) { throw new RuntimeException('Alert changed concurrently.'); }
        $verify->execute([$before['id']]);
        $expected = array_replace($before, ['message' => $change['afterMessage']]);
        if ($verify->fetch(PDO::FETCH_ASSOC) !== $expected) { throw new RuntimeException('Unexpected change outside alert message.'); }
    }
    $pdo->commit();
    printf("Committed: %d alert messages corrected; other fields preserved.\n", count($changes));
} catch (Throwable $error) {
    if ($pdo->inTransaction()) { $pdo->rollBack(); }
    throw $error;
}
