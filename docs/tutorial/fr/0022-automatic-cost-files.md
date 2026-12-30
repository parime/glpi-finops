### Lire les fichiers de coûts sans les déposer à la main

GLPI peut prendre lui-même les nouveaux fichiers dans un dossier du serveur, un stockage S3 (Amazon, MinIO,
OVHcloud, Scaleway...) ou un conteneur Azure Blob. Les formats et les contrôles sont ceux de l'import manuel.

1. **Configuration > Plugins > FinOps**, onglet **Sources de coûts**, bloc **Fichiers lus automatiquement** :
   ajoutez un dossier, un stockage S3 ou un conteneur Azure. Choisissez l'entité qui recevra les coûts ; il faut
   le droit d'importer dans cette entité.
2. Cliquez sur **Tester** : GLPI dit combien de fichiers il voit et ouvre le plus petit. Rien n'est importé.
3. **Gestion > FinOps > Import**, **Lire maintenant** : la première lecture montre le résultat de chaque fichier.
4. Quand le résultat convient, activez **costfiles** dans **Configuration > Actions automatiques**. GLPI lit
   ensuite les nouveaux fichiers chaque heure.

**Quel export choisir ?** L'export d'un mois terminé. Un export refait chaque jour sous un nouveau nom peut
contenir les mêmes coûts avec des montants révisés : ils seraient comptés deux fois.

**Dossier du serveur.** Par sécurité, les dossiers permis sont écrits sur le serveur, dans
`config/local_define.php` de GLPI :

```php
define('PLUGIN_FINOPS_IMPORT_DIRS', ['/srv/finops']);
```

Sans cette ligne, seul `files/_plugins/finops/import` est permis. Le compte du serveur web a seulement besoin de
lire les fichiers. Les liens symboliques ne sont pas suivis.

**Droits à donner, et rien de plus.**

| Stockage | Droits | Documentation officielle |
|---|---|---|
| S3 | `s3:ListBucket` sur le compartiment, `s3:GetObject` sur ses fichiers | [Exemples de politiques S3](https://docs.aws.amazon.com/AmazonS3/latest/userguide/example-policies-s3.html) |
| Azure Blob | rôle **Storage Blob Data Reader** sur le conteneur | [Donner accès à un conteneur](https://learn.microsoft.com/fr-fr/azure/storage/blobs/assign-azure-role-data-access) |
| Google Cloud Storage | type S3, adresse `storage.googleapis.com`, clé HMAC d'un compte de service avec le rôle **Storage Object Viewer** (non essayé sur un vrai compte) | [Clés HMAC](https://docs.cloud.google.com/storage/docs/authentication/hmackeys) |

**Ce que dit le résultat d'un fichier :**

- **Refusé** : la raison est écrite à côté. Remplacez le fichier par une version corrigée, elle sera lue.
- **À vérifier** : le fichier a été remplacé et des lignes déjà importées ont changé. Supprimez l'ancien import
  dans le journal, puis cliquez sur **Relire**.
- **Déjà lu** : le même contenu existe sous un autre nom, rien n'est ajouté.

À savoir :

- Un fichier modifié depuis moins de deux minutes attend la lecture suivante : il est peut-être en cours de copie.
- Une lecture prend 50 nouveaux fichiers au plus ; les autres suivent à la lecture suivante.
- Un mois clos ne change jamais.
- Les fichiers `.csv` et `.csv.gz` sont lus ; Parquet ne l'est pas.
