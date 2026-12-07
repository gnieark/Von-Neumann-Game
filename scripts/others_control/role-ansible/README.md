# Rôle Ansible Others control — Debian 13

Ce répertoire réserve l'emplacement du rôle de déploiement prévu en phase 4.
Les phases 1 à 3 fournissent le paquet, le superviseur, l'installation initiale des flottes et les commandes locales ; ce répertoire n'est pas
encore un rôle exécutable et ne déploie aucun service.

Le rôle ciblera **Debian 13** et devra assurer :

- L'installation des dépendances système et du paquet dans un environnement Python isolé.
- La création du compte de service et des répertoires de configuration, d'état et de journaux.
- La configuration de Nginx et des services systemd de l'API et du superviseur.
- La fourniture des secrets par le déploiement, sans copie dans le dépôt ni affichage dans les tâches.
- Une installation et des mises à jour idempotentes, sans réinitialisation des états persistants.

Les variables seront définies dans `defaults/main.yml`, les tâches dans
`tasks/main.yml`, les redémarrages dans `handlers/main.yml` et les configurations
dans `templates/`. Les unités du superviseur et de l'API seront ajoutées lorsque
l'API HTTP sera implémentée. Le superviseur existe déjà ; son unité devra utiliser
`KillMode=control-group` et préserver le registre et la clé de chiffrement.
L'initialisation explicite ne devra jamais être rejouée sur une base existante.
Une mise à jour depuis la phase 2 devra exécuter la migration explicite des points
de reprise tactiques, avec sauvegarde et workers arrêtés, avant le redémarrage.
Les modèles auront une source unique.

Les validations devront couvrir une VM Debian 13 vierge, une seconde exécution
sans changement et une mise à jour conservant les données.
