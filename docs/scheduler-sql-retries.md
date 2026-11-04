# Reprise des conflits SQL du scheduler

Les tâches Manny `mining`, `crafting`, `assisting_atomic_printer`, `transferring_sector_storage` et les inspections de sondes disposent d’une reprise différée des conflits SQL temporaires. Une fabrication ne reste donc plus définitivement en échec parce que sa transaction a rencontré un verrou concurrent.

## Conditions de reprise

La prise de l’événement, les écritures métier et son acquittement s’exécutent dans la même transaction d’admission. Un conflit annule cette transaction et libère l’admission avant de reporter l’événement. Pour une fabrication, cela comprend l’objet ou la nouvelle Manny, son rangement, la réservation et la tâche de l’ouvrière. Les ingrédients consommés au lancement de la fabrication ne sont pas consommés à nouveau.

Seuls les codes natifs MySQL/MariaDB `1205`, `1213`, `3572` et SQLite `5`, `6` déclenchent cette reprise. Le texte d’une exception ne sert jamais à déterminer si elle est temporaire. Les autres erreurs SQL déclenchent la récupération décrite ci-dessous pour les inspections de sondes et transferts Manny ; les autres familles et les règles métier conservent leur traitement habituel. Les autres familles d’événements ne deviennent pas automatiquement rejouables.

Le report vérifie que l’événement est toujours en attente avec la même version d’exécution, la même échéance et le même compteur de conflits. Il vérifie aussi la tâche, la sonde, son admission ouverte et l’identité `craftingRunId`. Un ancien worker ne peut donc pas reporter une fabrication remplacée, terminée, rappelée ou dont la destruction a fermé l’admission. La même protection s’applique à l’enregistrement d’une erreur permanente après rollback.

## Délais et diagnostic

Dans `config/app.json` :

| Famille | Délais | Seuil d’alerte |
| --- | --- | --- |
| Minage | `schedulerMiningRetryDelays` | `schedulerMiningConflictAlertSeconds` |
| Fabrication et imprimante atomique | `schedulerCraftingRetryDelays` | `schedulerCraftingConflictAlertSeconds` |
| Inspection de sonde, transfert Manny et leur retour/attente | `schedulerStorageRetryDelays` | `schedulerStorageConflictAlertSeconds` |

Les valeurs par défaut sont `[1, 5, 15, 60, 300]` secondes et `900` secondes. Chaque délai comporte une dispersion de ±20 %, avec un plafond absolu de cinq minutes. Après épuisement de la liste, la reprise continue au dernier délai. Une alerte est émise une fois par série de conflits au franchissement du seuil ; elle n’arrête pas les reprises.

Les compteurs `conflict_count`, `conflict_started_at` et `conflict_alerted_at` de `scheduled_events` survivent au rollback ; `attempts` ne compte pas les prises annulées. Une exécution réussie, y compris un report métier normal, remet la série de conflits à zéro. Les échéances métier ne sont pas prolongées par cette politique.

Les lignes JSON internes utilisent `metric=scheduler_mining`, `metric=scheduler_crafting` ou `metric=scheduler_storage`, avec `outcome=sql_conflict`, `success` ou `permanent_failure`. Elles identifient l’événement, la Manny et, pour une fabrication, `crafting_run_id`. Un conflit précise le code SQL, la famille de verrou, les durées, le prochain délai et l’éventuelle alerte. Les messages SQL bruts et les paramètres liés ne sont pas journalisés dans ces diagnostics. Un échec du diagnostic ne remet pas en cause une livraison validée.

## Récupération durable des inspections et transferts Manny (V6)

Seules les inspections dont `target.type=probe` entrent dans cette famille. Les inspections d'objets de secteur qui écrivent des fichiers JSON restent exclues. Les retours et attentes de place issus d'une inspection de sonde ou d'un transfert sont également rejouables, sans réexécuter l'action initiale. Les transferts Others gardent leur mécanisme existant.

Avant de prendre l'événement, le worker enregistre une intention dans `manny_task_recoveries`, avec identité de tâche, jeton et bail de 60 secondes. La transaction suivante englobe prise, mutations, réservation, connaissance, preuve et alerte, tâche, acquittement ou report métier, puis suppression de l'intention. Les dates et le contenu de la tâche sont revérifiés sous verrou : un rappel ou un remplacement entre sélection et prise rend l'ancien worker inopérant.

Après rollback d'un conflit natif connu, le report et la suppression de l'intention sont atomiques. Le prochain passage peut reprendre la livraison et recharge les droits, stocks et réservations. Le délai métier reste inchangé. Un deadlock InnoDB annule les savepoints ; le nettoyage conserve le code natif `1213` au lieu de le masquer par une erreur de savepoint disparu.

Une erreur permanente transforme l'intention en obligation de nettoyage et conserve l'événement en attente. La première suite est prévue une seconde plus tard. Elle abandonne le transfert (`failed`, `error.code` et `result.outcome` : `technical_failure`), libère les réservations sans débit/crédit, puis organise le retour de la Manny survivante. Une inspection abandonnée ne crée ni connaissance ni alerte d'inspection réussie. Les pertes et départs gardent leurs règles de destruction ou d'oubli. Les stocks disparus ne sont jamais recréés. Le retour peut devenir `waiting_for_space`.

Un conflit pendant le nettoyage applique la même progression de délais, en conservant l'abandon. Une erreur permanente du nettoyage le reporte de 60 secondes. Les passages suivants ne peuvent jamais livrer le butin abandonné. Les résultats terminaux rendent le nettoyage et le retour idempotents.

Si SQL devient indisponible pendant l'enregistrement de l'erreur, celle-ci remonte au worker : aucun retour n'est annoncé comme enregistré. L'intention déjà validée demeure. Après expiration de son bail, le service reprend uniquement le nettoyage. **Choix conservateur : une exécution interrompue dont l'issue n'a pas pu être enregistrée est abandonnée, même si son interruption précédait le premier débit.** Une livraison effectivement validée avait déjà supprimé son intention et conserve son succès après un crash. Un rappel pendant une intention incertaine ne peut pas déclencher une livraison tardive.

Les lignes `permanent_failure` précisent `cleanup_pending=true` et le délai. Ce diagnostic n'est pas un statut public final : le GET du transfert indique encore `queued` tant que son règlement de nettoyage n'a pas été validé. Les jetons, empreintes et détails SQL restent internes.

## Mise en service

Le lot V6 introduit la version publique **154** et une table déclarée dans `SchemaInitializer`. La migration est explicite, additive et rejouable ; aucune conversion au démarrage ni réactivation d'anciens événements `failed` n'est ajoutée.

Sous maintenance, arrêter les écritures API et les workers, effectuer une sauvegarde cohérente, puis examiner et appliquer :

```sh
php scripts/one-shot-scripts/migrate-scheduler-storage-recovery.php --database-config=config/database.json --dry-run
php scripts/one-shot-scripts/migrate-scheduler-storage-recovery.php --database-config=config/database.json --apply
```

La simulation, également choisie par défaut, n'ouvre aucune connexion. L'application crée seulement `manny_task_recoveries` : tâches, réservations, activité des joueurs et secteurs restent inchangés. Appliquer après les migrations du socle V1, avant de lancer ce code canonique. Redémarrer les workers après déploiement. Un retour arrière doit conserver un ensemble code/données cohérent ; ne jamais effacer les intentions pour relancer des livraisons incertaines. V7/V8 restent requis avant la mise en service du vampirisme.

Les événements déjà marqués `failed` ne sont pas réactivés au démarrage. Leur reprise demeure une opération administrative explicite, notamment via `scripts/one-shot-scripts/requeue-failed-manny-storage-transactions.php`, après examen de sa simulation et avec sauvegarde lors de l’application.

Un rappel demandé par le joueur annule la tâche en échec selon les règles métier. Si un retour ou une attente de place doit continuer, il reçoit un nouvel événement ; l’ancien événement en échec est conservé pour l’historique. Le rappel ne rejoue pas l’action échouée. Pour un retour déjà engagé, l’échéance et la cargaison sont conservées. Les ingrédients d’une fabrication annulée ne sont restitués qu’une fois, même en cas de rappels simultanés. Cette transition est atomique sous les verrous de Manny et d’événement ; elle ne répare aucune donnée au démarrage.

## Vérification

- `php tests/SectorTests.php` : conflits après écriture de l’objet, admission, prise de l’événement, acquittement et commit ; imprimante atomique et création de Manny ; conservation des ingrédients et réservations ; délais, alerte, erreurs permanentes, rappels et changement d’identité de fabrication.
- `php tests/StorageConcurrencyTests.php --mysql-config=config/database.json` : tables isolées et connexions concurrentes réelles ; délais d’attente `1205` et deadlocks `1213`, reprise et livraison unique pour minage et fabrication.
- `tests/Support/StorageRetryTests.php`, exécuté par les suites moteur et MariaDB : conflits après intention, admission, prise, débit/crédit, réservations, connaissance, preuve, alerte, tâche, acquittement et commit ; erreurs permanentes, panne du signalement, conflit pendant nettoyage/retour/attente, remplacement et ancien worker, source disparue et dépôt ordinaire.
- `tests/Support/StorageRetryConcurrencyTests.php` : deux workers, rappel contre nettoyage, arrêts réels avant/après commit sur SQLite/MariaDB ; contention native `1205` et `1213` pour les prélèvements. Le code `3572` est injecté, pas provoqué par un verrou NOWAIT réel.
- `php tests/ApiTests.php` : contrat v154, erreur différée `technical_failure`, migration CLI simulée/appliquée/rejouée et non-régression API.
