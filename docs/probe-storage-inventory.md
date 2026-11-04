# Stockages de sondes inspectées — lots V4–V5, API v153

Après inspection V3 d'une sonde dont le propriétaire est inactif, les containers
accessibles apparaissent dans `GET /api/probe/{probeId}/sector` (également via
la sonde sélectionnée). La sonde observatrice doit être immobile dans son secteur.
Une entrée comporte :

```json
{
  "id": "probe-42-container-probe-core",
  "type": "probe_storage",
  "name": "Sonde rencontrée / Sonde",
  "summary": "Stockage d’une sonde inspectée.",
  "inventoryAccessible": true,
  "targetable": false,
  "inspectable": false
}
```

Le composite conserve l'UID complet, tirets compris. Les noms peuvent changer
sans changer cet ID. La projection ne contient ni stock ni date d'activité ;
elle est ajoutée au seul parcours local, sans objet ajouté aux fichiers de
secteur, aux scans génériques/distants ou aux cibles de combat/minage/inspection.

L'inventaire utilise le GET existant :

```http
GET /api/probe/{probeId}/sector-objects/probe-42-container-probe-core/inventory?limit=100
```

Le `probeId` est celui de l'observateur. Les droits sont partagés par son joueur,
mais chaque sonde consultante doit être présente dans le secteur de la cible.
Ils exigent la référence d'activité observée à l'inspection et plus de 60 périodes
de 24 heures UTC depuis cette activité. Le réveil supprime immédiatement la
projection au prochain GET, même s'il a eu lieu sur une autre sonde du propriétaire.
Une nouvelle période d'inactivité ne restaure pas une ancienne inspection.

Les ressources retournées sont les métaux, la glace et les composés carbonés,
avec `amount`, `reservedAmount`, `availableAmount`. Les objets sont les vraies
lignes transportables de `probe_items` rattachées à ce container et à cette
sonde, avec identité, type, nom, encombrement, disponibilité et métadonnées.
Les supports de containers, Mannys et projections d'équipements installés ne
sont pas retournés ; un équipement physiquement transporté reste admissible.
La cuve et les améliorations ne sont jamais lues comme cargaison.

Les métadonnées exposées proviennent uniquement des colonnes canoniques :
`recipe`, `craftedAt`, `craftedByMannyId`, `craftedByMannyName`, `fabricator`,
`capacityBonus`, `capacityBonusUnit`. Les dates de fabrication sont des données
d'objet, distinctes de l'activité du propriétaire. Aucun `audit_metadata_json`,
`craftingRunId`, provenance interne ou attribut libre n'est publié. Les libellés
qui ressemblent à des coordonnées sont remplacés par un libellé public.

La page contient 100 objets par défaut, au plus 500. `nextCursor` est opaque,
lié au composite, à l'instance SQL du container, à `storage_version` et au dernier
objet lu. Réutiliser ce curseur pour un autre stockage est refusé ; un changement
de version produit `409 inventory_changed`. Recommencer alors la pagination.
Une création, suppression, relocalisation, réservation ou mutation de stock
invalide la version. Les écritures actives d'objets et ressources, y compris
la consommation d'un missile de sonde, font évoluer la version avec leur mutation.
Un rollback restaure contenu et version ensemble.

Le GET utilise une transaction READ COMMITTED sur MariaDB et le verrou de stock
du container source. Les droits sont relus après l'attente de ce verrou, avant
le contenu, sans verrou de joueur ou d'éligibilité de la victime. Chaque page
refait ces contrôles. Aucun contenu n'est retourné avec une erreur :

| Situation | Réponse |
| --- | --- |
| Source inconnue, jamais inspectée, propre, non locale ou disparue | `404 not_found` |
| Propriétaire redevenu actif, connaissance encore identifiable | `409 target_reactivated` |
| Activité différente puis nouvelle inactivité | `409 inspection_required` |
| Curseur d'un autre stockage ou mal formé | `400 bad_request` |
| Inventaire modifié | `409 inventory_changed` |

Les connaissances périmées restent enregistrées mais leur référence d’activité
révoque les droits. V5 couple le nettoyage conditionnel à l’invalidation/libération
d’au plus 100 transferts par passage, sans effacer leur motif ni annuler ce
nettoyage lors de la réponse de refus. Aucun GET
ou changement d'activité ne produit d'alerte de réveil.

La projection utilise une lecture de présence de l'observateur, une lecture
jointe connaissance/sondes/propriétaires/mouvements, puis les containers groupés
par blocs de 200 sondes admissibles : `2 + ceil(P/200)` requêtes, avec P le nombre
de sondes sources. Mesures sur SQLite et MariaDB : trois requêtes pour 1, 10 et
100 containers. Avec le contrôle de nettoyage V5, une page d’inventaire sans
transfert périmé utilise respectivement 22 et 21 requêtes,
droits et verrou compris, avec au plus `limit + 1` objets lus pour la pagination.
Ces budgets portent sur ce service, pas sur l'ensemble de la télémétrie du secteur.

Le contrat commun est v153 ; schéma V1 conservé, aucune migration supplémentaire.
Les GET et [transferts V5](probe-storage-transfers.md) sont disponibles.
L’ensemble demeure non déployable avant V8. La WebUI complète
et les traductions restent V7. Aucune initialisation d'activité ni publication
n'a été effectuée pendant ce lot.
