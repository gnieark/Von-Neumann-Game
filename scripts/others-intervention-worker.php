<?php
declare(strict_types=1);

use VonNeumannGame\AppFactory;

require dirname(__DIR__).'/vendor/autoload.php';

$factory = new AppFactory(dirname(__DIR__));
$worker = $factory->interventionWorker($factory->pdo());
if (in_array('--check',$argv,true)) {
    $ready = $worker->ready();
    echo $ready ? "Others Control v160 disponible.\n" : "Gestionnaire indisponible ou incompatible avec le lot 2.\n";
    exit($ready ? 0 : 1);
}
do {
    $worked = $worker->tick();
    if (!$worked) { sleep(1); }
} while (!in_array('--once',$argv,true));
