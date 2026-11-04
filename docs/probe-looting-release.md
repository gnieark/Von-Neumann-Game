# Vampirisme — validation finale et mise en service

Campagne V8 du 4 novembre 2026, contrat public **154**. Ce document sépare
la validation du logiciel de sa mise en service. Les opérations de répétition
ne constituent pas une initialisation durable du jeu.

## Couverture des scénarios

Les chemins ci-dessous sont relatifs à `tests/Support/`. Les suites API et
moteur exécutent les fixtures SQLite ; `ProbeLootingMysqlTests.php` exécute
persistance, accès, inventaires, transferts et reprises sur tables MariaDB
isolées. `StorageConcurrencyTests.php` exerce les processus concurrents sur
les deux moteurs, dont les conflits natifs MariaDB 1205/1213.

| Règles du cadrage | Tests et assertions de référence |
| --- | --- |
| Écritures authentifiées réussies seules, GET/erreurs/scheduler sans activité, création de compte | `ApiTests.php` : `last_game_action_at` ; `ProbeLootingPersistenceTests.php` : `new account starts protected` |
| Seuil strict, NULL, activité du propriétaire, protection commune au lancement | `ProbeLootingAccessTests.php` : `exactly sixty UTC days`, `NULL activity`, `same owner` ; `ProbeLootingLaunchRehearsalTests.php` : `launch protects exactly 60 days` |
| Inspection locale, durée commune, refus distant SCUT, cible active et disparition | `ProbeInspectionTests.php`, `ProbeLootingStorageHttpTests.php` et tests API d'inspection |
| Connaissance partagée, réveil puis plus de 60 jours sans lecture, nouvelle inspection, nettoyage périmé | `ProbeLootingAccessTests.php` : horloge contrôlée, `inspection_required`, `stale cleanup cannot erase a new inspection` ; `ProbeLootingTransferTests.php` : référence immuable et `new inspection/deleted knowledge cannot revive invalidated transfer` |
| Stock courant, nouveaux containers, UID identiques et tirets, renommage, présence | `ProbeLootingStorageTests.php`, `ProbeLootingAccessTests.php` : `homonymous container UIDs`, `stock changes`, `renames preserve composite source identity` |
| Confidentialité : secteur, pages, erreurs, rapports, alertes, cargaison livrée | `ProbeLootingStorageTests.php` : `strips audit metadata`, page suivante et révocation ; `ProbeLootingAccessTests.php` : `errors disclose no activity timestamp or absolute coordinates` ; `ProbeInspectionTests.php` : `inspection output exposes no absolute key or activity date` ; `ProbeLootingStorageHttpTests.php`, `ProbeLootingTransferTests.php` : métadonnées privées et coordonnées absentes |
| Ressources/objets transportés, protections, victime sans Manny ni carburant | `ProbeLootingAccessTests.php`, `ProbeLootingStorageTests.php`, `ProbeLootingTransferTests.php` : `protected_cargo`, `no fuel or Manny reserve threshold`, objets entiers et mouvement interne |
| Dernier stock, réservations concurrentes, deux workers, transferts réciproques | `ProbeLootingTransferConcurrencyTests.php`, suites générales de stockage |
| Contrôle final sans verrou d'activité, réveil avant/après contrôle, retard scheduler | `ProbeLootingTransferConcurrencyTests.php` : synchronisation des connexions aux frontières SQL ; `ProbeLootingTransferTests.php` : échéances forcées dans le passé |
| Nettoyage limité à 100, événement conservé, refus du 101e, libération unique et réutilisation | `ProbeLootingTransferTests.php` : `one cleanup passage releases at most 100 transfers`, `transfer beyond cleanup limit enforces wakeup itself`, rollback batch ; concurrence nettoyage/règlement |
| Départ, rappel, disparition de source/destination, compte supprimé, capacité, destruction | `ProbeLootingTransferTests.php` : boucle des scénarios d'échec ; `StorageRetryTests.php` : source disparue, rappel et tâche remplacée |
| Retour automatique, attente, oubli, Manny détruite non recréée, butin acquis | `ProbeLootingTransferTests.php` : `automatic return`, `waiting for space`, `forgotten`, `neither debits nor recreates actor`, `wakeup keeps committed loot` |
| Alertes : identité figée, biens livrés, aucune sur GET/refus, destinataires locaux au réveil, preuve après suppression | `ProbeInspectionTests.php`, `ProbeLootingTransferTests.php` : `alert freezes actor names`, `replay after alert deletion`, `GET cleanup emits no wakeup alert`, `exactly local pillager probes` |
| Idempotence HTTP, débit/crédit et alertes atomiques, crash, perte de bail, ancien worker, erreur permanente | `ProbeLootingStorageHttpTests.php`, `StorageRetryTests.php`, `StorageRetryConcurrencyTests.php`, injection après chaque étape et arrêts avant/après commit |
| WebUI et client API direct, révocation entre affichage et action, raison différée | `ProbeLootingUiTests.cjs` : trois parcours DOM ; `ProbeLootingStorageHttpTests.php` ; captures V7 dans `var/lot7-visual-checks/` |
| Non-régression minage, fabrication, Others, limites v150 indépendantes | Suites complètes API, moteur et concurrence ; scripts Python Others inchangés |

Les budgets mesurés sont de **3 requêtes** pour projeter 1, 10 ou 100 containers,
**22 requêtes SQLite / 21 MariaDB** pour une page d'inventaire sans nettoyage
effectif. Un passage de nettoyage traite au plus 100 transferts de la source
concernée ; chaque tâche restante recontrôle ses droits. Ces budgets ne sont
pas des mesures de latence en charge ni une garantie d'absence d'attente SQL.

## Répétition reproductible

```sh
php tests/ApiTests.php
php tests/SectorTests.php
php tests/ProbeLootingMysqlTests.php --mysql-config=config/database.json
php tests/StorageConcurrencyTests.php
php tests/StorageConcurrencyTests.php --mysql-config=config/database.json
node tests/ProbeLootingUiTests.cjs
php tests/ProbeLootingLaunchRehearsalTests.php
php tests/ProbeLootingLaunchRehearsalTests.php --mysql-config=/chemin/test-admin.json
```

Le dernier test crée puis supprime une base MariaDB au nom aléatoire. Si le
compte ne peut pas créer de base, `--empty-database` autorise une base fournie
**entièrement vide** : le test refuse toute table préexistante. Il ne faut
jamais vider une base utilisée sans sauvegarde et accord explicite.
Les sauvegardes de répétition sont privées sous `/tmp/vng-v8-rehearsal-*` ;
la configuration temporaire contenant les identifiants est supprimée en sortie.

Le test répète les scripts CLI V1 et V6 deux fois, sur schéma neuf puis copie
restaurée d'un jeu de données avec transfert de dépôt actif. Il compare toutes
les colonnes historiques, donc stocks, compteurs, versions, réservations,
Mannys, tâches et échéances. Les tables de connaissance commencent vides.
L'initialisation commune inclut les dates NULL, protège exactement 60 jours,
et refuse le second lancement avant toute sauvegarde ou mutation. Le retour
arrière est exécuté par la commande CLI opérateur et vérifie aussi les octets
des secteurs. Sous SQLite, une table temporaire de connexion est créée avant
la sauvegarde : elle ne doit pas modifier son empreinte ni empêcher la restauration
depuis un autre processus. La reconstruction de l'ancienne
contrainte, les trois familles de réservations et une DDL partiellement appliquée
sont couvertes en complément par `ProbeLootingPersistenceTests.php` sur les deux
moteurs.

L'empreinte SQLite de `WorldMaintenanceBackup` est désormais limitée à la base
`main` sauvegardée. Les bases temporaires ou attachées propres à la connexion
ne font pas partie de cette sauvegarde. Produire une sauvegarde neuve avec ce
code avant mise en service ; aucune conversion des anciennes archives ni
acceptation d'une empreinte différente n'est ajoutée.

## Procédure opérateur

1. Choisir une fenêtre de maintenance. Arrêter les entrées HTTP, contrôleurs
   externes, cron et workers ; attendre la fin des transactions. Identifier les
   unités propres à l'installation avant l'arrêt. `--maintenance` est une
   attestation, pas un mécanisme d'arrêt. Archiver la révision de code, les
   configurations, le nombre de comptes, les transferts queued, leurs échéances,
   les compteurs de réservations et les événements pending/failed.
2. Garder API et workers arrêtés. Préparer le nouveau code dans un répertoire
   de livraison, avec ses dépendances. Vérifier les prérequis du stockage canonique
   et `players.last_game_action_at`. Les migrations historiques de stockage ne
   font pas partie de cette mise en service ; si elles manquent, traiter leur
   procédure séparément.
3. Depuis le nouveau code, simuler puis appliquer V1. Utiliser des chemins
   absolus et un répertoire de sauvegarde neuf, privé, hors du web et de l'univers.
   La sauvegarde SQL/secteurs précède toute DDL. Vérifier `backup.json`, ses
   sommes et l'espace disponible. Une sauvegarde refusée ou incomplète interdit
   de poursuivre.

```sh
php scripts/one-shot-scripts/migrate-probe-looting.php --database-config=/srv/config/database.json
php scripts/one-shot-scripts/migrate-probe-looting.php --database-config=/srv/config/database.json --apply --maintenance --universe-path=/srv/game/data/universe --backup-dir=/srv/backups/vampirisme/structure/backup
php scripts/one-shot-scripts/migrate-scheduler-storage-recovery.php --database-config=/srv/config/database.json --dry-run
php scripts/one-shot-scripts/migrate-scheduler-storage-recovery.php --database-config=/srv/config/database.json --apply
```

4. Comparer les transferts, réservations, stocks, versions et échéances avec
   l'état sauvegardé. V1 ajoute six colonnes NULL aux anciens transferts ; V6
   ajoute `manny_task_recoveries`. Aucune activité n'est modifiée. Sous MariaDB,
   une interruption de DDL impose de rester en maintenance et de reprendre
   explicitement avec un nouveau dossier de sauvegarde. Les deux migrations
   sont rejouables ; aucune réparation automatique n'est attendue au démarrage.
5. Activer la livraison canonique sans ouvrir le trafic. Vérifier la version
   commune 154 du kernel, des deux OpenAPI et de l'exemple `/api/version`.
   Exécuter **une seule fois** l'initialisation, avec sa sauvegarde distincte :

```sh
php scripts/one-shot-scripts/initialize-probe-looting-activity.php --database-config=/srv/config/database.json
php scripts/one-shot-scripts/initialize-probe-looting-activity.php --database-config=/srv/config/database.json --apply --maintenance --universe-path=/srv/game/data/universe --backup-dir=/srv/backups/vampirisme/launch/backup
```

6. Vérifier la trace `probe-looting-launch`, son nombre de comptes et la date UTC
   commune de tous les comptes, sans publier ces données. Aucun compte ne doit
   rester NULL. Connaissances, preuves et intentions de récupération doivent
   être vides à cette première mise en service. Ne jamais supprimer le marqueur
   pour recommencer. Une simulation répétée doit refuser le second reset.
7. Rouvrir les services HTTP, puis les workers et contrôleurs habituels. Vérifier
   version, inventaire propre, inspection d'une cible désormais active et refus
   d'inventaire adverse. Surveiller les erreurs SQL, événements failed, intentions
   de récupération vieillissantes, retours/attentes des Mannys, compteurs de
   réservation et diagnostics `scheduler_storage` (âge, conflits, reprises).
   Contrôler après le premier cycle worker puis au cours de la première heure.

## Retour arrière

Avant réouverture, restaurer **la sauvegarde antérieure à V1** avec ses secteurs
et l'ancienne révision de code, toujours sans writers. Le restaurateur existant
accepte le format `WorldMaintenanceBackup` utilisé par V1 ; le dossier passé
comme `manifest-dir` doit contenir `backup/backup.json` :

```sh
php scripts/one-shot-scripts/migrate-mineable-object-stocks.php --database-config=/srv/config/database.json --universe-path=/srv/game/data/universe --manifest-dir=/srv/backups/vampirisme/structure --restore --maintenance-confirmed
```

Ce mode appelle seulement la restauration SQL/secteurs ; il ne migre pas les
stocks minables. Vérifier schéma, séquences, lignes SQL et sommes des secteurs,
restaurer le code/configuration correspondant, puis rouvrir. Ne jamais restaurer
seulement l'activité ou seulement SQL. Après réouverture, une restauration
perdrait les nouvelles actions : arrêter les écritures, sauvegarder l'état
incident et décider explicitement du point de reprise avant de restaurer.


## Résultats V8

Le 4 novembre 2026 : API 4 806 assertions, moteur 1 532, métier MariaDB 555,
concurrence SQLite 205 et MariaDB 284, WebUI DOM 3 parcours ; aucun échec.
Répétition CLI SQLite et MariaDB : 699 assertions chacune, y compris restauration
dans un nouveau processus. Syntaxe PHP, YAML et version commune 154 vérifiés.

Le compte de développement ne pouvant pas créer de base, son utilisation
provisoire a été explicitement autorisée, avec sauvegarde puis restauration
vérifiée de 84 tables et 2 057 secteurs. Les services sont restés actifs à la
demande du commanditaire, qui déclarait le serveur sans activité. Aucun transfert
queued dans cette sauvegarde : les cas avec transfert actif proviennent de
fixtures dédiées avec échéances lointaines. Ce choix de développement ne change
pas la procédure de maintenance de production ci-dessus.

Les sauvegardes, journaux, script de répétition locale et preuve `RESTORED` sont
conservés hors du web dans `var/lot8-rehearsal-20261104-103945/`. La base de
développement retrouve ses données et son schéma initial ; elle n'a pas été
laissée migrée ni initialisée. Aucun déploiement de production n'a été effectué.
Les captures navigateur restent celles de V7 ; V8 n'ajoute pas de test visuel
ni de mesure de charge. Aucun script Others n'a été modifié.
