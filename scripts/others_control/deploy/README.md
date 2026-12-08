# Déploiement Debian 13

Les unités systemd et le frontal nginx ont une source unique :
`../role-ansible/templates/others-control-api.service.j2`,
`others-control-supervisor.service.j2` et `nginx.conf.j2`.
Le rôle les rend avec les mêmes variables que les configurations TOML.
Consultez `../role-ansible/README.md` pour construire le wheel et lancer le playbook.
