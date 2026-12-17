# Rôle Ansible Others control — Debian 13

Ce rôle installe le paquet Python, Nginx et deux services indépendants :
`others-control-api` et `others-control-supervisor`. Il cible uniquement Debian 13,
avec accès SSH et élévation `sudo`. Le contrôleur utilise ansible-core 2.16 minimum.
Les dépendances Python sont téléchargées sur la VM via pip.

## Préparation

Construisez le wheel depuis la racine du dépôt :

```console
python3 -m pip wheel --no-deps --wheel-dir /tmp/others-control-dist ./scripts/others_control
```

Préparez un inventaire :

```ini
[others_control]
others-vm ansible_host=192.0.2.10 ansible_user=deploy ansible_ssh_private_key_file=/chemin/local/cle-ssh
```

Placez les paramètres dans un fichier privé (secret chiffré avec Ansible Vault) :

```yaml
others_control_wheel: /tmp/others-control-dist/von_neumann_others_control-0.5.0-py3-none-any.whl
others_control_game_url: https://jeu.example.net
others_control_server_name: others-control.example.net
others_control_api_token: CHOISISSEZ_UN_SECRET_ALEATOIRE_D_AU_MOINS_32_CARACTERES
others_control_tls_certificate: /chemin/local/fullchain.pem
others_control_tls_private_key: /chemin/local/private.key
others_control_health_cidrs: ['127.0.0.1/32', '::1/128', '192.0.2.20/32']
```

Le DNS doit pointer vers la VM et le certificat correspondre au nom choisi.
Le rôle copie un certificat fourni ; il ne crée ni compte ACME ni renouvellement
automatique. Rejouez le rôle lors du renouvellement : seul Nginx sera rechargé.
Ouvrez les ports SSH, 80 et 443 dans le réseau de la VM. Uvicorn écoute uniquement
sur `127.0.0.1:8801`. Le rôle ne modifie pas le pare-feu de l'hôte.

```console
ansible-playbook -i /chemin/inventory.ini scripts/others_control/role-ansible/playbook.example.yml --syntax-check
ansible-playbook -i /chemin/inventory.ini scripts/others_control/role-ansible/playbook.example.yml -e @/chemin/variables-privees.yml --ask-vault-pass
```

Les autres paramètres figurent dans `defaults/main.yml`. `others_control_api_emitter`
doit rester stable : il délimite les clés d'idempotence de cet émetteur.

## Données et mises à jour

Les répertoires par défaut sont `/opt/others-control/releases/<sha256-du-wheel>`,
`/etc/others-control` et `/var/lib/others-control`. Le lien `current` sélectionne
la version active. Une version est installée avant d'arrêter les anciens services ;
le lien est changé après leur arrêt. Le registre est initialisé uniquement s'il
n'existe pas. Une clé de chiffrement manquante sur un registre existant provoque
un refus : elle ne sera jamais régénérée silencieusement.

Les unités, configurations et proxy ont une seule source dans `templates/`.
Une seconde exécution avec les mêmes entrées ne réinstalle pas le wheel et ne
redémarre pas les contrôleurs. La rotation du secret entrant redémarre seulement
l'API ; les paramètres communs ou une nouvelle version arrêtent les services
concernés avant leur redémarrage. `KillMode=control-group` couvre les processus
de flottes et les états tactiques restent conservés.

Le paquet 0.5.0 nécessite l'API du jeu v158, à déployer avant le contrôleur.
Pour un registre contenant des états tactiques v1 ou v2, activez explicitement
`others_control_migrate_tactical_state: true` lors de la mise à jour : le module
convertit les états au format v3 et crée une sauvegarde SQLite dans le
répertoire d'état et refuse les commandes incertaines ou cycles incomplets.
`check-state` vérifie le format canonique avant le démarrage. Sauvegardez le
registre et, séparément, sa clé `secrets.key`.

L'ancien paramètre `others_control_migrate_phase2` est supprimé : remplacez-le dans
les variables d'inventaire. Synchronisez ce rôle dans le playbook global avant
la mise à jour. Aucun format ancien n'est accepté par le runtime.

Une interruption pendant une mutation peut laisser une flotte en `blocked` pour
réconciliation. Une mise à jour conserve ce blocage sans forcer une réémission.

## Validation sur la VM à préparer

La syntaxe du rôle, le rendu des modèles et les tests applicatifs sont vérifiables
localement. La validation réelle reste à effectuer sur une **VM Debian 13 vierge** :

1. Jouez le rôle et vérifiez `systemctl status others-control-api others-control-supervisor nginx`.
2. Vérifiez HTTPS, le refus sans authentification, puis soumission, suivi et arrêt d'une flotte de test.
3. Vérifiez `/health/ready` depuis un réseau autorisé, et son refus depuis un autre réseau.
4. Rejouez exactement le rôle : aucune modification ni redémarrage applicatif attendu.
5. Redémarrez seulement l'API pendant une défense : le PID du worker doit rester inchangé.
6. Déployez un nouveau wheel, puis vérifiez la conservation des directives, de la clé et des états.

Le mode `--check` ne remplace pas ces vérifications : une première installation
a besoin du virtualenv et du registre que ce mode ne crée pas.
