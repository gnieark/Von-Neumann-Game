# Archives biologiques et missions Oracle — API v156

Chaque archive possède `metadata.originPlanetId`, l’identifiant public de sa planète demandeuse. Les objets dérivants exposent `originPlanetId` et leur identifiant dépend désormais de cette origine. Les archives de deux civilisations ne fusionnent plus dans un même amas. La récupération, son annulation, les conteneurs et les transferts conservent la provenance. L’inventaire Web affiche des groupes distincts par origine. Aucune coordonnée absolue n’est portée par la provenance publique.

Un dépôt est réparti par origine entre les missions du propriétaire du conteneur. Une archive sans mission correspondante ne crédite aucune autre mission. Les UID crédités sont conservés dans les métadonnées internes de la mission pour empêcher le double comptage ; ils ne sont pas exposés par l’API. Les livraisons et les retours sont sérialisés entre les sondes du joueur.

Les deux archives peuvent être livrées sur deux planètes différentes, chacune distincte de leur monde d’origine et avec une habitabilité strictement supérieure au seuil configuré. Un dépôt inadmissible fait échouer uniquement la mission correspondante qui attend encore des archives, selon la règle existante. Une mission qui a déjà reçu ses deux archives n’est plus modifiée par un dépôt supplémentaire, même inadmissible.

`metadata.archiveDeliveryState` indique `collecting`, `awaiting_return`, `completed`, `failed` ou `abandoned`. Le statut général reste `active` pendant l’attente du retour. Le retour de n’importe quelle sonde du joueur dans le secteur demandeur termine la mission et envoie un seul message d’activation. Les alertes précisent l’origine et le compteur. `destinationPlanetId` et `destinationSector.relative` désignent la dernière destination créditée ; ils ne constituent pas l’historique des deux dépôts.

## Migration des mondes existants

Le format courant exige une provenance. Il n’existe pas de déduction automatique ni de prise en charge de l’ancien format pendant le jeu. `scripts/init-db.php` ne transforme pas les données existantes. Aucune colonne SQL n’est ajoutée : la migration modifie les métadonnées JSON SQL et les descripteurs JSON de secteurs.

La migration couvre les archives dans les inventaires des sondes, les conteneurs détachés ou déposés, les dépôts, les inventaires Others, les ingrédients réservés et les amas dérivants. Elle recalcule les livraisons des missions Oracle actives à partir des archives déposées et de leurs destinations admissibles. Les missions déjà terminées, échouées ou abandonnées conservent leur historique ; aucun Oracle acquis n’est retiré. Les anciennes alertes restent des traces historiques et ne sont pas réécrites.

Avant de changer de version, terminer ou rappeler avec l’ancien code les tâches contenant des archives et laisser appliquer leurs effets de secteur. La migration refuse les événements encore `pending`, `running` ou `failed` dont le contenu mentionne des archives, les effets non appliqués et les trajectoires actives transportant des archives dans leurs snapshots. Un événement historique en échec doit être examiné avant toute modification de son statut.

Arrêter ensuite les écritures de l’API et des workers, sauvegarder le monde SQL et les secteurs, puis utiliser le nouveau code sous maintenance. Tous les chemins ci-dessous sont des exemples à adapter à la machine concernée. Le chemin d’univers doit désigner les secteurs de la même base, pas ceux du développement.

```bash
php scripts/one-shot-scripts/migrate-archive-provenance.php \
  --database-config=config/database.json \
  --universe-path=data/universe \
  --dry-run --report=/chemin/prive/archives-plan.json
```

La simulation ne modifie ni SQL ni les secteurs. Le rapport contient les propositions, les cas non résolus et les valeurs avant/après. Il est créé avec des permissions privées et ne doit pas être publié : il contient des données internes du monde.

Une proposition historique requiert un Manny encore rattaché à la sonde identifiée, une récupération horodatée après l’arrivée et avant tout autre départ, et un premier contact avec une seule mission candidate de ce joueur dans ce secteur. C’est une reconstruction à examiner dans `inferences`, pas une preuve de provenance enregistrée à l’époque. Un crédit historique à retirer exige aussi des alertes de livraison conservées reliées aux conteneurs disponibles. L’absence de preuves bloque l’application.

Les anciens amas dérivants exigent une attribution explicite : la présence d’une planète Oracle à proximité ne prouve pas que les archives n’ont pas été larguées depuis un autre monde. Fournir les attributions vérifiées dans un fichier JSON :

```json
{
  "items": {
    "itm_identifiant_archive": "identifiant_planete_origine"
  },
  "drifting": {
    "sectors/chemin_relatif_du_fichier.json#drifting-item-biological_archive": "identifiant_planete_origine"
  }
}
```

Les clés d’amas à renseigner figurent dans `issues`. Les archives individuelles non résolues sont identifiées par UID. Une provenance canonique déjà présente n’est pas écrasée par ces attributions. Un amas ancien contenant potentiellement plusieurs origines exige une réparation explicite préalable ; ne pas lui inventer une origine unique.

Relancer la simulation avec `--assignments=/chemin/prive/archives-attributions.json`, puis, après examen d’un rapport sans cas non résolu :

```bash
php scripts/one-shot-scripts/migrate-archive-provenance.php \
  --database-config=config/database.json \
  --universe-path=data/universe \
  --assignments=/chemin/prive/archives-attributions.json \
  --apply --maintenance-confirmed \
  --backup=/chemin/prive/archives-avant-application.json
```

Les fichiers de rapport et sauvegarde doivent être nouveaux. L’application vérifie les valeurs avant écriture et refuse un état concurrent. Les changements SQL sont transactionnels ; les fichiers sont publiés par remplacement atomique. En cas d’exception, les fichiers déjà écrits sont restaurés et SQL est annulé. Une interruption brutale entre fichiers et commit exige de rester sous maintenance et de restaurer la sauvegarde avant de redémarrer :

```bash
php scripts/one-shot-scripts/migrate-archive-provenance.php \
  --database-config=config/database.json \
  --universe-path=data/universe \
  --restore=/chemin/prive/archives-avant-application.json --dry-run

php scripts/one-shot-scripts/migrate-archive-provenance.php \
  --database-config=config/database.json \
  --universe-path=data/universe \
  --restore=/chemin/prive/archives-avant-application.json \
  --apply --maintenance-confirmed \
  --backup=/chemin/prive/archives-avant-restauration.json
```

La restauration accepte uniquement les valeurs exactes avant/après de la sauvegarde. Elle refuse d’écraser une modification ultérieure. Après migration réussie, relancer une simulation : aucun changement supplémentaire ne doit être proposé. Vérifier les inventaires et missions avant de rouvrir le jeu. Les missions nouvellement prêtes attendent le prochain contrôle de retour normal ; la migration ne déclenche ni déplacement ni message de récompense.

## Vérifications

```bash
php tests/ApiTests.php
php tests/SectorTests.php
php tests/ArchiveProvenanceMigrationTests.php
php tests/StorageConcurrencyTests.php
```

Les tests Oracle couvrent les provenances mélangées, la récupération, la sérialisation des secteurs, les dépôts répétés, deux destinations admissibles et les retours concurrents. La migration est testée sur une base SQLite isolée : refus des ambiguïtés, réparation des crédits actifs, conservation des Oracles acquis, réexécution et restauration SQL/JSON.
