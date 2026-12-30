### Added

- **Import planifié depuis un dossier ou un stockage objet** (issue #24) : GLPI lit lui-même les nouveaux
  fichiers de coûts d'un dossier du serveur, d'un stockage **S3** (Amazon et compatibles) ou d'un conteneur
  **Azure Blob**, avec les mêmes contrôles que l'import manuel. Réglage dans **Configuration > Plugins >
  FinOps**, onglet **Sources de coûts** ; résultats et bouton **Lire maintenant** dans **Gestion > FinOps >
  Import**.
  - Désactivé par défaut : l'action automatique **costfiles** est à activer par un administrateur.
  - Un fichier n'est lu qu'une fois ; un fichier refusé est signalé une fois, avec sa raison.
  - Un fichier remplacé dont des lignes déjà importées ont changé est mis de côté, pour ne rien compter deux
    fois.
  - Rien n'est modifié ni supprimé à la source. Les dossiers permis se règlent sur le serveur
    (`PLUGIN_FINOPS_IMPORT_DIRS`).

### Changed

- **Vues enregistrées** : liens soulignés, pastilles pour le partage et la fréquence d'envoi, et une
  explication quand la liste est vide.
