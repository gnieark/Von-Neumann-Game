<?php
declare(strict_types=1);

use VonNeumannGame\AppFactory;
use VonNeumannGame\Database\{SchemaInitializer, StorageTransaction};
use VonNeumannGame\Repository\{DispatchRepository, PlayerRepository, TransportRepository};
use VonNeumannGame\Sector\SectorCoordinates;

require dirname(__DIR__,2).'/vendor/autoload.php';

$options = getopt('', ['database-config:', 'apply', 'dry-run','init-owner','activate','help']);
if (isset($options['help']) || isset($options['apply'],$options['dry-run'])) {
    echo "Usage: php scripts/one-shot-scripts/migrate-reliquary-transport.php [--database-config=PATH] [--dry-run | --apply] [--init-owner] [--activate]\n";
    exit(isset($options['help']) ? 0 : 2);
}
$factory = new AppFactory(dirname(__DIR__,2));
$pdo = $factory->pdo($options['database-config'] ?? null);
$schema = new SchemaInitializer($pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
$statements = $schema->transportStatements();
if (!isset($options['apply'])) {
    echo "Simulation. ".count($statements)." tables, neutralisation des descriptions existantes et historique des dissolutions.\n";
    if (isset($options['init-owner'])) { echo "Initialisation du compte others_missions.\n"; }
    if (isset($options['activate'])) { echo "Démarrage du suivi des porteurs actuels.\n"; }
    exit;
}
foreach ($statements as $sql) { $pdo->exec($sql); }
(new StorageTransaction($pdo))->run(function () use ($pdo,$options) {
    $pdo->exec("UPDATE probe_missions SET description='Transportez le Reliquaire ancestral jusqu’à la planète sœur.'
        WHERE type='first_contact.ancestral_reliquary' AND description='Transportez le Reliquaire ancestral jusqu’à la planète sœur. Les Others semblent s’intéresser à cet objet.'");
    $pdo->exec("INSERT INTO others_gone_fleets(public_id,player_id,gone_at)
        SELECT f.public_id,f.player_id,".time()." FROM others_fleets f WHERE f.status='dissolved'
        AND NOT EXISTS (SELECT 1 FROM others_gone_fleets g WHERE g.public_id=f.public_id)");
    if (isset($options['init-owner']) && !(new DispatchRepository($pdo))->owner()) {
        $players = new PlayerRepository($pdo);
        $username = '__others_missions__';
        if ($players->existsByUsername($username)) { throw new RuntimeException('System name already in use.'); }
        $origin = new SectorCoordinates(2*random_int(1,100000),2*random_int(1,100000),2*random_int(1,100000));
        $player = $players->createPlayer($username,null,null,$origin);
        $players->setOthersControl($player->id,true);
        $pdo->prepare("INSERT INTO system_accounts(role_name,player_id) VALUES('others_missions',?)")->execute([$player->id]);
    }
    if (isset($options['activate'])) {
        $count = (new TransportRepository($pdo))->activate(time());
        echo "$count livraison(s) en soute.\n";
    }
});
echo "Migration du transport terminée.\n";
