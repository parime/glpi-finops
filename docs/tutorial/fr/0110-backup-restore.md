### Sauvegarder et restaurer les données du plugin

Le plugin sauvegarde ses données avant de les modifier ou de les supprimer : une désinstallation
faite par erreur ou une mise à jour qui échoue à mi-chemin ne coûte pas les données. Composant
commun à tous nos plugins (modèle `glpi-plugin-template`).

**Ce qui est sauvegardé** : toutes les tables du plugin (structure et lignes : imports et lignes
de coût, ressources, comptes AWS, abonnements Azure, comptes OVHcloud et Sangfor, budgets, règles
de refacturation, anomalies, forfaits de temps, exports comptables...), ses réglages
(**Configuration > Plugins > FinOps**) et son droit dans chaque profil. Ne sont pas sauvegardés :
les objets de GLPI (budgets, contrats, tickets, actifs), que la désinstallation ne supprime pas ;
les réglages des actions automatiques, des notifications et des préférences d'affichage du plugin,
que la réinstallation recrée avec leurs valeurs par défaut.

**Quand** :

- **avant la désinstallation** : export complet. Si l'export échoue (disque plein, dossier non
  inscriptible), la désinstallation s'arrête avec un message, **rien n'est supprimé** et le plugin
  reste installé, avec ses actions automatiques ;
- **avant chaque mise à jour** : copie `pre-update-<version>.jsonl.gz`. Elle n'est **jamais
  écrasée** : si la mise à jour échoue puis est relancée, la copie garde l'état d'avant la première
  tentative. Si la copie échoue, la mise à jour n'est pas lancée ;
- **à la demande** : `php bin/console plugins:finops:backup:create`.

**Où** : `files/_plugins/finops/backups/` (sous le dossier des fichiers de GLPI, hors de la racine
web), dossier lisible par le seul compte du serveur web. Aucune page de GLPI ne liste ni ne
télécharge ces fichiers : tout passe par la console du serveur.

**Restaurer** (console, dans le dossier de GLPI, avec le compte du serveur web) :

```sh
php bin/console plugins:finops:backup:list                        # sauvegardes présentes
php bin/console plugins:finops:backup:restore <fichier>           # simulation : rien n'est écrit
php bin/console plugins:finops:backup:restore <fichier> --apply   # restauration
php bin/console plugins:finops:backup:rollback [--apply]          # copie d'avant la dernière mise à jour
```

La liste donne, pour chaque fichier, la **version des données** qu'il contient et, pour une copie
d'avant mise à jour, la version vers laquelle la mise à jour allait (**Avant la mise à jour vers**).

1. Après une désinstallation, **réinstaller et activer d'abord le plugin** (les commandes
   n'existent que pour un plugin activé), puis restaurer le fichier
   `uninstall-<date>-<heure>.jsonl.gz`.
2. La simulation affiche, table par table, le nombre de lignes de la sauvegarde et le nombre de
   lignes actuelles qu'elles remplaceraient. Avec `--apply`, l'état remplacé est d'abord sauvegardé
   (`pre-restore-<date>-<heure>.jsonl.gz`).
3. Des données plus anciennes que le plugin installé (ou une copie d'avant mise à jour) repassent
   le plugin **à mettre à jour** : lancer sa mise à jour (**Configuration > Plugins**) pour rejouer
   la migration, puis l'activer. Des données d'une version plus récente sont refusées.
4. Les fichiers sont signés avec la clé de chiffrement de GLPI (`config/glpicrypt.key`) : un
   fichier modifié, tronqué ou venu d'une autre instance de GLPI est refusé avant toute écriture.
   Pour restaurer sur un autre serveur, il faut la même clé.

**Si le plugin ne s'active plus après une mise à jour ratée** : GLPI ne charge les commandes que
d'un plugin activé. Pour lancer le retour arrière, remettre le plugin à l'état « activé » pour la
version de ses fichiers (version affichée dans **Configuration > Plugins**), sur une base
sauvegardée :

```sql
UPDATE glpi_plugins SET state = 1, version = '<version des fichiers>' WHERE directory = 'finops';
```

puis `php bin/console plugins:finops:backup:rollback` (simulation) et
`php bin/console plugins:finops:backup:rollback --apply`. Le plugin repasse « à mettre à jour » :
corriger la cause de l'échec, puis relancer la mise à jour.

**Secrets** : les clés AWS, le secret Azure, les clés OVHcloud et les identifiants Sangfor,
chiffrés par la clé de GLPI, restent chiffrés dans la sauvegarde ; à la restauration, ils sont
relus avec cette même clé. Une valeur dont le nom évoque un secret sans être chiffrée n'est jamais
copiée.

**Données personnelles, conservation** : une sauvegarde contient les données du plugin, dont des
noms de comptes et d'utilisateurs de GLPI (auteurs d'imports, responsables de budgets et de
forfaits). Traiter ces fichiers comme la base de GLPI : accès limité, mention dans le registre des
traitements, durée de conservation de votre politique. Le plugin ne supprime jamais une
sauvegarde : retirer à la main celles qui ne servent plus.
