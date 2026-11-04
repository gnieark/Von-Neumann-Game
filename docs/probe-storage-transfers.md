# Prélèvements des sondes inspectées — lot V5, API v153

Le transfert Manny existant accepte désormais les stockages `probe_storage`.
La WebUI complète et les reprises SQL différées restent respectivement V7 et V6 ;
la fonctionnalité demeure non déployable avant la validation V8.

## Contrat

```http
POST /api/probe/{receivingProbeId}/mannies/{mannyId}/storage-transfers
Idempotency-Key: cle-unique
```

```json
{
  "objectId": "probe-42-container-probe-core",
  "containerId": "probe-core",
  "direction": "from_storage",
  "kind": "resources",
  "resources": {"metals": 0.05}
}
```

Pour les objets, utiliser `kind: "items"` et `itemIds` à la place de `resources`.
Les UID complets sont conservés. La sonde de l’URL et `containerId` désignent
le destinataire. La source est exclusivement le container physique identifié
sur la sonde adverse. Le GET de suivi reste
`/api/probe/{receivingProbeId}/storage-transfers/{transferId}`.

La réponse 202 reste l’acceptation initiale ; son rejeu idempotent ne recrée
ni transfert, ni réservation, ni alerte. Le GET de suivi donne l’état courant.
`to_storage` est refusé avec `invalid_direction`. La cuve, les Mannys, les
supports de containers et les équipements installés sont refusés avec
`protected_cargo`. Métaux, glace, composés carbonés et vrais objets transportés
restent admissibles même lorsque la victime n’a plus de Manny ou de carburant.
Les engagements des déplacements internes de stockage sont pris en compte.

L’inactivité et la connaissance suivent les règles de
[consultation des stocks](probe-storage-inventory.md). Présence locale,
acteur, identité des containers, engagements de stock et place réservée sont
revérifiés à l’exécution effective. Une échéance dépassée ne neutralise plus
le rappel, le départ, la destruction ou les prérequis de cette source.
Les autres catégories de stockage conservent leurs règles antérieures.

Le résultat différé est `failed`, avec `error.code`, `error.message` et
`result.outcome`. Les motifs comprennent `target_reactivated`,
`source_unavailable`, `destination_unavailable`, `actor_unavailable`,
`cargo_unavailable`, `storage_exclusion`, `protected_cargo` et les interruptions
existantes (`recalled`, `manny_destroyed`, `carrier_departure`, etc.).
Aucune date d’activité ni donnée interne du manifeste n’est publique.

## Réservations, nettoyage et règlement

`ProbeLootingTransferService` porte les contrôles spécifiques, la libération
anticipée et les alertes. `MannyStorageTransferService` conserve le lancement,
le plan de rotations et le règlement avec les ports SQL `kind=container`.
La référence du propriétaire et de son activité est inscrite dans les colonnes
V1 du transfert ; les noms publics sont figés dans son manifeste interne.

Les containers sont verrouillés par ID SQL croissant à la source et à la
destination. Aucun verrou sur le propriétaire ou la sonde victime ne fige
l’éligibilité. Les stocks restent protégés transactionnellement. Le débit des
ressources exige la réservation propre au transfert ; la réservation d’un autre
transfert ne peut pas le financer. Aucun crédit ne précède le débit validé.

Au constat d’une activité différente, une requête ciblée sélectionne au plus
100 transferts encore `queued` et non libérés, toutes sondes et tous pillards
de ce propriétaire confondus. Chaque transfert est relu sous verrou ;
invalidation et libération partagent la transaction. Un succès concurrent est
conservé. `reservations_released_at` empêche une seconde libération. La tâche,
son événement et son échéance restent en place ; ni retour ni alerte ici.

Les GET d’inventaire, de secteur local et de suivi ainsi que les commandes de
transfert déclenchent ce nettoyage. Pour une commande HTTP, il précède la
transaction idempotente : le refus ne l’annule pas. Les appels internes dans
une transaction de batch la rejoignent et respectent son rollback ; aucun
commit imbriqué. Le POST ne relance pas une deuxième passe de nettoyage.
Les connaissances périmées peuvent rester enregistrées : la référence d’activité
les révoque, indépendamment du nettoyage. Une nouvelle inspection n’efface jamais
l’invalidation d’un ancien transfert. Au-delà des 100 candidats, les tâches
restantes contrôlent elles-mêmes leur source à leur échéance.

Le règlement global applique une seule livraison, sans chargement intermédiaire
réel. Un réveil avant le dernier contrôle fait échouer la tâche, même en retard.
Un réveil juste après ce contrôle laisse la livraison se terminer : cette
fenêtre est explicitement acceptée. Le butin déjà livré demeure acquis.
Une source ou destination disparue n’est jamais recréée pour livrer ; seules
les réservations encore pertinentes sont libérées, les références de stock
disparu sont purgées.

Le transfert d’objets conserve UID, type, encombrement et métadonnées publiques
canoniques de fabrication/capacité. Les données d’audit privées et provenances
internes ne traversent pas le changement de propriétaire. Les noms contenant
des coordonnées sont remplacés par un libellé public, y compris dans les alertes.

## Échecs, retours et alertes

Un échec métier persiste son résultat et libère ce qui reste avant de remplacer
la tâche par `returning`. Le handler recharge la Manny pour conserver cette
suite. Le retour utilise la durée commune de trajet, plafonnée au temps écoulé,
puis le rangement ou `waiting_for_space` existants. Si le porteur est parti,
disparu ou terminal, la survivante suit le statut oublié/abandonné existant.
Une destruction ne recrée jamais la Manny ; son éventuelle cargaison théorique
ne débite la victime que si les prérequis du prélèvement sont encore remplis.

Le rappel d’un prélèvement contourne le rafraîchissement préalable d’une tâche
échue pour ne pas la livrer avant de la rappeler. Les chemins de mouvement,
combat, perte de sonde et suppression de compte réutilisent leurs interruptions
existantes. Les contrôles « container engagé » couvrent source et destination
et ignorent les transferts invalidés dont les réservations sont déjà libérées.

Au succès, la victime reçoit les noms figés de la Manny et de sa sonde, ainsi
que les ressources/quantités et objets réellement livrés. L’échec
`target_reactivated` notifie uniquement les sondes du joueur pilleur visibles
dans le secteur observable de la cible lors du constat. Une cible en transit
sans secteur observable n’a pas de destinataire local. Aucune écriture d’activité,
lecture ou libération seule ne produit cette alerte.

Les clés sont `transfer:{publicTransferId}:succeeded` et
`transfer:{publicTransferId}:target_reactivated`, avec une preuve par sonde
réceptrice. Preuve, alerte, débit/crédit, résultat, tâche et traitement de
l’événement partagent la transaction du worker. Supprimer une alerte n’autorise
pas sa recréation par rejeu. Un transfert peut être `failed` alors que son
événement a été traité normalement et poursuit le retour de la Manny.

## Livraison et limites

Version commune 153 dans le kernel, les deux OpenAPI, l’exemple de version et
les tests API. Aucune modification SQL/JSON ni migration supplémentaire à V1.
Aucun reset d’activité, déploiement, publication ou commit réalisé pour V5.

Les tests dédiés sont `ProbeLootingTransferTests.php` (moteur et MariaDB),
`ProbeLootingTransferConcurrencyTests.php` (SQLite/MariaDB) et le parcours HTTP
de `ProbeLootingStorageHttpTests.php`. Le bilan chiffré figure dans le guide
privé par lots. V6 reste responsable des reprises de conflits SQL, pertes de
bail et obligations durables de retour après erreur technique permanente ;
V7 de la WebUI, V8 de la validation et répétition de mise en service.

## Erreurs techniques et reprise (V6, API v154)

Un conflit SQL temporaire reporte l'exécution sans changer l'échéance métier.
Après une erreur permanente ou une exécution incertaine interrompue, le scheduler
conserve une obligation de nettoyage. Le suivi GET expose `technical_failure`
dans `error.code` et `result.outcome` une fois ce nettoyage validé ; le transfert
reste `queued` si SQL empêche encore ce règlement. La réponse d'acceptation 202
ne prédit pas ce résultat différé. Aucun nouveau débit/crédit n'est autorisé
pour cette livraison abandonnée. La Manny survivante revient automatiquement
et attend une place si nécessaire. Voir [la récupération durable](scheduler-sql-retries.md).

## Affichage WebUI (V7)

La page « Stockages du secteur » réutilise sa sélection, la pagination et les
formulaires Manny/destination pour les containers des sondes inspectées. Elle
envoie l’ID composite exact fourni par l’API. L’interface indique les contenus
protégés exclus et ne propose ni dépôt dans ce container ni ravitaillement
du réservoir depuis celui-ci. Un refus après réveil, nouvelle activité ou
disparition retire immédiatement le stock et la sélection affichés, avec sa
raison traduite. Le GET de suivi déjà présent dans la fiche Manny montre le
motif d’un transfert échoué ; la réponse 202 conserve son sens d’acceptation.
