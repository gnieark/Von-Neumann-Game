# Others control

Paquet Python de pilotage des flottes Others. Les phases 1 à 4 fournissent le
client du jeu, la défense étoile, le registre SQLite, les points de reprise et le
superviseur de plusieurs flottes, une API REST et un rôle Ansible Debian 13.
Le paquet 0.6.0 gère les interventions temporaires du [Reliquaire](../../docs/reliquary-transport.md) et le contrôle de prise en charge par flotte. Déployez le jeu v160 avant d’activer cette stratégie. Les états des directives existantes conservent le format tactique v3.

## API HTTP et déploiement — phase 4

L'application FastAPI/Uvicorn reçoit les ordres ; le superviseur reste un processus
indépendant. Redémarrer l'API ne redémarre pas les flottes. Le contrat dédié est
[`docs/openapi-others-control.yaml`](../../docs/openapi-others-control.yaml), version
publique commune **161**, avec préfixe de protocole `/v1`.

Copiez `api.example.toml` et fournissez un `token_file` distinct de la clé Others et
de la clé Fernet. Ce fichier doit appartenir au compte de service, être en `0600`
et contenir un secret ASCII aléatoire de 32 à 4096 caractères sans espace. Il est lu
au démarrage ; sa rotation nécessite un redémarrage de l'API. Les valeurs des
secrets ne sont jamais passées en arguments des services.

```console
others-control-api --config /etc/others-control/manager.toml --api-config /etc/others-control/api.toml
others-control --config /etc/others-control/manager.toml supervise
```

Le serveur écoute uniquement sur `127.0.0.1:8801` (port configurable). Le rôle
[`role-ansible`](role-ansible/README.md) fournit le frontal Nginx HTTPS, les deux
unités systemd et l'installation sur Debian 13. Le certificat est fourni par
l'exploitant. Les sources uniques des modèles sont dans `role-ansible/templates/`.
La validation sur une VM vierge, le second passage et la mise à jour restent à
effectuer sur la VM à préparer.

| Route | Réponse |
| --- | --- |
| `POST /v1/directives` | `202` après persistance ; `200` pour une répétition identique. Header `Idempotency-Key` obligatoire. |
| `GET /v1/directives/{directiveId}` | État, phase, cible, secteur courant relatifs, dates Unix UTC, prochain essai et erreur éventuelle. |
| `GET /v1/directives?fleetId=…&limit=100&offset=0` | Liste paginée, avec `nextOffset`. |
| `POST /v1/directives/{directiveId}/stop` | `202` pendant l'arrêt, `200` si déjà terminal. |
| `GET /health/live` | Le serveur HTTP répond. |
| `GET /health/ready` | Registre lisible et superviseur actif avec heartbeat de moins de 15 secondes ; sinon `503`. |

Les routes métier exigent `Authorization: Bearer <secret entrant>`. Le JSON de
directive conserve les quatre champs `apiKey`, `fleetId`, `type`, `targetSector`.
Le bearer entrant ne remplace jamais `apiKey`. Les stratégies disponibles sont
`defense_etoile`, `attaque_brutale` et `attaque_brutale_avec_desengagement`. Les coordonnées sont dans `owner_home`
et respectent la parité FCC.
Les champs inconnus, conversions implicites et formats alternatifs sont rejetés.
Une réponse `202` ne valide ni les accès à la flotte ni son arrivée : le worker
s'en charge. Les conflits donnent `409`, les données invalides `422`, une file
pleine ou un registre indisponible `503`. Les erreurs ne restituent jamais le corps
entrant. La limite de corps est 64 Kio ; aucun corps ni header d'authentification
n'est journalisé par l'application ou le proxy fourni.

Les routes de santé acceptent uniquement les connexions locales côté Uvicorn.
Nginx filtre les adresses de supervision autorisées ; aucun header transmis par
le client ne permet de contourner ce filtre. La disponibilité du jeu est sondée
sans secret sur `/api/version` toutes les 30 secondes (`unknown`, `available`,
`unavailable`) et reste informative : son indisponibilité n'empêche pas l'admission.
Le superviseur publie `supervisor.json` dans le répertoire du registre, sans nouveau
schéma SQL. Le contrôle vérifie aussi son verrou, pas seulement la date du fichier.

Exemple sans secret dans les arguments : préparez un fichier privé contenant
les headers `Authorization`, `Idempotency-Key` et `Content-Type: application/json`,
et un JSON privé de directive, tous deux en `0600`, puis :

```console
curl --header @/chemin/prive/headers.txt --data-binary @/chemin/prive/directive.json https://others-control.example.net/v1/directives
```

Le contrat peut être exporté en JSON sans démarrer le service ni ouvrir le registre :

```console
others-control-api --config scripts/others_control/manager.example.toml --api-config scripts/others_control/api.example.toml --export-openapi
```

Les tests HTTP requièrent les extras de développement : `pip install -e './scripts/others_control[test]'`.
Ils vérifient également que le document OpenAPI versionné correspond au contrat
généré par l'application. `others-control check-state` valide les états existants
avant une mise à jour, sans transformation implicite.

Validation locale de phase 4 le 8 décembre 2026 : 306 tests Python et 4 868 tests
PHP API réussis ; paquet installé hors dépôt ; test HTTPS derrière Nginx sur des
ports temporaires ; unités rendues vérifiées avec `systemd-analyze verify` ;
syntaxe Ansible et second rendu des modèles sans changement. Aucun service n'a
été installé sur l'hôte de développement. Le déploiement complet et l'idempotence
du rôle sur Debian 13 restent à valider sur la VM dédiée.

`defense_etoile` prépare et achemine maintenant la flotte vers le secteur initial
demandé, puis active la défense habituelle. Les déménagements autonomes restent
permis après cette installation et ne sont pas annulés lors d'une reprise.

### Installation initiale — phase 3

Le contrôleur demande le rappel des auxiliaires déployés libres (`POST .../recall`)
et l'interruption des moissons actives (`DELETE .../harvest`). Il attend la fin
effective des rappels et annulations ; les autres tâches se terminent normalement.
Il ne lance ni nouvelle moisson ni nouvelle construction pendant la préparation.
Les unités mobiles survivantes se regroupent auprès du vaisseau mère avant le
départ ; les gardiens affectés à des dépôts sont exclus et continuent leur défense.
Une attaque de dépôt ne détourne pas le porteur pendant l'installation.

Le trajet utilise des étapes d'au plus dix secteurs. Le porteur part en dernier,
et le point de passage est sauvegardé pour reprendre un départ partiellement
accepté. Une étape attend l'arrivée de toutes les unités mobiles ; l'installation
n'est acquise qu'après leur arrivée réelle et la disponibilité des auxiliaires.
La défense tactique locale reste active pendant la préparation.

Les phases sont `preparing`, `waiting_tasks`, `regrouping`, `waiting_fuel`,
`waiting_scan`, `travelling`, `defending_during_preparation`, puis `defending`.
`show` expose également `currentSector` dans le référentiel `owner_home` (null
pendant un transit sans secteur observable). La cible initiale reste `targetSector`.
`progress_at` évolue lors d'un changement d'état d'installation ou d'une commande
acceptée ; le heartbeat continue pendant une attente sans progrès.

Le ravitaillement réutilise les transferts existants, en réservant le prochain saut
du porteur. Une pénurie reste `running / waiting_fuel`, sans abandon automatique
ni délai maximal. Un auxiliaire ou un vaisseau éloigné à court de carburant peut
nécessiter une intervention : aucun abandon ni secours improvisé n'est déclenché.

La cible et les étapes doivent disposer d'un scan détaillé sans trou noir confirmé.
Les scans insuffisants sont relus en `waiting_scan`, sans lancer une exploration
risquée. **Un secteur jamais visité ne devient pas détaillé par simple attente** :
il faut une connaissance acquise par la flotte pour débloquer cette situation.
Un danger confirmé ou une destination refusée donne respectivement
`blocked / installation_danger_confirmed` ou `installation_target_inaccessible`.
Aucune autre destination n'est choisie automatiquement.

### Mise à jour des états tactiques v1/v2 vers v3

Le paquet 0.5.0 exige l'API du jeu **v158**, notamment `missileEngagements` dans
la réponse de flotte : déployez d'abord le jeu. Les points de reprise tactiques
passent au format **3**, sans changement du schéma SQL. Arrêtez le superviseur
et ses workers, puis utilisez la migration explicite (simulation par défaut) :

```console
python3 -B scripts/others_control/migrations/migrate-tactical-state.py --config scripts/others_control/manager.toml
python3 -B scripts/others_control/migrations/migrate-tactical-state.py --config scripts/others_control/manager.toml --apply --backup /chemin/prive/registry-avant-assaut.sqlite3
```

La sauvegarde SQLite est obligatoire à l'application et ne doit pas déjà exister.
La migration prend les verrous du superviseur et des flottes, refuse les cycles
incomplets et commandes incertaines, préserve les défenses déjà validées en phase 2
et remet en file les seuls blocages `target_installation_not_implemented`.
Les installations v2 sont conservées ; leur nouvel état d'assaut est vide.
Les autres blocages ne sont pas levés. Le runtime accepte uniquement le format 3.
Un registre neuf ne nécessite aucune migration. Le rôle Ansible applique cette
migration sur demande avec `others_control_migrate_tactical_state: true`.

## Attaque brutale

Soumettez une directive avec `type: "attaque_brutale"`, la flotte équipée et son
secteur cible. Les routes REST et commandes `submit`, `show` et `stop` sont les
mêmes que pour la défense étoile. Exemple de corps JSON à conserver dans un
fichier privé pour l'envoyer par la commande `curl` décrite plus haut :

```json
{
  "apiKey": "<cle-others>",
  "fleetId": "fleet_0123456789abcdefabcd",
  "type": "attaque_brutale",
  "targetSector": {
    "frame": "owner_home",
    "relative": {"x": 2, "y": 0, "z": 0}
  }
}
```

La flotte rappelle les auxiliaires disponibles, interrompt les moissons et attend
les autres tâches, puis rejoint la cible par déplacements ordinaires. L'assaut
commence après l'arrivée des vaisseaux survivants. Les escorteurs attaquent les
sondes du secteur, puis les Mannies déployées ou éjectées. À priorité égale, la
cible ayant le moins de missiles engagés est servie en premier. Aucune poursuite
hors du secteur ; les nouveaux arrivants deviennent des cibles. Les futures
catégories se brancheront sur les sélecteurs de `strategies/attaque_brutale/targets.py`.

Le plafond est de **trois missiles par cible pour toute la flotte**. Un tir accepté
compte immédiatement, avant même son lancement par le scheduler. Les tirs sont
retrouvés via `missileEngagements`, y compris ceux d'une directive précédente ou
d'un vaisseau détruit ; ceux des autres flottes ne comptent pas. Un engagement
encore actif compte même si la mort du tireur a marqué son action en échec.
Après disparition de l'engagement, seule une action confirmée `succeeded`,
`failed` ou `canceled` libère sa place. L'absence d'une
action connue donne `blocked / attack_action_unresolved`, sans tirer à l'aveugle.

Le vaisseau mère assure les contre-tirs : d'abord les menaces visant le porteur,
puis celles visant les escorteurs, par échéance d'impact croissante. Il engage
un missile par missile hostile et trois par astéroïde menaçant. Ses auxiliaires
complètent le stock des escorteurs jusqu'à trois, livraisons en cours comprises,
en conservant trois missiles au porteur. Toute sa réserve peut servir à la
défense. Une livraison échouée peut être remplacée avec un autre auxiliaire.
Il n'y a ni fabrication ni moisson pendant l'attaque ; prévoyez l'armement et le
carburant avant l'envoi. La présence d'un transfert en cours ou l'indisponibilité
temporaire d'un auxiliaire ne déclenche pas à elle seule une pénurie.

Le repli est définitif pour cet assaut si le porteur tombe à **15 % d'intégrité**,
si tous les escorteurs meurent ou si des cibles subsistent sans munition offensive
ni ravitaillement possible/en cours. Les trois missiles défensifs du porteur ne
retardent pas cette décision. Sans cible, la flotte reste en attente indéfiniment.

La destination est tirée au hasard à **quinze secteurs**, conservée après reprise,
et peut être inconnue. Le contrôleur utilise des étapes d'au plus dix secteurs.
Le porteur part en premier, sans attendre un escorteur immobilisé ; les survivants
tentent de rejoindre la même destination. Les auxiliaires libres sont rappelés
sans attendre leur retour, et le départ autorise leur abandon selon les règles
du moteur. Les tirs offensifs cessent ; les contre-tirs restent possibles avant
le transit. Un manque de carburant laisse un motif d'attente explicite. À l'arrivée
sur un trou noir, un secteur voisin est choisi, avec mémorisation de ce choix.

Après arrivée sûre, la flotte reprend la **défense étoile et sa régénération**.
La directive reste `running`, avec `phase: defending_after_attack` et son type
initial `attaque_brutale`. Elle ne retourne jamais d'elle-même attaquer la cible.
Pour un nouvel assaut, arrêtez la directive, attendez son état terminal, puis
soumettez-en une nouvelle avec une nouvelle clé d'idempotence. Si le porteur est
détruit, la directive passe à `failed / mothership_destroyed`.

Les phases principales sont `attack_deploying`, `attacking`,
`attack_waiting_targets`, `attack_retreating_<motif>` et `defending_after_attack`.
Les attentes exposent `attack_waiting_tasks`, `attack_waiting_fuel`,
`attack_waiting_scan`, `attack_waiting_movement` ou leurs variantes de repli.
`targetSector` garde la cible demandée et `currentSector` suit le porteur.
Les règles de journalisation, de reprise propre et de blocage en cas de commande
incertaine s'appliquent aussi à cette stratégie.

## Installation et configuration

Python 3.11 minimum ; la VM cible de déploiement est **Debian 13**. Depuis la racine
du dépôt, après installation des paquets système `python3` et `python3-venv` :

```console
python3 -m venv scripts/others_control/.venv
scripts/others_control/.venv/bin/python -m pip install ./scripts/others_control
. scripts/others_control/.venv/bin/activate
```

Les commandes installées fonctionnent depuis n'importe quel répertoire. Pour le
développement, `pip install -e ./scripts/others_control` permet une installation
éditable. La construction du paquet utilise setuptools ; `cryptography` fournit le
chiffrement authentifié des clés Others dans le registre. La distribution exclut les configurations
locales, les secrets et les états des flottes.

Copiez `config.example.toml` vers votre fichier de configuration. Renseignez l'URL
du jeu, le chemin du fichier contenant le token et deux répertoires persistants
accessibles en écriture. Le token est lu depuis `api_token_file`, jamais depuis un
argument de commande. Protégez ce fichier avec des permissions `0600`. Les chemins
relatifs du TOML sont résolus depuis son dossier, indépendamment du répertoire de
lancement. Le chemin de configuration par défaut est `/etc/others-control/config.toml` ;
les exemples ci-dessous utilisent explicitement une configuration locale.

Après l'initialisation du registre décrite ci-dessous, vérifiez l'accès au jeu :

```console
others-control-check --config scripts/others_control/config.toml --manager-config scripts/others_control/manager.toml
```

Les propriétés TOML acceptées sont `base_url`, `api_token_file`,
`logistics_state_dir` et `journal_dir`. Les deux premières sont obligatoires.
Les répertoires par défaut sont `/var/lib/others-control/logistics` et
`/var/lib/others-control/spectator`. Les options de la commande de défense
`--logistics-state-dir` et `--journal-dir` permettent de les remplacer.

### Registre et superviseur — phase 2

Copiez aussi `manager.example.toml` vers `manager.toml` et adaptez ses chemins.
Une installation utilise **un registre et un fichier de configuration de gestionnaire
pour une seule instance du jeu**. Tous les processus doivent utiliser ce même
registre, ses verrous et ses répertoires d'état. SQLite reste sur un disque local.
Le fichier du gestionnaire ne contient aucun token de jeu ; les directives portent
leur propre clé. Le registre conserve seulement sa version chiffrée.

Initialisation explicite, depuis l'environnement Python installé :

```console
others-control --config scripts/others_control/manager.toml keygen
others-control --config scripts/others_control/manager.toml init
```

`keygen` crée une clé locale avec permissions `0600`, sans écraser un fichier.
Conservez cette clé séparément du registre et sauvegardez-la : sa perte empêche
la reprise des directives. `init` crée un registre neuf et refuse tout fichier
existant. L'ouverture normale ne crée ni ne transforme une base. Le SQL canonique
est embarqué dans le paquet et déclaré par `SchemaInitializer::othersControlStatements()` ;
il n'est jamais exécuté dans la base du jeu. Aucun PHP n'est requis sur la VM Python.

Pour reprendre les JSON de flottes de la phase 1, configurez `logistics_dir` et
`journal_dir` avec leurs chemins existants. Les formats de ces fichiers restent
inchangés. Les nouveaux états tactiques sont conservés dans le registre, par flotte,
à partir du premier cycle du gestionnaire ; les décisions anciennes qui n'étaient
qu'en mémoire ne peuvent pas être reconstituées rétroactivement.

Exemple de directive JSON (fichier protégé, ou entrée standard) :

```json
{
  "apiKey": "<cle-others>",
  "fleetId": "fleet_0123456789abcdefabcd",
  "type": "defense_etoile",
  "targetSector": {
    "frame": "owner_home",
    "relative": {"x": 0, "y": 0, "z": 0}
  }
}
```

```console
others-control --config scripts/others_control/manager.toml submit --file /chemin/prive/directive.json --idempotency-key mission-123-defense
others-control --config scripts/others_control/manager.toml supervise
```

La première commande renvoie l'identifiant et l'état durable de la directive sans
restituer la clé. Un renvoi identique retrouve la même directive, même après sa fin.
Une clé d'idempotence réutilisée avec un autre contenu est refusée. Deux demandes
pour la même flotte sont en conflit, même avec deux tokens différents.

Commandes de suivi, depuis un autre terminal :

```console
others-control --config scripts/others_control/manager.toml list --limit 100 --offset 0
others-control --config scripts/others_control/manager.toml show directive_IDENTIFIANT
others-control --config scripts/others_control/manager.toml stop directive_IDENTIFIANT
```

Le superviseur lance jusqu'à `max_active_fleets` processus en parallèle. Au-delà,
les directives restent en file ; `max_queued` borne cette file. Une défense peut
occuper sa place sans limite de durée. Une erreur temporaire utilise `retry_wait` ;
les dates de heartbeat, de progression et de prochain essai permettent de distinguer
un processus vivant d'une flotte qui progresse.

Un seul superviseur peut détenir son verrou. Chaque worker conserve le verrou de
sa flotte ; un heartbeat expiré ne lève jamais ce verrou. Les workers orphelins encore
actifs comptent dans la capacité et arrêtent leurs appels lorsqu'ils constatent la
perte de leur parent. SIGTERM/SIGINT arrête le superviseur et ses enfants ; après
`stop_grace`, les enfants bloqués sont tués et joints avant toute libération de flotte.
Le futur service systemd devra aussi utiliser `KillMode=control-group`.

Pour un diagnostic d'un cycle, avec le superviseur arrêté :

```console
others-control --config scripts/others_control/manager.toml run-once directive_IDENTIFIANT
```

Un cycle terminé passe cette directive en `stopped`. `others-control-defense`
reste une commande de lancement locale : elle dépose une directive visant le secteur
courant, puis utilise le même superviseur. Elle ne contourne plus les réservations.
Les trois commandes locales acceptent `--manager-config` (défaut :
`/etc/others-control/manager.toml`). Leur configuration de connexion doit désigner le
même serveur et les mêmes chemins d'état que celle du gestionnaire ; un écart est refusé.
La construction ponctuelle d'un dépôt réserve également la flotte et journalise son ordre.

### Garanties et limites de reprise

Chaque mutation de jeu est journalisée avant envoi avec son corps et sa clé
d'idempotence ; la réponse est conservée dès réception. Les points de reprise
conservent les observations et retraites des sentinelles, les interceptions déjà
engagées, les lasers, le maintien au dépôt et les échéances de moisson.
Au redémarrage, la flotte et ses actions sont relues avant les décisions suivantes.
Les attentes HTTP, de quota et de reprise sont interruptibles.

Deux situations empêchent une reprise automatique et conservent la réservation :

- `uncertain_command` : l'intention est durable mais la réponse du jeu manque.
- `incomplete_cycle` : un cycle a émis des commandes sans enregistrer son point
  de reprise final, par exemple après une coupure ou un arrêt en cours de cycle.

Le gestionnaire ne réémet pas ces ordres et ne libère pas la flotte en réponse à
un simple `stop`. Conservez le registre et les états pour une réconciliation
opérateur avec le jeu. Aucun effacement de journal ni reprise forcée n'est proposé
comme remède automatique : reconstruire une décision tactique perdue exige des
preuves suffisantes. Un arrêt pendant une attente entre deux cycles propres
permet en revanche une reprise automatique après redémarrage du superviseur.
Les missiles et déplacements déjà acceptés continuent dans le jeu après l'arrêt.

Le quota est commun aux processus partageant un token, y compris les diagnostics,
paginations et alertes. Une file SQLite attribue les départs, respecte `Retry-After`
et les en-têtes de quota. Les cycles d'activité ont priorité ; une demande en attente
cinq secondes rejoint la priorité haute pour éviter la famine. Le rythme configuré
reste une limite de départ des requêtes, pas une garantie de surveillance à vingt secondes.

### Conversion explicite de la configuration existante

Les trois anciens scripts et le chargement JSON ont été supprimés. Pour reprendre
une ancienne configuration, utilisez le script suivant après installation du paquet.
Indiquez les répertoires d'état réellement employés par vos anciens contrôleurs ;
ils ne sont ni déplacés ni transformés. Exemple depuis la racine avec les anciens
chemins par défaut :

```console
python scripts/others_control/migrations/migrate-config.py \
  --source scripts/others_control/config.json \
  --destination scripts/others_control/config.toml \
  --token-file scripts/others_control/api-token \
  --logistics-state-dir var/others-logistics \
  --journal-dir scripts/others_control/logs
```

Simulation par défaut ; ajoutez `--apply` pour créer le TOML et le fichier secret.
Aucun fichier existant n'est écrasé et aucun secret n'est affiché. La source JSON
reste en place pour contrôle ; le programme courant ne la lit jamais.
Les formats et clés des journaux de flottes restent inchangés. Pour une nouvelle
installation sur la VM, choisissez directement les chemins définitifs du TOML.
Le futur rôle de déploiement est décrit dans [role-ansible/README.md](role-ansible/README.md).

## Construction ponctuelle d’un dépôt

La commande choisit le premier auxiliaire embarqué libre du vaisseau mère et lance
la construction d'un dépôt dans son secteur courant :

```console
others-control-build-depot \
  --config scripts/others_control/config.toml \
  --manager-config scripts/others_control/manager.toml \
  --mothership-id ship_0123456789abcdefabcd
```

Pour viser une autre instance, fournissez une configuration contenant son URL et
son fichier de token. La commande vérifie l'identifiant du vaisseau mère, parcourt
ses auxiliaires par pagination et retient le premier identifiant disponible.
Le serveur choisit le secteur courant, réserve les 2 ECE de métaux nécessaires et
renvoie l'action de construction prévue pour trente minutes. Cette commande émet
un ordre de jeu ; coordonnez-la avec le contrôleur de la même flotte.

## Défense étoile — attente

### Journaux spectateur

Le contrôleur écrit automatiquement un journal de bord dans
`{journal_dir}/{mothership-id}.log`, en complément de la sortie
habituelle accessible via `journalctl`. Avec `--fleet-id`, le nom du fichier
utilise également l'identifiant du vaisseau mère, résolu lors de la lecture de
la flotte. L'utilisateur de service doit pouvoir écrire dans `journal_dir`.

Le dossier est créé automatiquement dans le chemin configuré, hors du paquet
installé, y compris les archives et l'état de suivi. Chaque ligne contient une date avec fuseau et une
catégorie ; le fichier est en UTF-8 et ouvert en ajout. Il tourne à **10 Mio**,
avec **cinq archives** (`.log.1` à `.log.5`). Exemple de consultation :

```console
tail -F /var/lib/others-control/spectator/ship_0123456789abcdefabcd.log
```

Événements retenus :

- Démarrage/reprise du contrôleur, effectif et vaisseau mère.
- Moissons lancées : planète, vaisseau, nombre d'auxiliaires et échéance prévue ;
  blocages et reprise. Une ligne est produite par moisson lancée.
- Fabrications de missiles, auxiliaires et vaisseaux : lancement, puis fin ou
  échec lorsque les lectures habituelles des crafts le confirment.
- Alertes centrales, missiles hostiles détectés, tirs et engagements laser,
  rappels de guerre et retraites tactiques.
- Transferts de missiles, carburant et ressources, réparations engagées et
  restauration d'intégrité constatée.
- Affectations, retours et déchargements de navettes, construction de dépôts,
  relèves et déploiements de sentinelles et gardiens.
- Départs programmés, départs et arrivées constatés, recherche d'un nouveau
  système et étapes du déménagement. Les secteurs sont toujours **relatifs**.

Les attentes sélectionnées ne sont pas répétées tant que leur état reste
identique. Les scans ordinaires, requêtes HTTP, délais entre contrôles et erreurs
techniques restent dans la sortie de diagnostic. Le journal n'annonce jamais
une destruction ou une réussite à partir d'une simple disparition du scan ou
de la liste des actions actives. Les résultats disponibles dans les lectures
déjà effectuées sont repris sans requête supplémentaire dédiée ; cela ne
constitue pas un historique exhaustif des fins de moisson, réparations ou impacts.

#### Collecte des alertes

Au démarrage après identification de la flotte, puis toutes les **cinq minutes**,
le contrôleur appelle `GET /api/others/alerts?status=unread`. Il retient uniquement
les alertes des `shipId` connus de sa flotte, les écrit de la plus ancienne à la
plus récente avec leur date d'origine, puis appelle
`POST /api/others/alerts/mark-read` par lots de **500** identifiants maximum.
Il faut donc une requête de lecture et une requête par lot non vide ; toutes
utilisent l'espacement et la gestion de rate-limit habituels. Une API ralentie
peut retarder la collecte. Les messages d'alerte sont conservés tels que fournis
par le serveur, y compris leur langue (actuellement l'anglais).

L'historique des vaisseaux et les identifiants d'alertes écrites en attente
d'acquittement sont sauvegardés dans `{journal_dir}/.state/{mothership-id}.json`.
Conservez ce fichier lors des redémarrages : il permet de rattacher une alerte
à un vaisseau désormais absent, et de retenter un acquittement sans répéter le
message. Les anciens vaisseaux jamais observés ne peuvent pas être attribués :
leurs alertes restent non lues. Plusieurs contrôleurs du même compte peuvent
ainsi suivre des flottes distinctes ; utilisez **un seul contrôleur par flotte**
et **un serveur de jeu par répertoire de logs**.

Une erreur d'écriture ou d'acquittement est signalée dans `journalctl` sans
interrompre le contrôle de la flotte. Les alertes ne sont acquittées qu'après
écriture durable du journal et de leur suivi. Une coupure précisément entre ces
deux écritures peut laisser un doublon exceptionnel, jamais justifier
l'acquittement d'une alerte non sauvegardée. Un état corrompu n'est pas écrasé.

### Dépôts et navettes logistiques

Lorsque la cale du vaisseau mère dispose de **moins de 40 ECE libres**, le
contrôleur organise son déchargement. Les arrivées réservées (`reservedEce > 0`)
doivent d'abord se terminer. La cible est **50 % de remplissage**, dans la limite
des excédents exportables : chaque ressource conserve une réserve pour
**10 auxiliaires et 10 missiles**, ainsi qu'un budget consommable pour les
**trois prochains vaisseaux standards**, indépendamment des constructions déjà
payées et en cours. Ces quantités sont calculées à partir des recettes API.
Les réservations techniques sont également déduites des ressources disponibles.

- Sans dépôt connu ni dépôt local identifiable, un auxiliaire libre construit un dépôt.
- En présence d'un dépôt local, un auxiliaire y dépose les excédents, répartis
  proportionnellement jusqu'à la cible. Une ressource rare reste à bord même si
  une autre encombre la cale. Le deutérium brut est inclus ; les objets et le
  carburant du réservoir restent à bord. Les ressources protégées peuvent
  maintenir l'occupation au-dessus de 50 %.
- Sinon, un vaisseau standard intact, libre et présent auprès du vaisseau mère est
  affecté au dépôt connu le plus proche. Il doit posséder un auxiliaire embarqué libre.
  Le vaisseau mère le ravitaille pour l'aller-retour si nécessaire, puis le charge
  via son auxiliaire, ressource par ressource, dans la limite de la capacité libre
  de la navette. La composition de la cargaison est proportionnelle aux excédents.
- Si aucun transporteur local n'est admissible, le contrôleur rappelle une
  sentinelle intacte et disponible d'un secteur voisin, même en présence d'une
  menace à son poste. Les sentinelles voisines ont la même durée de retour et
  sont départagées par identifiant. Elle doit avoir ses auxiliaires libres et
  embarqués, de la place en soute et le carburant pour rentrer, puis pouvoir
  effectuer l'aller-retour au dépôt après ravitaillement. Elle est réservée
  dès le rappel, puis réintègre la formation après la mission. Les gardiens
  affectés aux dépôts ne sont pas réquisitionnés.
- Après confirmation de tous les chargements, la navette rejoint le dépôt par
  étapes de dix secteurs au maximum, décharge ses ressources via son propre auxiliaire,
  attend sa fin de tâche, puis revient auprès du vaisseau mère. D'autres navettes
  peuvent partir sans attendre ce retour pour poursuivre le déchargement vers
  50 %. Le budget protégé et la cible sont réévalués à chaque chargement.

Les navettes restent exclues des déploiements, rappels et tâches de défense jusqu'au
retour, y compris pendant les contrôles rapides de défense centrale. L'alerte centrale
garde la priorité sur la progression logistique. Une attaque détectée par un gardien
de dépôt mobilise cependant aussi les navettes : leur mission logistique est suspendue
jusqu'à la fin du maintien défensif au dépôt. La production et la moisson du
vaisseau mère attendent pendant une construction de dépôt, un dépôt local ou le
chargement d'une navette ; elles peuvent reprendre pendant le rappel et le voyage.
Sans excédent exportable ou transporteur admissible, un message explique le
blocage du déchargement et la production reste autorisée à libérer de la place.

Le journal est enregistré sous `logistics_state_dir`, séparément par serveur et
flotte. Il conserve les étapes, les identifiants d'action et les requêtes avec leurs
clés d'idempotence avant envoi, pour reprendre après un redémarrage ou une réponse
HTTP perdue. Conservez ce répertoire et utilisez un seul contrôleur par flotte.
`--logistics-state-dir CHEMIN` permet de changer son emplacement. Les coordonnées
du journal sont relatives et il ne contient pas le token API.

Le coût de carburant par étape est de 2 points par défaut. Ajustez
`--logistics-fuel-per-hop` si le serveur utilise un autre coût. Le contrôleur attend
si aucun transporteur admissible, auxiliaire ou carburant suffisant n'est disponible.

### Gardiens des dépôts connus

Chaque secteur renvoyé par `GET /api/others/fleets/{fleetId}/known-depots` reçoit
**quatre gardiens standards** de cette flotte. Plusieurs dépôts dans un même secteur
ne multiplient pas cet effectif. Le contrôleur privilégie les vaisseaux déjà sur
place, puis les vaisseaux disponibles auprès du vaisseau mère, avec priorité aux
mieux armés. Les navettes en mission et l'éclaireur de déménagement sont exclus.
Si l'effectif manque, les places restantes sont complétées aux cycles suivants.

Les affectations et les trajets sont persistants : un gardien déjà en route réserve
sa place, y compris après redémarrage. Les trajets éloignés se font par étapes d'au
plus dix secteurs ; un départ exige le carburant de l'aller-retour. Un secteur
voisin protégé par ces gardiens ne reçoit pas de cinquième vaisseau comme sentinelle.

Chaque gardien utilise les mêmes observations, priorités de tir, interceptions et
engagements laser que les sentinelles, y compris lors des contrôles d'activité
rapides, mais **ne se replie jamais en réponse à une menace**, même sans munitions
ou après un engagement laser. Les gardiens continuent leur surveillance pendant
une alerte centrale.
Leur stock de missiles est inclus dans l'objectif de production de la flotte ;
ceux présents auprès du vaisseau mère participent au réarmement, au ravitaillement
et aux réparations.

Un vaisseau disponible intact possédant **strictement plus de missiles** peut relever
un gardien non engagé. Le remplaçant part d'abord ; l'ancien garde le poste jusqu'à
son arrivée effective, puis revient auprès du vaisseau mère. Une relève déjà en
route empêche d'en envoyer une seconde pour le même gardien. Un gardien perdu
libère sa place pour un renfort. Les relèves sont suspendues pendant une mobilisation.

Les gardiens **restent aux dépôts lors des déménagements pour les ressources**.
Leurs affectations et leurs relèves ne bloquent pas le déplacement de la flotte mobile.
Les affectations sont conservées dans `*.guards.json`, dans le répertoire
`--logistics-state-dir`, séparément par serveur et flotte et en coordonnées relatives.

Une réaction tactique d'un gardien déclenche le rassemblement de **toute la flotte**
dans son secteur : vaisseau mère, sentinelles, navettes, éclaireur et gardiens des
autres dépôts. La simple présence d'une sonde reste sans effet déclencheur tant
qu'aucun événement tactique n'est détecté. La recherche de ressources en cours est
abandonnée. Les déplacements se font par étapes de dix secteurs au maximum ; les
vaisseaux en transit terminent leur étape, et les vaisseaux occupés attendent leurs
auxiliaires ou réservations avant de partir. Un manque de carburant local est traité
avant le départ du vaisseau mère. Les gardiens du dépôt attaqué restent à leur poste.
Si plusieurs dépôts signalent une menace dans le même contrôle, le premier dans
l'ordre des coordonnées relatives est retenu ; cette destination reste fixe jusqu'à
la fin de la mobilisation.

Dès l'arrivée du vaisseau mère, la **défense centrale** prend le relais sur place,
avec tous les vaisseaux présents, gardiens et navettes compris. Après l'arrivée du
dernier vaisseau survivant, la flotte reste regroupée pendant **au moins deux heures**,
puis tant que la défense centrale détecte une menace, notamment une sonde.
La formation en étoile, les relèves, les navettes et les déménagements sont suspendus
pendant ce maintien. Les réparations, le réarmement et le ravitaillement locaux
continuent ; la production et la moisson locales restent possibles hors combat.
Les missions habituelles reprennent ensuite depuis la nouvelle position du vaisseau
mère. L'alerte et le délai de deux heures sont conservés dans les points de
reprise tactiques du registre ; une reprise propre restaure leur échéance initiale.

### Déménagement après épuisement du secteur

Lorsqu'un scan détaillé du secteur du vaisseau mère ne contient plus aucune
planète `harvestable: true`, le contrôleur cherche un nouveau système. Une
information de scan insuffisante ne déclenche pas de déménagement.

- Il examine d'abord les douze voisins directs occupés par un vaisseau standard
  de la flotte, dans l'ordre de la formation, et choisit le premier qui contient
  une planète moissonnable.
- À défaut, il affecte un vaisseau disponible du secteur central, ou une sentinelle
  si aucun vaisseau local n'est disponible. Les navettes logistiques restent réservées.
  Cet éclaireur visite successivement les 50 secteurs FCC à distance exactement 2
  selon la métrique du jeu, dans l'ordre des coordonnées relatives `(x, y, z)`.
  Chaque secteur est inspecté à l'arrivée ; un scan encore imprécis est attendu.
- Sous 4 points de deutérium, la recherche est mise en pause et l'éclaireur revient
  auprès du vaisseau mère. Le ravitaillement existant complète son réservoir ; la
  recherche reprend après la fin effective du transfert et le plein, au prochain
  secteur non inspecté. Le vaisseau mère conserve le carburant d'un déplacement.
  Si le coût configuré dépasse 2 points, le seuil protège aussi l'aller-retour.
- Dès qu'une destination est trouvée, les nouvelles productions et missions
  logistiques restent suspendues. Les navettes déjà parties finissent leur mission
  et reviennent ; les auxiliaires occupés ou déployés sont attendus. Les vaisseaux
  qui manquent de carburant pour rejoindre la destination reviennent se ravitailler.
  Chaque vaisseau de la flotte mobile reçoit ensuite son déplacement, par étapes si nécessaire.
  La formation se redéploie autour du nouveau centre au cycle suivant l'arrivée
  de **toute la flotte mobile**, y compris les vaisseaux dont le départ a été retardé.
  Les gardiens restent affectés à leurs dépôts et sont exclus de cette attente.

Pendant la recherche, la défense reste active avec les autres vaisseaux ; l'éclaireur
est exclu des ordres de formation et de défense centrale. La production et les
nouvelles missions logistiques attendent déjà pour préparer le départ. Si toute la
couronne est vide, l'éclaireur revient et la recherche attend un voisin occupé
moissonnable, sans refaire les mêmes visites en boucle.

La progression, l'éclaireur, son retour pour ravitaillement et la destination sont
conservés dans un fichier `*.relocation.json` du répertoire `--logistics-state-dir`,
séparément par serveur et flotte. Conservez ce journal pour reprendre la recherche
ou le déplacement après redémarrage. Il utilise exclusivement des coordonnées relatives.

### Exécution et défense

Le contrôleur maintient le vaisseau mère au centre et jusqu'à une sentinelle dans
chacun de ses douze secteurs voisins. Il tient compte des vaisseaux déjà sur
place et de ceux qui sont en mouvement, rappelle les vaisseaux hors formation
et exclut uniquement les trous noirs confirmés par un scan détaillé. Un scan
incertain n'interdit donc pas un déploiement.

Lancez le mode continu avec l'identifiant public du vaisseau mère :

```console
others-control-defense --config scripts/others_control/config.toml --manager-config scripts/others_control/manager.toml --mothership-id ship_0123456789abcdefabcd
```

Vous pouvez aussi désigner directement la flotte ; son vaisseau mère est alors
identifié automatiquement :

```console
others-control-defense --config scripts/others_control/config.toml --manager-config scripts/others_control/manager.toml --fleet-id fleet_0123456789abcdefabcd
```

Pour vérifier une seule réconciliation sans maintenir le processus en attente :

```console
others-control-defense --config scripts/others_control/config.toml --manager-config scripts/others_control/manager.toml --once --fleet-id fleet_0123456789abcdefabcd
```

Le contrôleur vérifie toutes les vingt secondes les activités attribuables aux
sondes dans le secteur du vaisseau mère et depuis chaque sentinelle en poste.
La réconciliation générale de la flotte
reste espacée d'au plus cinq minutes et se réveille plus tôt lorsque `arrivalAt`
annonce une arrivée. Les rappels dépassant la portée
d'un mouvement sont automatiquement découpés en étapes de dix secteurs. Un
vaisseau seul déjà immobilisé dans un secteur contenant un trou noir n'est pas
encore rappelé dans cette version.

Au lancement, le contrôleur affiche un état de chaque vaisseau de la flotte :
position relative, état courant, nombre total et déployé d'auxiliaires, nombre
de missiles en inventaire et éventuel mouvement avec sa destination relative et
son heure d'arrivée prévue. Une ligne d'inventaire détaille également
l'occupation et les réservations de la soute, les quantités de ressources et les
objets regroupés par type.

Une sonde, une Manny ou un missile visant le vaisseau mère détecté dans son secteur
déclenche la défense centrale. Les autres vaisseaux de la flotte présents dans ce
secteur tirent en priorité un missile par missile entrant pour tenter de
l'intercepter, y compris les gardiens et navettes présents. Le vaisseau mère ne
fournit pas ces intercepteurs. Les missiles visant d'autres vaisseaux sont ignorés
par cette défense centrale. Une tentative acceptée ou un intercepteur Others déjà
visible empêche tout nouveau tir contre le même missile pendant sa présence,
même si l'interception échoue ; faute de munition ou après un refus de tir,
l'interception reste à tenter.
Les gardiens locaux délèguent leurs réactions aux missiles à cette défense
commune afin de respecter la limite d'un intercepteur par cible.
Les sentinelles voisines disponibles sont rappelées et le
redéploiement normal est suspendu pendant l'alerte. La flotte maintient quatre
missiles en vol vers chaque sonde présente et remplace ceux qui disparaissent du
scan. Chaque Manny détectée reçoit un verrouillage laser provenant d'un vaisseau
local distinct disposant de plus de 12 points de deutérium. Les ordres acceptés
mais pas encore visibles sont suivis temporairement pour éviter les tirs en
double pendant le traitement de l'ordonnanceur.

Chaque sentinelle compare aussi ses observations locales d'un cycle au suivant
et applique les procédures d'engagement suivantes :

- une Manny déployée nouvelle ou dont l'état spatial change reçoit le premier
  missile disponible, puis sa sonde porteuse le second ; à défaut de missile et
  avec plus de 12 unités de deutérium, la sentinelle maintient un laser pendant
  dix minutes. Elle retourne ensuite auprès du vaisseau mère ;
- un missile lancé par une sonde est intercepté en priorité, puis la sonde est
  visée si un second missile reste disponible, avant le retour ;
- une Manny éjectée reçoit un missile sans provoquer de retour ;
- l'apparition, la modification ou la disparition d'un objet à la dérive ou
  d'un conteneur détaché déclenche un missile vers une sonde locale puis le
  retour ;
- le démarrage ou la modification des paramètres d'une trajectoire d'astéroïde
  motorisé déclenche un missile vers l'astéroïde puis un autre vers une sonde,
  sans repli de la sentinelle ;
- un changement de marqueurs de navigation déclenche un missile vers une sonde
  locale puis le retour.

Une seule munition respecte toujours l'ordre de priorité indiqué. Les missiles
déjà lancés par les Others sont ignorés et les alertes d'impact ne provoquent
aucune action supplémentaire.

À chaque réconciliation générale, les réparations passent avant la distribution
des missiles, le ravitaillement et la production, y compris pendant une alerte
de défense centrale. Chaque vaisseau endommagé disposant des métaux nécessaires
affecte un seul auxiliaire libre embarqué à la réparation de toute son intégrité
manquante, en appelant `POST /api/others/ships/{shipId}/auxiliaries/{auxiliaryId}/repair`.
Cela vaut aussi pour une sentinelle qui possède déjà son propre stock de métaux.
Les réparations `auxiliary_repair` en cours sont relues depuis les auxiliaires
à chaque cycle : un redémarrage ne lance pas une seconde réparation. Leur
échéance participe au réveil du contrôleur.

Le vaisseau mère fournit aux vaisseaux endommagés présents dans son secteur,
sans mouvement engagé, le complément exact de métaux encore nécessaire.
Chaque livraison utilise un auxiliaire libre du vaisseau mère et un transfert
d'inventaire de ressource `metals`. Les métaux réservés sont exclus des stocks
disponibles, et la capacité libre du destinataire est vérifiée. La réparation
du vaisseau mère est prioritaire sur ces livraisons. Si le stock ou les
auxiliaires manquent, l'opération est reportée ; aucune livraison partielle
n'est lancée. Tout transfert d'inventaire encore actif sur les auxiliaires du
vaisseau mère suspend les nouvelles livraisons de métaux, y compris après
redémarrage. Après réception, le destinataire lance sa réparation au cycle suivant.

Le calcul des besoins utilise **0,01 ECE de métaux par point d'intégrité**.
Si le serveur utilise un autre coût Manny, indiquez la même valeur avec
`--repair-metals-per-integrity-point` ; la durée reste déterminée par le serveur.
Les vaisseaux endommagés présents auprès du vaisseau mère restent au centre
jusqu'à leur réparation complète avant de pouvoir repartir en sentinelle.

En parallèle de cette formation, le vaisseau mère entretient sa logistique :

- les crafts abordables sont lancés avant la moisson, avec priorité aux
  auxiliaires jusqu'à un total projeté de 30, puis aux missiles jusqu'à un
  stock global de 60 dans la flotte ;
- les crafts déjà actifs comptent dans ces objectifs afin d'éviter une
  surproduction ;
- le vaisseau mère conserve toujours 10 missiles disponibles et confie son
  surplus, par vagues, aux vaisseaux présents dans son secteur. Les moins armés
  sont servis en premier afin de réduire les écarts, sans jamais compléter un
  vaisseau au-delà de 3 missiles ;
- une vague mobilise au plus un auxiliaire et un missile par destinataire. Le
  contrôleur se réveille à la fin des transferts avant de poursuivre la
  répartition ; pendant ce délai, la fabrication d'auxiliaires et la moisson
  continuent, mais les nouveaux crafts de missiles attendent que le stock
  global redevienne observable ;
- jusqu'à vingt auxiliaires embarqués encore disponibles moissonnent une planète
  locale dont le scan Others indique `harvestable: true` ; avec un seul
  auxiliaire, celui-ci crafte dès que la recette d'un auxiliaire est abordable,
  sinon il moissonne ;
- les actions de moisson canoniques sont relancées au fil de leur achèvement et
  regroupées en fenêtres d'une heure. Une action encore active à la fin d'une
  fenêtre n'est pas annulée, notamment pour ne pas perdre la progression sur
  une planète habitée ;
- une fois 30 auxiliaires et 60 missiles atteints, la moisson continue tant
  qu'une planète locale est moissonnable, même si la réserve est complète ou
  si trois constructions de vaisseaux sont déjà actives. La réserve de
  reconstruction représente 250 ECE de métaux, 25 de glace, 60 de composés
  carbonés et 10,5 de deutérium.

Lorsque ces objectifs logistiques sont atteints, les ressources excédant la
réserve de reconstruction peuvent financer des vaisseaux standards. Le
contrôleur lance jusqu'à **trois constructions actives simultanément**, avec
un auxiliaire embarqué libre par construction. Il lit les coûts dans la
recette API `standard_ship` : actuellement 6 000 ECE de métaux, 1 000 de glace,
2 000 de composés carbonés et 100 de deutérium de soute, pour sept jours de
construction. La réserve reste disponible après chaque lancement. Le budget
protégé des dépôts est consommable pour ces constructions : un seul vaisseau
finançable suffit pour lancer un chantier, sans attendre le financement des trois.

Les crafts `standard_ship` en état `queued` ou `running` sont recomptés depuis
l'API à chaque cycle, y compris après redémarrage. Une construction achevée
ou échouée libère une place pour le cycle suivant, sous les mêmes conditions
de ressources et de disponibilité. Les autres fonctions continuent et la
production d'auxiliaires/missiles reste prioritaire. La moisson continue avec
les auxiliaires restants après les constructions, jusqu'à épuisement de toutes
les planètes moissonnables du secteur, puis le déménagement prend le relais.

La capacité libre de la soute et les réservations en cours limitent toujours la
taille de l'essaim. Les planètes non habitées sont choisies avant les planètes
habitées lorsque plusieurs cibles sont disponibles.

Le vaisseau mère ravitaille aussi les autres vaisseaux de sa flotte présents
dans son secteur et sans mouvement engagé. Après la distribution des missiles
et avant les crafts/moissons, il affecte un auxiliaire embarqué disponible par
destinataire, dans l'ordre des identifiants publics. Chaque transfert complète
le réservoir cible, dans la limite du carburant encore disponible sur le
vaisseau mère : le dernier plein peut donc être partiel. Aucun minimum de
carburant n'est conservé sur le vaisseau mère ; seule sa réserve de propulsion
est utilisée, pas le deutérium de sa soute.

À chaque réconciliation générale, le contrôleur recharge les vaisseaux et les
`activeActions` de la flotte. Tant qu'une action `deuterium_transfer` est
`queued` ou `running`, quel que soit son vaisseau source ou son secteur, aucun
nouveau ravitaillement n'est lancé. Cette règle s'applique dès le premier cycle
après un redémarrage. Une échéance `endsAt` dépassée ne suffit pas : le script
attend la fin effective de toutes les actions, puis recalcule les besoins à
partir du nouvel état API. Les transferts durent cinq minutes, sous réserve du
traitement par l'ordonnanceur. Leurs échéances participent au réveil du cycle.
Pendant cette attente, la défense, la formation, la distribution de missiles,
les crafts et la moisson poursuivent leurs propres cycles avec les auxiliaires
disponibles.

Une sentinelle voisine sans missile **ou endommagée** est relevée lorsqu'un
vaisseau **intact**, armé et disponible se trouve auprès du vaisseau mère.
Le remplaçant part en premier ; la
sentinelle ne reçoit son ordre de retour qu'après acceptation de ce
déplacement, afin de ne pas dégarnir le secteur sur un premier échec. Une
sentinelle engagée tactiquement n'est pas relevée. Comme les transferts
d'inventaire exigent la présence des deux vaisseaux dans le même secteur, les
sentinelles voisines sont réarmées et approvisionnées en métaux par cette rotation.
Si le retour est temporairement impossible, le remplaçant intact armé conserve
le poste à son arrivée et le vaisseau endommagé est rappelé. Un remplaçant déjà
en route empêche un second départ de relève vers le même secteur.

Les observations passent par `GET /api/others/sector`, avec le vaisseau mère
comme désignateur de flotte. La précision du scan et l'historique de visite
restent propres à cette flotte. Les Mannys déployées sont suivies par la route
`autonomous-units` de la sentinelle et les stocks par son inventaire.
Les deux routes d'observation tactique du vaisseau mère et des sentinelles en
poste sont interrogées toutes les vingt secondes ;
les lectures d'inventaire et les commandes ne sont ajoutées qu'en cas d'engagement.

Les appels HTTP sont espacés d’au moins une seconde, y compris pendant les
cycles et la pagination. Ce délai se règle avec `--request-interval-seconds`
(par exemple `2` si plusieurs scripts partagent le token). Après un HTTP 429,
le contrôleur attend le `Retry-After` indiqué par le serveur, puis rejoue
uniquement la requête refusée, avec le même corps et la même clé d’idempotence.
Le cycle reprend à cet endroit, sans refaire les appels déjà réussis (également
avec `--once`). Sans délai serveur exploitable, l’attente augmente de 5 à 300
secondes. Ctrl+C permet d’arrêter l’attente. Ces pauses peuvent allonger les
cycles de surveillance.
La régulation est partagée entre les processus utilisant le même registre et le même token.

### Architecture et tests

Le paquet installable expose `others-control`, `others-control-api` et trois commandes spécialisées : `others-control-defense`,
`others-control-check` et `others-control-build-depot`. `cli/` construit leurs
dépendances ; `manager/worker.py` exécute la boucle via le protocole
`strategies/base.py`. Le superviseur utilise des processus séparés, un registre SQLite et des verrous
Linux. La boucle accepte une horloge et une attente injectées,
conserve les échéances d'activité, de réconciliation et d'alertes, et ferme le
journal même lors d'une interruption pendant une reprise réseau.

`game_api/` fournit le transport HTTP, le protocole `OthersApi`, les contrats et
les types spatiaux communs. Son observateur est une interface injectée, sans
import du journal concret ni des tactiques. `observability/` contient le journal
spectateur ; `strategies/defense_etoile/` conserve les décisions de formation,
combat et logistique. `installation.py` orchestre la préparation et l'acheminement
initial ; son état est sauvegardé avec les décisions tactiques dans le registre.

La suite Python se lance depuis la racine du projet :

```console
python3 -B -m unittest discover -s scripts/others_control/tests -v
```

Validation de phase 3 le 7 décembre 2026 : 296 tests Python réussis. Deux workers
ont également installé deux flottes de test via l'API HTTP de développement,
avec rappel d'un auxiliaire déployé, déplacements, arrivées, activation de la
défense et arrêt propre. Les cibles étaient connues des flottes ; les échéances
des seules actions de test ont été accélérées côté moteur. La clé de test a
ensuite été révoquée.
