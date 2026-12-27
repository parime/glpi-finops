### Added

- **Sauvegarde des données du plugin avant la désinstallation et avant chaque mise à jour, avec
  restauration** (issue #127). Composant commun du modèle de plugin
  (parime/glpi-plugin-template#41, version de #46), repris tel quel : export complet sous
  `files/_plugins/finops/backups/` avant la désinstallation (arrêtée avant toute suppression si
  l'export échoue, actions automatiques remises), copie `pre-update-<version>` avant chaque
  migration (jamais écrasée après un échec ; mise à jour non lancée si la copie échoue), version des
  données dans chaque fichier (la copie d'avant mise à jour porte la version des données et la
  version cible), commandes console `plugins:finops:backup:list`, `create`, `restore` et
  `rollback`, simulées sans `--apply`. Fichiers signés avec la clé de GLPI, hors de la racine web,
  jamais servis par une page ; clés AWS, secret Azure, clés OVHcloud et identifiants Sangfor copiés
  chiffrés. Procédure SQL documentée pour lancer le retour arrière quand le plugin ne s'active plus
  (nouvelle étape du tutoriel).
