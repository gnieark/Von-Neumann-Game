# Transport du Reliquaire et interventions des Others

La version 160 relie le scheduler du jeu au gestionnaire Others Control 0.6.0.
Le scénario conserve un poids de génération nul. Son placement manuel est indépendant du danger.

## Règles

Le compteur suit le Reliquaire en soute dans chaque secteur admissible. À 6 h, 12 h et 18 h, la probabilité d’intervention est de 25 %. Une préparation annulée conserve le temps cumulé. Le départ effectif termine le séjour. Une transmission sur place conserve les paliers, et le temps hors soute est suspendu. La destination et les trous noirs sont exclus.

Chaque livraison peut subir une attaque par séjour et doit attendre 24 h entre deux engagements. Une seule intervention de mission peut réserver le même secteur. La flotte apparaît dans un secteur voisin libre. Sa cible reste fixe même si le porteur change de secteur. Elle comprend un vaisseau mère et deux à cinq escorteurs auxquels s’ajoute un escorteur par sonde locale admissible. Chaque escorteur emporte un auxiliaire et un missile. La mère emporte six missiles et un auxiliaire par escorteur, dont trois missiles au total pour sa défense.

## Préparer une instance

1. Sauvegardez la base du jeu. Avant de redémarrer les processus PHP, appliquez la migration du lot 2 au même univers que le lot 1. La simulation est le mode par défaut. La commande crée les six tables du lot, neutralise les anciennes descriptions de mission et conserve la trace des flottes déjà dissoutes. `--init-owner` crée le compte technique sans sonde ni accès interactif. Une collision de nom interrompt l’opération.

   ```sh
   php scripts/one-shot-scripts/migrate-reliquary-transport.php --dry-run --init-owner
   php scripts/one-shot-scripts/migrate-reliquary-transport.php --apply --init-owner
   ```

2. Mettez à jour le jeu et ses workers, puis installez le paquet Python 0.6.0 sur l’instance de contrôle correspondante. Redémarrez son API et son superviseur. Cette mise à jour conserve le registre SQLite et les instantanés tactiques v3 existants. La nouvelle stratégie persistante a son propre type d’état.
3. Renseignez `config/others-control-api.json` à partir de [l’exemple](../config/others-control-api-sample.json). Gardez ce fichier privé. `baseUrl` est l’origine HTTPS fixe, sans chemin. Utilisez `https://others-controls.lan2:8443` pour le développement et une configuration indépendante pour la production. `resolveAddress` peut fixer une IPv4 tout en vérifiant le certificat du nom indiqué. `caFile` désigne l’autorité de confiance. `secret` est le jeton entrant de cette instance du gestionnaire. Ne réutilisez aucun secret entre univers.
4. Configurez `keyFile` hors dépôt, lisible uniquement par le compte du worker PHP. Créez une seule fois les 32 octets aléatoires de la clé de chiffrement des jetons sortants. Conservez-la pendant toute la durée de vie des envois. PHP CLI doit disposer de cURL et de Sodium.

   ```sh
   php -r 'umask(0077); $f=fopen($argv[1],"xb"); if (!$f) exit(1); fwrite($f,random_bytes(32)); fclose($f);' /etc/von-neumann/others-dispatch.key
   php scripts/others-intervention-worker.php --check
   ```

5. Lancez `php scripts/others-intervention-worker.php` sous supervision, séparément du scheduler. L’option `--once` exécute au plus une transition. Les appels HTTP s’effectuent hors transaction. Le contrôle initial utilise une échéance persistante à dix secondes. Les lectures de suivi ont lieu toutes les trente secondes.
6. Activez `intelligentLife.scenarios.ancestral_reliquary.transport.enabled` dans la configuration de l’univers choisi. Redémarrez le scheduler et le worker pour prendre en compte la configuration. Pour les objets déjà en soute, exécutez au démarrage `php scripts/one-shot-scripts/migrate-reliquary-transport.php --apply --activate`. Le suivi débute à l’activation sans reprendre le temps antérieur. Ramener `enabled` à `false` et redémarrer les processus coupe les nouveaux départs. Laissez le worker actif pour suivre les interventions engagées.

## Contrôle et fin de mission

Le jeu soumet `attaque_brutale_avec_desengagement` avec une clé d’idempotence et une cible relative à l’origine du propriétaire. Chaque flotte a un jeton distinct pour les quotas. Les droits restent communs au compte. Aucun jeton de pilotage n’est enregistré en clair dans la base.

- Le jeu vérifie `GET /v1/fleets/{fleetId}/directive` dix secondes après le premier envoi. Une directive en file suffit. Une erreur de ce contrôle initial provoque la suppression immédiate de la flotte et la demande d’arrêt à distance. Le prochain palier du même séjour permet de réessayer sans nouveau tirage. Une panne ultérieure du suivi conserve la flotte.
- À chaque démarrage, le pilote relit la flotte. Une erreur réseau ou un 404 de proxy conserve la réservation. Un `404 others_fleet_gone` sur la lecture de la flotte confirme sa disparition pour son propriétaire. Les identifiants étrangers restent masqués.
- Le pilote demande `DELETE /api/others/fleets/{fleetId}` avec une clé stable si la mère atteint 15 % d’intégrité, si tous les escorteurs sont perdus, si l’offensive ne peut plus être ravitaillée ou après une heure d’observations sans sonde ni manny sur place. Une interruption des observations remet le compteur à zéro. La stratégie ordinaire reste inchangée.
- Après le `202`, le jeu termine les trajets et supprime la flotte sans arrivée dans le secteur voisin. Les missiles en vol, les alertes, les résultats des combats et les reçus de commande restent indépendants. Une flotte détruite au combat est clôturée sans repli simulé.

Les contrats détaillés figurent dans [l’API du gestionnaire](openapi-others-control.yaml) et [l’API Others du jeu](openapi-others.yaml).
