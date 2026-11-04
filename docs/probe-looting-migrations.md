# Vampirisme — persistance et migrations V1

Le lot V1 prépare la persistance. L'inspection des sondes est livrée en V3 ;
les inventaires et prélèvements adverses restent à compléter dans V4–V8 ; cette étape ne permet pas un déploiement de la
fonctionnalité. Version publique lors de V1 : API v150.

Le schéma canonique est déclaré dans `SchemaInitializer` :

- `player_probe_inspections`, connaissance partagée par joueur et sonde cible,
  avec référence d'activité et index inverse ; suppression de la connaissance
  avec le joueur observateur ou la sonde cible.
- Six colonnes nullable sur `sector_storage_transfers` : `source_probe_id`,
  `source_player_id`, `source_activity_at`, `invalidated_at`,
  `invalidation_reason`, `reservations_released_at`. Index par source et statut.
  Ces références historiques ne portent pas de FK supprimant le transfert.
- Source externe `container` acceptée par la contrainte SQL.
- `probe_looting_alert_deliveries`, clé primaire `(event_key,probe_id)`, sans FK
  vers une alerte supprimable. Le repository exige la transaction de l'appelant
  pour insérer preuve et alerte ensemble. Une erreur impose le rollback complet.
- `probe_looting_activity_initialization`, trace dédiée à la mise en service,
  avec clé `probe-looting-launch`, instant UTC et nombre de joueurs. Aucun
  marqueur n'est créé au démarrage ni par une lecture API.

Les nouveaux comptes reçoivent `last_game_action_at=created_at`. La migration
historique `migrate-player-last-game-action.php` conserve sa sémantique : elle
ajoute une colonne nullable et ne reconstitue aucune date des anciens joueurs.

## Migration de structure

Simulation par défaut, sans écriture :

```sh
php scripts/one-shot-scripts/migrate-probe-looting.php --database-config=PATH
```

Sous maintenance, arrêter API, workers et autres writers ; la présence de
`--maintenance` atteste cet arrêt, elle ne l'effectue pas. Utiliser des chemins
absolus pour les sauvegardes et l'univers. Appliquer :

```sh
php scripts/one-shot-scripts/migrate-probe-looting.php \
  --database-config=PATH --apply --maintenance \
  --backup-dir=NEW_BACKUP_DIRECTORY --universe-path=UNIVERSE_DIRECTORY
```

Le répertoire de sauvegarde doit être neuf. `WorldMaintenanceBackup` sauvegarde
SQL et secteurs avant mutation, avec manifeste et sommes de contrôle ; les
objets SQL étendus non pris en charge font refuser la sauvegarde. Le dossier
est privé et contient des données de compte : le conserver hors du répertoire
public. Une sauvegarde incomplète ne permet aucune transformation.

Le script valide la présence du stockage canonique et du suivi d'activité.
Il ajoute seulement les colonnes manquantes, étend la contrainte et crée les
tables/index V1. Il ne remet aucune activité à zéro. Sous SQLite, la reconstruction
transactionnelle préserve lignes, IDs, séquence, index/triggers et réservations,
vérifie les FK et restaure leur activation initiale. Les nouveaux champs restent
NULL pour les transferts historiques. Sous MariaDB, les DDL sont validées
séparément par le moteur : après interruption, garder la maintenance, simuler
à nouveau puis appliquer avec un **nouveau** répertoire de sauvegarde. La
reprise ajoute les éléments manquants et rétablit la contrainte si nécessaire.
Ne pas ouvrir le jeu sur une migration partielle.

## Initialisation unique de mise en service

Cette opération est distincte de la structure. **À réserver à la mise en service
finale après V8**, sous maintenance. Elle remplace l'activité de tous les joueurs
existants, y compris NULL, par un instant UTC commun. Elle ne se lance jamais
implicitement avec la migration de structure.

```sh
php scripts/one-shot-scripts/initialize-probe-looting-activity.php --database-config=PATH
php scripts/one-shot-scripts/initialize-probe-looting-activity.php \
  --database-config=PATH --apply --maintenance \
  --backup-dir=NEW_LAUNCH_BACKUP_DIRECTORY --universe-path=UNIVERSE_DIRECTORY
```

Le schéma V1 complet est requis. L'insertion de la trace et l'UPDATE des joueurs
partagent une transaction. Un rejeu, même en simulation, refuse une trace déjà
présente ; il ne décale pas les dates de protection et ne modifie pas les actions
postérieures. Une panne avant commit annule trace et dates ensemble. Ne pas
effacer le marqueur pour forcer une seconde initialisation.

Une restauration exige SQL, secteurs et code cohérents depuis la sauvegarde.
La procédure complète de déploiement/restauration et sa répétition relèvent de
V8 ; aucune initialisation ni migration des tables courantes du jeu n'a été
réalisée lors du développement de V1.

## Validation

`tests/ApiTests.php` inclut les fixtures SQLite de persistance et les scripts
CLI (simulation, prérequis, sauvegarde, initialisation unique). Le test dédié
MariaDB utilise des tables `looting_test_*` isolées et les supprime en sortie :

```sh
php tests/ApiTests.php
php tests/SectorTests.php
php tests/ProbeLootingMysqlTests.php --mysql-config=config/database.json
php tests/StorageConcurrencyTests.php
php tests/StorageConcurrencyTests.php --mysql-config=config/database.json
```

Les scénarios couvrent structure ancienne/neuve, reprise partielle, rejeu,
conservation des transferts et des trois familles de réservations, connaissance
remplacée face à un nettoyage périmé, rollback d'invalidation, libération unique,
preuves d'alertes et initialisation de tous les comptes à un instant commun.
Les courses de gameplay, reprises scheduler et alertes finales restent à valider
avec les lots qui les implémentent.

La logique commune V2 est disponible dans `ProbeLootingAccessService` ; les
contrôles d'accès sont testés dans `tests/SectorTests.php` et dans le lanceur
MariaDB ci-dessus. V3 la branche aux inspections ; les inventaires et transferts
restent à raccorder dans V4/V5. Voir les bilans du guide privé de développement.

Le raccord des inspections V3 est décrit dans [Inspection des sondes](probe-inspections.md), API v151. Le bilan de migration V1 ci-dessus conserve sa version historique.

## Ajout V6 — récupération scheduler

Le code V6 (API v154) exige aussi la table `manny_task_recoveries`. Après les
migrations de structure V1, sous maintenance et avec sauvegarde cohérente,
appliquer `scripts/one-shot-scripts/migrate-scheduler-storage-recovery.php`
(`--database-config=PATH --dry-run`, puis `--apply`). Le script est additif et
rejouable ; il ne transforme ni les tâches ni l'activité existante. La procédure
et le comportement après crash sont décrits dans
[Reprises SQL du scheduler](scheduler-sql-retries.md). L'initialisation unique
d'activité reste une étape distincte de la future mise en service V8.
