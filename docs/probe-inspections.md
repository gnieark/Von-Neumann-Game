# Inspection des sondes — lot V3, API v151

L'action Manny existante accepte une sonde adverse locale comme cible :

```http
POST /api/probe/{probeId}/mannies/{mannyId}/inspect-sector-object
Content-Type: application/json

{"objectId":"probe-42"}
```

`42` est l'ID numérique public de la sonde cible. Le préfixe `probe-` distingue
cette cible des objets du secteur ; il ne désigne pas un container. L'endpoint
de la sonde sélectionnée et les batches d'actions utilisent le même format.
Une cible propre, inconnue, disparue ou hors secteur répond `404 not_found`.
Les ID ont une partie décimale positive sans zéro initial ni dépassement d'entier.

L'action mobilise une Manny inactive. Les deux sondes et la Manny doivent être
présentes dans le même secteur : le réseau SCUT ne permet pas de contourner
cette rencontre. Les inspections distantes des autres objets conservent leur
fonctionnement. La visibilité des mouvements est relue sans faire avancer les
mouvements ni verrouiller la victime. Une inspection dure deux fois le paramètre
commun `manny.actions.miningTravelSeconds`, soit 1 800 secondes avec la
configuration actuelle.

L'acceptation renvoie HTTP 202 et la tâche Manny avec
`target: {id: "probe-42", type: "probe", name: "…"}`. À sa résolution par le
scheduler, `manny.task.probeReport` contient seulement :

```json
{
  "activityStatus": "inactive",
  "message": "Cette sonde est inactive. Vous pouvez consulter ses containers et envoyer une Manny récupérer leur contenu."
}
```

`activityStatus` vaut `active` ou `inactive`. Le propriétaire est réévalué à la
fin : une activité NULL reste protégée ; exactement 60 × 24 heures UTC reste
protégé ; le dépassement strict ouvre la connaissance partagée par joueur.
Un réveil pendant l'inspection produit le rapport actif, sans nouvelle
connaissance. La référence de l'activité est interne ; elle n'est pas exposée
avec les dates ou l'ancienneté du propriétaire. Le rapport ne contient pas
l'inventaire. La disparition ou l'état terminal de la cible produit
`result: failed`, `failureReason: target_unavailable`, sans `probeReport`.
La Manny suit le rangement, l'attente de place ou l'oubli existants.

Chaque inspection terminée inscrit une alerte persistante `manny_report` sur la
sonde cible, en nommant la Manny et sa sonde d'origine et en invitant le joueur
à effectuer une action pour réveiller ses systèmes de sécurité. La sonde de
l'inspecteur reçoit aussi un rapport persistant. Les deux alertes utilisent
`report.objectType: probe`. Les noms publics sont figés au lancement pour
l'identité de l'auteur ; les noms révélant des coordonnées sont remplacés par
un libellé public. Le champ interne `inspectionActor` est omis de la télémétrie.

La clé de preuve est `inspection:{scheduledEventId}`, unique par destinataire.
La preuve protège ensemble l'attribution de connaissance et l'alerte, dans la
transaction d'admission qui englobe la prise de l'événement, la tâche Manny
et l'acquittement. Un savepoint annule les mutations partielles si une cible
devient indisponible et que le handler transforme ce refus en résultat métier.
Une erreur SQL annule l'unité complète. Les preuves survivent à la suppression
des alertes ; un rejeu ne recrée ni alerte ni ancienne autorisation. Deux
inspections distinctes produisent chacune une alerte, même si leurs textes et
échéances sont identiques.

V3 n'étend pas encore la politique de reprise SQL différée : ce travail relève
de V6. Le schéma V1 est un prérequis ; aucune migration supplémentaire à V3.
Aucun reset d'activité ni déploiement n'est effectué par cette livraison.
La projection et le GET d’inventaire sont livrés en V4 (API v152) ; les
prélèvements et la WebUI complète restent V5–V7. V3 est une
étape intermédiaire non déployable avant validation globale V8.

Validation : suites API et moteur, ainsi que concurrence SQLite et MariaDB
sur les bases/tables isolées des lanceurs. Les scénarios spécifiques résident
dans `tests/Support/ProbeInspectionTests.php`, `ProbeInspectionHttpTests.php`
et `ProbeInspectionConcurrencyTests.php`. Ils incluent la panne après insertion
d'alerte, la disparition après insertion de preuve, le rejeu après suppression,
les deux workers concurrents, le changement de noms et le refus SCUT réel.

## Affichage WebUI (V7)

Le formulaire Manny d’inspection propose maintenant les sondes étrangères
présentes dans le secteur local sous `probe-{id}`. Les projections
`probe_storage` restent des entrées de stockage et n’apparaissent pas parmi
les cibles d’inspection, de minage ou de combat. Après l’inspection, la fiche
de la Manny affiche seulement le statut actif/inactif et l’accès possible à
l’inventaire, ou le motif d’échec. Les textes de la vue passent par le
traducteur français/anglais ; aucune date d’activité n’est affichée.
