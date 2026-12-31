[🇫🇷 Français](#-français) · [🇬🇧 English](#-english)

<!-- Fichier généré par tools/build_tutorial.py à partir de docs/tutorial/ (à la publication) :
     ne pas le modifier à la main, ajouter ou modifier un fragment. -->

## 🇫🇷 Français

Ce tutoriel suit pas à pas un administrateur qui découvre FinOps : installation, réglages, puis
suivi des coûts. Toutes les données citées sont fictives.

### Étape 1 : Installer le plugin et le régler

1. Extraire l'archive dans `plugins/` (dossier `finops`), puis **Configuration > Plugins** :
   installer et activer **FinOps**.
2. Ouvrir la page du plugin (clic sur son nom dans **Configuration > Plugins**). Onglet
   **Général** : choisir la **devise par défaut** (par exemple `EUR`), utilisée quand une ligne de
   coût n'en donne pas, et la **taille maximale d'un fichier** (5 Mo par défaut). Enregistrer.
3. Onglet **Sources de coûts** : la liste des sources, avec celles déjà réglées. Un clic sur le nom
   d'un fournisseur ouvre son bloc de réglage. Pour commencer sans rien régler, un fichier CSV suffit.
4. Donner l'accès aux autres profils : **Administration > Profils > (profil) > onglet FinOps**.
   Lire suffit pour consulter les coûts ; importer, rattacher et supprimer un import sont des droits
   séparés.
5. Le plugin a une seule entrée de menu : **Gestion > FinOps**.

### Étape 2 : Importer des coûts et rattacher une ressource à un ordinateur

1. Préparer un fichier CSV (données fictives) dont la première ligne donne les noms des colonnes :

   ```csv
   date,provider,account,service,resource,cost,currency,tags
   2026-10-01,aws,123456789012,Amazon EC2,i-0demo01,12.40,USD,team=web;env=prod
   2026-10-01,ovhcloud,projet-demo,Public Cloud,b2-7-demo,3.10,EUR,
   ```

   Les colonnes `date`, `provider` et `cost` sont obligatoires ; d'autres noms sont acceptés
   (`subscription`, `amount`, `resource_id`...), y compris en français, avec ou sans accent (`jour`,
   `fournisseur`, `compte`, `montant`, `devise`...). Un nom anglais l'emporte sur un nom français.
   Si le fichier contient à la fois `Coût` et `Montant`, sans nom anglais, il est refusé et le message
   nomme les colonnes : n'en garder qu'une. Séparateur virgule, point-virgule ou tabulation.

   Un export au format **FOCUS** (FinOps Open Cost and Usage Specification 1.0 ou plus récente,
   https://focus.finops.org/focus-specification/), produit par AWS, Azure, Google Cloud ou
   Oracle, se dépose tel quel : il est reconnu à ses colonnes et l'aperçu affiche le badge
   **Format FOCUS**. Le coût importé est le coût facturé (`BilledCost`), toutes catégories de
   charge comprises (usage, achats, taxes, crédits, ajustements) ; la date est `ChargePeriodStart`,
   le compte `SubAccountId` (ou `BillingAccountId`), la ressource `ResourceId`.

   Un rapport **AWS Cost and Usage Report** (CUR historique ou CUR 2.0 d'AWS Data Exports,
   https://docs.aws.amazon.com/cur/latest/userguide/data-dictionary.html) se dépose tel quel, en
   `.csv` ou compressé en `.csv.gz` : l'aperçu affiche le badge **Format AWS CUR**. Le coût importé
   est le coût non mixé (`UnblendedCost`), tous types de ligne compris ; le fournisseur est `aws`,
   le compte `UsageAccountId`, la ressource `ResourceId`. Les étiquettes `resourceTags/user:*` du
   CUR historique sont reprises sans le préfixe `user:` (le CUR 2.0 range les étiquettes dans une
   colonne dont AWS ne documente pas la forme CSV : elles ne sont pas lues).

   Un export **Azure Cost Management** « Cost and usage details » (coût réel ou coût amorti,
   https://learn.microsoft.com/en-us/azure/cost-management-billing/automate/understand-usage-details-fields)
   se dépose tel quel, en `.csv` ou `.csv.gz` : l'aperçu affiche le badge **Export Azure**, avec
   « coût réel » ou « coût amorti » quand le fichier permet de le dire. Le coût importé est
   `CostInBillingCurrency` (avant crédits et taxes) ; le fournisseur est `azure` (ou la colonne
   `Provider`), le compte `SubscriptionId`, la ressource `ResourceId`, les étiquettes `Tags` (objet
   JSON). Pour une période, importez l'export du coût réel **ou** celui du coût amorti, pas les
   deux : les engagements (réservations, plans d'économies) seraient comptés deux fois.

   L'**export de facturation Google Cloud** vers BigQuery ne se télécharge pas directement en CSV, car il
   contient des données imbriquées. La page d'import donne la requête à lancer dans la console BigQuery
   (**Google Cloud : lancez l'une de ces requêtes**) : y mettre le nom de votre table, la lancer, puis
   **Enregistrer les résultats** en CSV et déposer ce fichier. L'aperçu affiche le badge **Google Cloud,
   export standard** (ou **détaillé**). Un nouveau fichier du même mois corrige les montants révisés
   sans créer de doublon ; l'aperçu annonce ces corrections et le bouton devient
   **Importer et corriger**. Voir aussi « Lire les coûts Google Cloud
   dans BigQuery ».
2. **Gestion > FinOps > Import** : choisir l'entité, déposer le fichier, cliquer sur **Aperçu**.
   L'aperçu compte les lignes nouvelles, déjà importées et rejetées (avec le numéro de ligne et la
   raison) ; rien n'est encore écrit.
3. Cliquer sur **Importer les nouvelles lignes**. Relancer le même fichier ne crée aucun doublon ;
   le journal en bas de page garde chaque import, que l'on peut supprimer avec ses lignes.
4. **Gestion > FinOps > Coûts** : le coût du mois en cours, puis une table par devise, les mois en
   lignes, les fournisseurs en colonnes. La carte orange compte les ressources pas encore rattachées à un actif.
5. **Gestion > FinOps > Ressources** : cliquer sur une ressource marquée « Non rattachée », choisir
   le type d'actif (ordinateur, application, matériel réseau) et l'actif, puis **Rattacher**.
   L'ordinateur reçoit un onglet **FinOps** avec ses ressources et leur coût par mois.

### Étape 3 : Lire les fichiers de coûts sans les déposer à la main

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

### Étape 4 : Voir un total quand les coûts sont en plusieurs devises

1. **Configuration > Plugins > FinOps**, champ **Devise de référence** : indiquez un code, par exemple `EUR`. Vide,
   rien n'est converti.
2. **Gestion > FinOps > Import**, bloc **Taux de change mensuels** : saisissez le taux de chaque mois, ou importez un
   fichier CSV. Il faut pouvoir importer des coûts dans l'entité racine, car les taux servent à toutes les entités.
3. **Gestion > FinOps > Coûts** affiche alors le **Total converti** à côté des montants d'origine, avec les taux
   utilisés. **Contrats et licences**, **Coût des applications** et l'onglet **Coût** d'une application aussi.

**Le sens du taux** : c'est la valeur de 1 unité de l'autre devise, dans votre devise de référence. Si 1 USD vaut
0,92 EUR et que votre référence est l'euro, saisissez `0.92`.

Exemple de fichier CSV :

```csv
month,currency,rate,reference_currency
2026-01,USD,0.92,EUR
2026-01,GBP,1.15,EUR
```

La colonne `reference_currency` est facultative : elle évite d'importer un fichier fait dans l'autre sens. Si une
ligne est fausse, rien n'est importé.

À savoir :

- Il manque un taux ? Le montant de ce mois n'est pas converti, il est signalé et le total est marqué **partiel**.
- Une fois un mois clos, ses taux ne changent plus. Rouvrez le mois pour les corriger ; un taux manquant peut
  être ajouté.
- L'export comptable, les tableaux de bord, les budgets et les vues enregistrées restent dans la devise d'origine.

### Étape 5 : Lire les coûts d'un compte OVHcloud

1. Sur l'API OVHcloud de votre région (Europe ou Canada), créer une application et une consumer key
   avec seulement des droits **GET** sur `/me`, `/me/bill/*` et `/cloud/project/*/usage/*`. Le plugin
   ne modifie jamais rien chez OVHcloud.
2. **Configuration > Plugins > FinOps**, onglet **Sources de coûts**, carte **Comptes OVHcloud** :
   **Ajouter un compte OVHcloud**, donner un nom, l'entité, la région, les trois clés et, si besoin,
   les identifiants des projets Public Cloud (32 caractères). Les clés sont chiffrées par GLPI et ne
   sont plus jamais affichées ; pour en changer une, la saisir de nouveau, un champ vide la garde.
3. **Gestion > FinOps > Import**, carte **Lire depuis OVHcloud** : cliquer sur **Lire maintenant**.
   Les factures et la consommation des projets listés arrivent dans les coûts, comme un import CSV.
   Relancer la lecture ne crée aucun doublon.
4. Si la lecture échoue (clés refusées, réseau, OVHcloud indisponible), rien n'est écrit : les coûts
   déjà lus restent, la carte affiche le motif et la date de la dernière réussite.

### Étape 6 : Lire les coûts AWS par Cost Explorer

1. Dans la console AWS IAM, créer un utilisateur réservé à GLPI, lui attacher une stratégie qui
   n'autorise que l'action `ce:GetCostAndUsage` (le modèle est affiché dans la carte), puis lui créer
   une clé d'accès. Le plugin ne modifie jamais rien chez AWS. Avec le compte de gestion d'une
   organisation AWS, les coûts de tous les comptes membres sont lus.
2. **Configuration > Plugins > FinOps**, onglet **Sources de coûts**, carte **Comptes AWS (Cost
   Explorer)** : **Ajouter un compte AWS**, donner un nom, l'entité, l'identifiant de clé d'accès, la
   clé d'accès secrète, le nombre de mois lus et le nombre d'appels payants permis par lecture. Les
   clés sont chiffrées par GLPI et ne sont plus jamais affichées ; un champ vide garde la clé.
   **Tester la connexion** vérifie la clé et son droit en un seul appel.
3. **Gestion > FinOps > Import**, carte **Lire depuis AWS Cost Explorer** : cliquer sur **Lire
   maintenant**. Les coûts quotidiens non mixés par compte AWS et par service arrivent dans les
   coûts du fournisseur `aws`, comme le fichier CUR. Seuls les jours qu'AWS donne définitifs sont
   importés ; la lecture suivante ne redemande que les jours pas encore lus.
4. Chaque appel à Cost Explorer est facturé 0,01 USD par AWS, page de résultats comprise : le
   message de lecture donne le nombre d'appels faits. Un mois déjà importé d'un fichier CUR pour le
   même compte AWS est écarté, pour ne pas compter deux fois les mêmes coûts.
5. Facultatif : cocher **Lu par la tâche planifiée**, puis activer la tâche `awscostexplorer` dans
   **Configuration > Actions automatiques** (désactivée à l'installation). Elle n'appelle AWS que
   lorsqu'un nouveau mois peut être définitif.

### Étape 7 : Lire les coûts Azure par l'API Cost Management

1. Dans le centre d'administration Microsoft Entra, **Inscriptions d'applications** : inscrire une
   application réservée à GLPI, puis lui créer un secret client (**Certificats et secrets**, colonne
   **Valeur**, affichée une seule fois). Noter la date d'expiration du secret.
2. Dans le portail Azure, sur l'abonnement : **Contrôle d'accès (IAM) > Ajouter une attribution de
   rôle**, rôle **Cost Management Reader**, attribué à cette application. Ce rôle permet seulement de
   lire les coûts : le plugin ne modifie jamais rien dans Azure. L'API Cost Details couvre les
   abonnements Enterprise Agreement et Microsoft Customer Agreement ; pour les autres, importer le
   fichier d'export.
3. **Configuration > Plugins > FinOps**, onglet **Sources de coûts**, carte **Abonnements Azure (API
   Cost Management)** : **Ajouter un abonnement Azure**, donner un nom, l'entité, l'ID d'abonnement,
   l'ID de l'annuaire (locataire), l'ID d'application (client), le secret, le coût lu (réel ou
   amorti, le même que pour les fichiers d'export), le nombre de mois et le nombre d'appels permis
   par lecture. Le secret est chiffré par GLPI et n'est plus jamais affiché ; un champ vide le garde.
   **Tester la connexion** vérifie le principal de service et son rôle.
4. **Gestion > FinOps > Import**, carte **Lire depuis Azure Cost Management** : cliquer sur **Lire
   maintenant**. Azure prépare un rapport par mois terminé (souvent en une minute environ) ; s'il
   n'est pas encore prêt, le message indique quand cliquer de nouveau, et le rapport est alors
   récupéré sans être redemandé. Les lignes arrivent avec les mêmes colonnes que le fichier d'export
   Azure.
5. Un mois est lu une fois terminé depuis 5 jours, puis n'est plus jamais redemandé. Un mois déjà
   importé d'un fichier d'export pour le même abonnement est écarté, pour ne pas compter deux fois
   les mêmes coûts.
6. Facultatif : cocher **Lu par la tâche planifiée**, puis activer la tâche `azurecostdetails` dans
   **Configuration > Actions automatiques** (désactivée à l'installation). Elle n'appelle Azure que
   pour un mois terminé pas encore lu, ou pour suivre un rapport en préparation.

### Étape 8 : Lire les coûts Google Cloud dans BigQuery

1. Dans la console Google Cloud, **Facturation > Exportation Billing** : activer l'export **standard**
   (coûts par projet et par service) ou **détaillé** (coût de chaque ressource) vers un jeu de données
   BigQuery (https://docs.cloud.google.com/billing/docs/how-to/export-data-bigquery-setup). Les premières
   données peuvent mettre plusieurs heures à arriver ; les mois antérieurs ne sont pas tous repris.
2. Créer un **compte de service** réservé à GLPI, avec deux rôles seulement : **Lecteur de données
   BigQuery** (BigQuery Data Viewer) sur ce jeu de données, et **Utilisateur de tâche BigQuery** (BigQuery
   Job User) sur le projet qui lance les requêtes. Lui créer une clé au format **JSON**.
3. **Configuration > Plugins > FinOps**, onglet **Sources de coûts**, carte **Connexions Google Cloud
   (BigQuery)** : **Ajouter une connexion Google Cloud**, donner un nom, l'entité, le nom complet de la
   table (`projet.jeu.gcp_billing_export_v1_...`), le nombre de mois et le plafond de volume, puis coller
   tout le contenu du fichier JSON. La clé est chiffrée par GLPI et n'est plus jamais affichée ; un champ
   vide la garde. **Tester la connexion** vérifie la clé et les droits, sans rien importer. Supprimer
   ensuite le fichier JSON de votre poste.
4. **Gestion > FinOps > Import**, carte **Lire depuis Google Cloud** : cliquer sur **Estimer**. Google
   facture une requête au volume lu (https://cloud.google.com/bigquery/pricing) ; l'estimation est
   gratuite et affiche ce volume. Cliquer ensuite sur **Lire maintenant**. Une lecture qui dépasserait le
   plafond (10 Gio au départ) est refusée avant d'être lancée, et n'est pas facturée.
5. Les coûts arrivent par jour, projet et service. Les crédits et remises sont des lignes négatives à
   part ; les taxes, ajustements et arrondis sont importés aussi, pour retrouver le total de la facture.
   Les étiquettes Google sont reprises, avec `gcp:credit_type`, `gcp:cost_type` ou
   `gcp:adjustment_type` pour ces lignes particulières.
6. À savoir : le mois d'une ligne est celui de sa **facture**, qui peut différer du jour d'usage (un usage
   de la fin août peut être facturé en septembre). Les tableaux par mois et l'export comptable suivent la
   facture ; les budgets, les anomalies et les prévisions suivent le jour d'usage, à l'heure du Pacifique
   comme chez Google.
7. Google peut ajouter des lignes tardives après coup : relancer la lecture corrige les montants
   déjà importés, sans doublon. Un mois clos ne change jamais. Un mois déjà importé d'une autre source
   pour le même projet (fichier FOCUS, autre type d'export) est écarté, pour ne pas compter deux fois les
   mêmes coûts.

### Étape 9 : Lire les coûts d'IA générative (OpenAI, Anthropic)

1. Dans la console du fournisseur, un propriétaire de l'organisation crée une **clé
   d'administration** (Admin keys chez OpenAI, Admin API keys chez Anthropic). Une clé d'API ordinaire ne
   donne pas accès aux coûts. Le plugin n'appelle que l'API de coûts : il ne change rien et ne lit
   aucune requête ni réponse d'IA.
2. **Configuration > Plugins > FinOps**, onglet **Sources de coûts**, carte **Comptes d'IA
   générative** : ajouter un compte, avec un nom, l'entité, le fournisseur, la clé et le nombre de mois
   lus. La clé est chiffrée par GLPI et n'est plus jamais affichée ; un champ vide la garde.
3. **Gestion > FinOps > Import**, carte **Lire depuis un fournisseur d'IA générative** : cliquer sur
   **Lire maintenant**. Les jours terminés (heure UTC) arrivent avec le projet ou l'espace de travail en
   compte, le modèle en service et la clé d'API en ressource.
4. **Gestion > FinOps > Ressources** : rattacher chaque clé d'API ou projet à une application de GLPI.
   Dans **Répartition**, une règle sur le compte (projet) ou sur l'étiquette `api_key_id` donne le
   centre de coût. Budgets, anomalies et prévisions fonctionnent comme pour le cloud.
5. À savoir : les fournisseurs donnent des identifiants, pas les noms. Certains coûts n'ont pas de clé
   d'API (usage dans la console) et restent rattachés à leur projet. Un montant révisé par le
   fournisseur est corrigé à la lecture suivante, sauf dans un mois clos. Pour un autre fournisseur,
   importer ses coûts au format FOCUS ou CSV.

### Étape 10 : Lire la consommation Scaleway

1. Dans la console Scaleway, créer une **application IAM** avec une politique qui ne contient que le
   droit `BillingReadOnly`, au niveau de l'organisation, puis une **clé d'API** pour cette application.
   Noter la clé secrète et l'identifiant de l'organisation.
2. **Configuration > Plugins > FinOps**, onglet **Sources de coûts**, carte **Comptes Scaleway** :
   ajouter un compte, avec un nom, l'entité, l'identifiant de l'organisation, la clé secrète et le nombre
   de mois lus. **Tester la connexion** vérifie la clé sans rien importer. La clé est chiffrée par GLPI
   et n'est plus jamais affichée ; un champ vide la garde. Changer d'organisation demande de la ressaisir.
3. **Gestion > FinOps > Import**, carte **Lire depuis Scaleway** : cliquer sur **Lire maintenant**. Le
   projet arrive en compte et en ressource, la catégorie de produit en service.
4. **Gestion > FinOps > Ressources** : rattacher chaque projet à une application de GLPI. Dans
   **Répartition**, une règle sur le compte (projet) donne le centre de coût.
5. À savoir : Scaleway donne un total par mois, sans détail par jour. Le mois en cours est corrigé à
   chaque lecture ; un mois clos ne change jamais. Les remises (données en un seul total) et les taxes ne
   sont pas importées : la facture peut différer. Ces cumuls sont écartés de la détection d'anomalies.

### Étape 11 : Lire une plateforme Sangfor HCI (SCP)

1. Sur Sangfor SCP (6.3.0 ou plus, la console qui voit tous les nœuds), créer un compte
   d'opérateur avec seulement la **lecture** des machines virtuelles et des hôtes. Le plugin ne
   démarre, n'arrête et ne modifie jamais rien. aSV seul, sans SCP, n'est pas encore lu.
2. **Configuration > Plugins > FinOps**, onglet **Sources de coûts**, carte **Plateformes Sangfor
   SCP** : **Ajouter une plateforme Sangfor SCP**, donner un nom, l'entité, l'adresse
   (`https://scp.example.org`, sans chemin), l'identifiant et le mot de passe (chiffrés par GLPI,
   plus jamais affichés). Laisser **Accepter un certificat auto-signé** décoché, sauf si SCP garde
   son certificat d'usine : installer l'autorité du certificat sur le serveur GLPI est plus sûr.
3. Remplir la **grille de prix** (par mois : un vCPU, 1 Go de mémoire, 1 Go de disque) pour
   obtenir un coût, ou laisser 0 pour un simple inventaire. vCPU et mémoire ne comptent que si la
   VM n'est pas éteinte ; le disque compte toujours.
4. **Gestion > FinOps > Import**, carte **Lire depuis Sangfor SCP** : **Lire maintenant**. La page
   d'inventaire s'ouvre : nœuds, VM, allocations et coût du mois. Relire ne crée aucun doublon ;
   le coût d'un mois est fixé par sa première lecture.
5. Dans la colonne **Actif dans GLPI**, vérifier l'ordinateur proposé (même UUID ou même nom) et
   cliquer sur **Rattacher**. Sans proposition, **Choisir un actif** ouvre la page des ressources.
6. Si la lecture échoue (connexion refusée, certificat, réseau), rien n'est écrit : l'inventaire et
   les coûts déjà lus restent, la carte affiche le motif et la date de la dernière réussite.

### Étape 12 : Chiffrer la virtualisation sur site (Proxmox VE, Hyper-V, VMware vSphere)

Le plugin lit les machines virtuelles et leurs allocations (vCPU, mémoire, disque), puis calcule leur
coût d'après vos prix. Il ne démarre, n'arrête et ne modifie jamais rien.

1. **Configuration > Plugins > FinOps**, onglet **Sources de coûts**, carte **Virtualisation sur site** :
   ajouter une plateforme, avec un nom, une entité et une **grille de prix par mois** (un vCPU, 1 Go de
   mémoire, 1 Go de disque). Un champ vide est un prix absent : les machines qui en ont besoin sont
   signalées et n'ont pas de coût. Écrire 0 pour ce qui est gratuit.
   - **Proxmox VE** : un jeton d'API avec le rôle **PVEAuditor** (les commandes `pveum` sont à l'écran).
     Machines virtuelles et conteneurs LXC sont lus, pas les modèles.
   - **VMware vSphere** (vCenter 7.0 ou plus) : un compte avec le rôle prédéfini **Lecture seule**. L'API
     de vCenter ne dit pas quelles machines sont des modèles : si l'inventaire en montre, retirer au
     compte le droit de les lire, ou importer le fichier CSV de la commande PowerCLI, qui les écarte.
   - **Hyper-V** : aucun compte. Un fichier CSV est importé (étape 3).
2. Cliquer sur **Tester la connexion**. L'identifiant et le secret sont chiffrés par GLPI et jamais
   réaffichés ; changer d'adresse oblige à les saisir de nouveau. Laisser **Accepter un certificat
   auto-signé** décoché si possible : installer l'autorité du certificat sur le serveur GLPI est plus sûr.
3. **Gestion > FinOps > Import**, carte **Lire la virtualisation sur site** :
   - **Lire maintenant** pour Proxmox VE et vSphere ;
   - pour Hyper-V, ouvrir **Commande PowerShell qui produit le fichier CSV**, la lancer sur chaque hôte
     en administrateur, puis choisir le fichier et **Importer le fichier**. Le coût est celui du jour où
     la commande a été lancée. La mémoire comptée est la mémoire de démarrage.
4. Pour un coût **chaque jour**, cocher **La lire chaque jour** et activer l'action automatique
   `virtplatforms` (**Configuration > Actions automatiques**, désactivée au départ). Pour un fichier CSV,
   planifier la commande et importer un fichier par jour.
5. Dans l'inventaire, vérifier les machines **sans coût** et les **jours sans coût**, puis rattacher
   chaque machine à l'ordinateur proposé (même UUID, sinon même nom).
6. Au besoin, donner des **prix par hôte ou par cluster** (carte de l'étape 1) : l'hôte passe en premier,
   puis le cluster, puis la plateforme.

**Règles de calcul**

- Coût d'un jour = allocations x prix par mois / nombre de jours du mois. Une ligne par machine et par jour lu.
- Une machine éteinte, enregistrée ou suspendue au moment de la lecture ne coûte que son disque.
- Un jour sans lecture n'a pas de coût : il est annoncé, jamais estimé.
- Relire le même jour corrige les montants sans doublon ; un mois clos ne change pas.

**Ne pas compter deux fois** : le prix d'achat des hôtes n'est pas ajouté par le plugin, leur
amortissement est donc à mettre dans vos prix. Laisser de côté les contrats de support et les licences
déjà comptés dans **Contrats et licences**. Si un cluster Kubernetes lu par OpenCost tourne sur ces
machines, garder pour lui le choix « seulement les répartir ».

### Étape 13 : Lire la consommation OUTSCALE

1. Chez OUTSCALE, créer un **utilisateur EIM** dont la politique n'autorise que l'action
   `api:ReadConsumptionAccount`, puis une **clé d'accès** pour cet utilisateur
   ([guide d'OUTSCALE](https://docs.outscale.com/en/userguide/Tutorial-Getting-Your-Consumption-Using-an-EIM-User.html)).
   Noter l'identifiant de la clé, la clé secrète et la région du compte.
2. **Configuration > Plugins > FinOps**, onglet **Sources de coûts**, carte **Comptes OUTSCALE** : ajouter
   un compte, avec un nom, l'entité, la région, les deux clés et le nombre de mois lus. Pour un compte
   payeur, **Lire aussi les comptes liés** ajoute leur consommation. **Tester la connexion** vérifie la clé
   sans rien importer. Les clés sont chiffrées par GLPI et ne sont plus jamais affichées ; des champs vides
   les gardent. Changer de région demande de les ressaisir.
3. **Gestion > FinOps > Import**, carte **Lire depuis OUTSCALE** : cliquer sur **Lire maintenant**. Le numéro
   de compte OUTSCALE arrive en compte, le service (`TinaOS-FCU`, `TinaOS-OSU`...) en service, et la machine
   ou le volume en ressource.
4. **Gestion > FinOps > Ressources** : rattacher chaque ressource à son matériel ou à son application.
5. À savoir : la lecture s'arrête à hier et donne un total par mois et par ressource, sans détail par jour ;
   ces cumuls sont écartés de la détection d'anomalies. Le mois en cours est corrigé à chaque lecture ; un
   mois clos ne change jamais. Si OUTSCALE n'a pas encore calculé les derniers jours, la lecture s'arrête au
   dernier jour disponible et l'indique.
6. Prix : seuls les prix et la devise donnés par OUTSCALE sont repris. Une ligne sans prix est comptée et
   écartée, jamais estimée ; sans devise, rien n'est importé. OUTSCALE donne ces montants à titre
   d'information : seule la facture fait foi. Pour un montant manquant, importer les chiffres de la facture
   avec le format **CSV générique**.
7. Cette source suit la documentation officielle d'OUTSCALE ; elle n'a **pas encore été essayée avec un vrai
   compte**. Comparer le premier mois lu à la facture, et signaler tout écart sur GitHub.

### Étape 14 : Répartir le coût d'un cluster Kubernetes (OpenCost)

[OpenCost](https://opencost.io) est un outil gratuit installé dans le cluster. Il calcule ce que
coûtent chaque namespace et chaque charge de travail. Le plugin lit seulement son
[API `/allocation`](https://opencost.io/docs/integrations/api) ; il n'écrit jamais dans le cluster.

1. Publier l'API d'OpenCost (port 9003) en **https**, derrière un ingress ou un proxy inverse, car
   OpenCost n'a ni HTTPS ni mot de passe. Limiter l'accès au serveur GLPI ou demander un jeton
   « Bearer » dans le proxy.
2. **Configuration > Plugins > FinOps**, onglet **Sources de coûts**, carte **Clusters Kubernetes
   (OpenCost)** : **Ajouter un cluster Kubernetes**. Donner un nom, l'entité qui reçoit déjà le coût
   des nœuds, l'adresse, le jeton si besoin, et la **devise d'OpenCost** (celle de ses réglages de
   prix : OpenCost ne l'envoie pas).
3. Répondre à **Comment ce cluster est-il facturé ?** pour ne jamais compter deux fois le même coût :
   - **Ses nœuds sont déjà dans les coûts importés** (choix par défaut) : le coût des nœuds, venu
     d'AWS, d'Azure, d'OVHcloud, de Sangfor ou d'un fichier, est réparti entre les namespaces. Aucun
     total ne change. Choisir dans **Coûts qui paient les nœuds** le fournisseur, le compte, le service
     ou l'étiquette (`clé=valeur`) à répartir. Sans ce choix, seule l'estimation est affichée.
   - **Il n'est facturé nulle part ailleurs** (serveurs à vous, par exemple) : ses coûts sont ajoutés
     aux totaux, une fois chaque mois terminé.
4. **Gestion > FinOps > Import**, carte **Lire depuis OpenCost (Kubernetes)** : **Lire maintenant**.
   Seuls les jours terminés (heure UTC) sont lus, une seule fois chacun : relire ne crée aucun doublon.
5. La page du cluster montre, par namespace et par charge de travail, le coût selon OpenCost et la part
   du coût facturé. La **capacité inutilisée** (payée, mais utilisée par aucune charge de travail) est
   une ligne à part ; un réglage permet de la partager entre les namespaces.
6. Colonne **Application dans GLPI** : une application du même nom que le namespace est proposée (le
   plugin Inventaire Docker en crée une par namespace). Cliquer sur **Rattacher**. L'onglet FinOps de
   l'application montre alors sa part du cluster.
7. **Gestion > FinOps > Répartition** : l'axe **Étiquette** avec la clé `namespace` montre le coût des
   nœuds réparti entre les namespaces.

Prometheus ne garde que 15 jours par défaut. Pour ne perdre aucun jour, cocher **Lecture planifiée**
et activer l'action automatique **opencostallocation** (Configuration > Actions automatiques).

Bon à savoir :

- Une lecture en échec garde les jours déjà lus ; la suivante reprend à cet endroit.
- Changer de réponse à l'étape 3 recalcule les mois non clos. Un mois clos ne change plus.
- Supprimer un cluster garde les lignes de coût déjà ajoutées aux totaux. Avant de l'ajouter de
  nouveau, supprimer ses imports dans **Gestion > FinOps > Import**, sinon ses coûts compteraient deux
  fois.

### Étape 15 : Connaître le coût des services conteneurisés

Il faut le plugin **Inventaire Docker** (0.33.0 ou plus), actif, et un profil qui peut lire ses services. FinOps lit ses
tables sans rien y écrire et n'ouvre aucune connexion à Portainer, Kubernetes ou Proxmox.

1. Dans l'Inventaire Docker, importer les services. Chaque hôte est rattaché à l'ordinateur de GLPI du même nom. Pour
   valoriser le surdimensionnement, cocher **Mesurer la consommation** sur la connexion.
2. Dans FinOps, onglet **Ressources**, rattacher la ressource facturée de chaque hôte à cet ordinateur.
3. **Gestion > FinOps > Coûts**, bouton **Services conteneurisés** : choisir un mois terminé. La page donne le coût de
   chaque service, la part surdimensionnée, puis les hôtes et ce qui n'y est pas réservé.
4. Lire **Services sans coût connu** : la raison dit quoi corriger (hôte sans coût, taille inconnue, aucune
   réservation...).

**Règles de calcul**

- Part d'un service = réservations de processeur et de mémoire x instances en cours / taille de l'hôte. Sans
  réservation, sa limite est utilisée, comme dans l'Inventaire Docker.
- Taille de l'hôte : celle facturée pour une machine sur site, sinon les processeurs (cœurs) et la mémoire de
  l'ordinateur dans GLPI.
- Machine sur site : processeur, mémoire et disque sont séparés d'après les prix actuels ; le disque n'est pas réparti.
  Autre hôte, ou prix absent : moitié processeur, moitié mémoire.
- Si les réservations dépassent la taille de l'hôte, son coût est réparti en proportion, jamais dépassé.
- Un hôte lu par plusieurs connexions n'est réparti qu'une fois.

Exemple : un hôte de 4 cœurs et 16 Go coûte 120 € par mois. Un service qui réserve 1 cœur et 2 Go y coûte
60 x 1/4 + 60 x 2/16 = 22,50 €.

**À savoir** : ce coût est déjà dans les coûts importés, il ne s'ajoute à aucun total. Les réservations du dernier
inventaire s'appliquent au mois choisi. Réduire une réservation ne baisse la facture que si l'hôte est réduit ensuite.
Un conteneur LXC de Proxmox VE est une machine avec son propre coût : il n'est pas listé ici.

### Étape 16 : Lire l'empreinte carbone à côté des coûts

Désactivée par défaut. FinOps affiche les émissions en kg CO2e : les **chiffres des fournisseurs**, importés d'un
fichier, et, si vous le voulez, une **estimation** pour le reste. Les deux ne sont jamais additionnés.

1. **Configuration > Plugins > FinOps**, onglet **Général**, carte **Empreinte carbone** : cocher **Afficher l'empreinte
   carbone**. Pour estimer les coûts sans chiffre du fournisseur, choisir un **jeu de facteurs**. Enregistrer.
2. Produire le fichier du fournisseur :
   - **AWS** : console Billing and Cost Management > **Data Exports**, export standard de la table **Carbon emissions**,
     toutes les colonnes, format CSV
     ([documentation](https://docs.aws.amazon.com/cur/latest/userguide/carbon-emissions-columns.html)).
   - **Azure** : rapport **ItemDetailsReport**, catégorie **Resource**, scopes 1, 2 et 3, d'un seul mois, avec l'API ou
     le script de Microsoft
     ([documentation](https://learn.microsoft.com/en-us/azure/carbon-optimization/tutorial-export-python)). Le CSV du
     portail n'est pas lu.
   - **Google Cloud** : export de **Carbon Footprint** vers BigQuery, puis la table en JSON (une ligne par objet) ou le
     résultat de la requête publiée par Google
     ([documentation](https://docs.cloud.google.com/carbon-footprint/docs/export)).
3. **Gestion > FinOps > Import**, bouton **Importer un fichier d'émissions** : choisir l'entité qui porte les coûts,
   déposer le fichier, vérifier l'aperçu, confirmer. Pour Azure, donner aussi le mois et confirmer les scopes : le
   rapport ne les dit pas.
4. **Gestion > FinOps > Coûts**, bouton **Carbone** : choisir le détail (mois, fournisseur, service, région,
   application) et la période. Lire d'abord la part des **coûts sans donnée carbone**.

**Comment lire les chiffres**

| Colonne | D'où elle vient |
|---|---|
| Chiffre du fournisseur | calculé par AWS, Azure ou Google Cloud, scopes 1, 2 et 3 du fournisseur (votre scope 3) |
| Estimation | montant dépensé x facteur : un ordre de grandeur, pas une mesure |
| Coût sans donnée carbone | ni l'un ni l'autre ; la raison est donnée sous le tableau |

- **Fondée sur le marché** tient compte des contrats d'électricité du fournisseur, **fondée sur le lieu** utilise
  l'électricité moyenne de l'endroit. Ce sont deux vues des mêmes émissions : ne pas les additionner.
- Un compte présent dans le fichier du fournisseur n'est jamais estimé.
- Par application, le chiffre propre à la ressource est utilisé (Azure). AWS et Google Cloud n'en donnent pas : le total
  du compte est réparti selon le coût et devient une estimation.
- Les machines sur site ne sont pas estimées avec le jeu fourni. Pour les ordinateurs, les moniteurs et le réseau, voir
  le plugin Carbon de GLPI.

**Jeux de facteurs.** Le jeu fourni est une moyenne des États-Unis pour l'hébergement (EPA, version 1.3.0, domaine
public) : 0,093 kg CO2e par dollar de 2022. Il ne connaît ni la région ni le service. Un coût en euros demande le taux du
dollar pour ce mois (étape 4). Exemple : 300 € à 1 USD = 0,90 € font 333,33 USD, soit
31 kg CO2e. Pour un facteur plus proche de votre cas, ajoutez votre jeu dans la même carte, avec sa source et sa licence.

**À savoir** : les fournisseurs publient leurs chiffres avec plusieurs semaines de retard et les corrigent. Importer de
nouveau le fichier corrige les mois ouverts ; un mois clos doit être rouvert.

### Étape 17 : Vérifier l'étiquetage obligatoire et les propriétaires

1. **Configuration > Plugins > FinOps**, onglet **Général** : saisir les **étiquettes obligatoires**
   séparées par des virgules (par défaut `owner, cost-center, env`) et l'**étiquette du
   propriétaire** (par défaut `owner`), puis **Sauvegarder**. Un champ vide désactive le contrôle.
2. Importer un fichier de coûts dont la colonne `tags` porte ces étiquettes (données fictives) :

   ```csv
   date,provider,account,service,resource,cost,currency,tags
   2026-10-01,aws,123456789012,Amazon EC2,i-0demo01,12.40,USD,owner=a.martin;cost-center=CC42;env=prod
   2026-10-01,aws,123456789012,Amazon S3,bucket-demo,1.10,USD,env=dev
   ```

3. **Gestion > FinOps > Ressources** : la carte **Étiquettes obligatoires** donne le taux de
   conformité, puis le détail par fournisseur et par compte. Le propriétaire apparaît en vert quand
   sa valeur est l'identifiant de connexion ou le courriel d'un utilisateur de GLPI, en orange
   sinon, en rouge quand l'étiquette manque.
4. Activer **Étiquetage à corriger seulement** pour lister les ressources à reprendre. Les étiquettes
   se corrigent chez le fournisseur : elles sont relues au prochain import.

### Étape 18 : Valider les rattachements proposés aux actifs de GLPI

1. **Configuration > Plugins > FinOps**, onglet **Général** : le champ **Règles de correspondance
   des actifs** donne l'ordre des règles (par défaut
   `instance_id, vm_uuid, serial, name, glpi_id_tag`). Retirer une règle la désactive ; un champ vide
   coupe les propositions.
2. Créer dans GLPI un ordinateur de test dont le **numéro de série** est `SN-DEMO-01`, puis importer
   un fichier de coûts (données fictives) :

   ```csv
   date,provider,account,service,resource,cost,currency,tags
   2026-10-01,ovhcloud,projet-demo,Public Cloud,SN-DEMO-01,3.10,EUR,
   2026-10-01,aws,123456789012,Amazon EC2,i-0demo02,12.40,USD,glpi_id=Computer:12
   ```

3. **Gestion > FinOps > Ressources** : les ressources non rattachées affichent **Proposé :** et
   l'actif trouvé, avec la règle (**Trouvé par : Numéro de série**). « Plusieurs actifs
   correspondent » signale une règle ambiguë : rattacher cette ressource à la main.
4. Cocher les propositions justes (la case de l'en-tête les coche toutes), puis
   **Rattacher les ressources cochées aux actifs proposés**. Une seule ressource : ouvrir sa fiche,
   vérifier l'actif avec **Ouvrir l'actif proposé**, puis **Confirmer la proposition**.
5. La carte **Ressources non rattachées** de la page Coûts donne ce qui reste à traiter.

### Étape 19 : Ajouter au parc les machines facturées qui en sont absentes

1. **Gestion > FinOps > Ressources**, bouton **Machines absentes de GLPI**. La page liste les machines
   virtuelles vues dans les coûts des 45 derniers jours, sans actif rattaché et sans actif ressemblant.
   Si un actif leur ressemble, elles restent à rattacher depuis la page Ressources.
2. Une machine est reconnue par le format d'identifiant de son fournisseur : AWS EC2, Azure, Google Cloud,
   OVHcloud, OUTSCALE, Sangfor, Proxmox VE, Hyper-V et vSphere. Une lecture qui ne donne que des coûts par service
   (AWS Cost Explorer) ou par projet (Scaleway) ne nomme aucune machine : importer l'export détaillé (CUR
   pour AWS).
3. Cocher les machines à ajouter, choisir leur statut et leur type, puis **Créer les ordinateurs cochés**.
   Chaque ordinateur est créé dans l'entité de sa ressource et rattaché à ses coûts (onglet **FinOps** de
   sa fiche). Il faut le droit de modification du plugin et le droit de créer un ordinateur.
4. Si l'agent GLPI inventorie plus tard la même machine, ce sont les règles d'import de GLPI qui décident
   de compléter cet ordinateur ou d'en créer un autre.

### Étape 20 : Suivre un budget et être prévenu avant le dépassement

1. **Configuration > Plugins > FinOps**, onglet **Général** : les champs **Seuil d'alerte par défaut**
   (80 %) et **Seuil de dépassement par défaut** (100 %) sont proposés à chaque nouveau budget ;
   **Étiquette du centre de coût** (`cost-center`) sert aux budgets par centre de coût.
2. Importer un fichier de coûts (données fictives) daté du mois en cours, par exemple dix jours à
   10 EUR :

   ```csv
   date,provider,account,service,resource,cost,currency,tags
   2026-11-01,ovhcloud,projet-demo,Public Cloud,vm-web-01,10,EUR,cost-center=MKT;env=prod
   2026-11-02,ovhcloud,projet-demo,Public Cloud,vm-web-01,10,EUR,cost-center=MKT;env=prod
   ```

3. **Gestion > FinOps > Budgets**, **Nouveau budget** : nom, montant et devise, **Période** (mensuel,
   trimestriel, annuel) et **Portée** (toute l'entité, un fournisseur, un compte, un centre de coût ou
   une étiquette `clé=valeur`). La **Valeur de la portée** (`ovhcloud`, `projet-demo`, `MKT` ou
   `env=prod`) se choisit parmi celles des coûts importés ; une autre peut être écrite.
   Le bloc **Autres réglages** contient l'entité, les seuils, le **Responsable du budget**, qui reçoit
   les alertes, et un **Budget GLPI** facultatif, qui relie ce suivi à l'enveloppe de Gestion > Budgets, qui gagne un onglet FinOps.
4. La liste donne, pour la période en cours, le **consommé**, la **projection** de fin de période (le
   rythme journalier observé étendu à toute la période) et le **statut** : dans le budget, en
   risque (projection au-dessus du budget), seuil d'alerte atteint, dépassé. Les cartes **Budgets
   dépassés** et **Budgets en risque** filtrent la liste ; la page Coûts les reprend.
5. Les alertes partent par les notifications GLPI : **Configuration > Notifications**, modèle
   « FinOps - Budget alert » et trois notifications (seuil atteint, dépassé, projection au-dessus),
   cibles **Administrateur** et **Responsable du budget**. La tâche automatique **budgetalerts**
   (Configuration > Actions automatiques) vérifie chaque jour ; **Vérifier maintenant** fait de même
   tout de suite. Une alerte n'est envoyée qu'une fois par budget, par période et par niveau ;
   l'**Historique des alertes** de la fiche du budget les garde.
6. Pour traiter un dépassement, ouvrir la fiche du budget : le bouton **Créer un ticket** (budget
   dépassé, au seuil d'alerte ou en risque) ou celui d'une ligne de l'**Historique des alertes** crée
   un ticket prérempli (période, montant, consommé, projection, lien vers le budget) et l'ouvre pour
   le compléter. Rien n'est créé sans ce clic. La section **Tickets de ce budget** les liste et le
   ticket reçoit un onglet **FinOps** qui ramène au budget. Un ticket encore ouvert pour la même
   période est réutilisé au lieu d'en créer un second.

### Étape 21 : Suivre les commandes et ce qui reste vraiment sur un budget

Les données de cet exemple sont fictives. Il faut un fournisseur (Gestion > Fournisseurs) et un budget de
Gestion > Budgets avec un montant et des dates, par exemple « Informatique » à 10 000 EUR pour l'année.

1. **Configuration > Plugins > FinOps**, onglet **Achats** : activer **Utiliser les
   commandes**, choisir les **Montants comparés aux budgets** (hors taxes ou toutes taxes comprises, comme pour vos budgets) et
   enregistrer.
2. **Gestion > FinOps > Budgets**, bouton **Commandes**, puis **Nouvelle commande** : ce qui est commandé,
   le numéro du bon de commande, le fournisseur et le **Budget imputé**. **Créer le brouillon**.
3. Sous **Lignes de commande**, ajouter « Portable 14 pouces », type de matériel **Ordinateur**, quantité 5,
   prix unitaire 1000, taxe 20, puis **Ajouter la ligne**. L'encadré **Budget** annonce ce qui restera une
   fois la commande approuvée. Le devis se joint dans l'onglet **Documents**.
4. Facultatif : **Créer la demande d'achat (ticket)** ouvre un ticket GLPI. Choisir l'approbateur dans
   l'onglet Validations de ce ticket ; la commande devient approuvable quand la demande est accordée.
5. **Approuver la commande** : 5 000 EUR passent en **Montant engagé** et le **Disponible** du budget baisse
   d'autant. Rien n'est envoyé au fournisseur ; **Marquer comme envoyée au fournisseur** note l'envoi.
6. À la livraison, onglet **Réceptions** : **Dans cette livraison** propose déjà la quantité qui reste
   à recevoir ; mettre 2, saisir le numéro du bon de livraison, puis **Enregistrer la réception**. GLPI propose alors de créer les 2 fiches d'ordinateur :
   vérifier le nom, coller les numéros de série, **Créer les fiches**. Le fournisseur, le prix et le numéro de
   commande sont copiés dans leur onglet Gestion.
7. À la facture, onglet **Factures** : numéro, date et montants. L'écran compare le commandé, le reçu et le
   facturé. Le montant facturé quitte l'engagé et rejoint le **Réalisé** : il n'est jamais compté deux fois.
8. Quand plus rien n'est attendu, **Solder la commande** : ce qui n'est pas facturé est rendu au budget.
9. La liste **Commandes** se filtre (brouillons, en cours, livraisons en retard) et s'exporte en CSV :
   commandes, lignes ou factures. L'onglet **FinOps** du budget GLPI et l'onglet **Commandes** du
   fournisseur montrent les mêmes commandes.

Pour un achat cloud dont FinOps importe déjà les coûts, activer **Déjà dans les coûts importés** sur la
commande : elle est suivie, mais n'est pas comptée une seconde fois. Un budget FinOps dépassé par le total
du réalisé et de l'engagé déclenche l'alerte **Budget dépassé par les commandes** (Configuration >
Notifications).

### Étape 22 : Estimer le coût d'une demande avant de la déployer

Les données de cet exemple sont fictives. L'estimation se fait sur un ticket, un changement ou un projet.
Elle reste une estimation : elle n'est jamais ajoutée aux coûts, aux montants engagés ni aux budgets.

1. **Configuration > Plugins > FinOps**, onglet **Achats** : activer **Utiliser les
   estimations** et enregistrer. **Autoriser les prix publics d'Azure** est un choix séparé, facultatif.
2. Ouvrir le ticket « Nouveau serveur pour la paie », onglet **Estimation FinOps**.
3. Sous **Ajouter une ressource** : « Licence de paie », prix unitaire 120,50, prix par **Mois**, puis
   **Ajouter à l'estimation**. Pour un prix à l'heure, indiquer aussi les heures par mois : 730 pour une machine
   toujours allumée, environ 200 pour les heures de bureau.
4. Serveur Azure : sous **Rechercher un prix public Azure**, saisir la région `westeurope` et la taille
   `Standard_D2s_v5`, puis **Rechercher le prix**. Seuls la région, la taille et la devise partent chez
   Microsoft. Choisir la bonne ligne (avec ou sans Windows), puis **Ajouter à l'estimation**. Si Azure ne publie
   pas ce prix, l'écran le dit et rien n'est ajouté.
5. Serveur chez vous : sous **Machine virtuelle sur site**, choisir la plateforme et saisir les vCPU, la mémoire
   et le disque. Le prix vient de la grille de cette plateforme (Gestion > FinOps, virtualisation).
6. Projet Terraform : produire un fichier avec Infracost sur votre poste ou dans votre chaîne d'intégration, avec
   l'une des deux commandes affichées à l'écran, puis l'importer sous **Importer un fichier Infracost**. Un
   nouveau fichier remplace les lignes du précédent et garde les autres.
7. **Budget visé** : choisir un budget, puis **Comparer à ce budget**. L'écran montre ce qui resterait. Un
   budget FinOps mensuel est comparé à un mois d'estimation, un budget annuel à 12 mois.
8. Un bandeau **Cette estimation est trop basse** signale les prix inconnus ou incomplets : les compléter avec le
   crayon de la ligne.
9. **Exporter l'estimation (CSV)** pour la joindre à une validation.

Pour un projet, ouvrir **Outils > Projets**, le projet « Nouveau site », onglet **Estimation FinOps** : les étapes 3 à 9
sont les mêmes. L'encadré **Projet avec ses tickets et ses changements** apparaît dès qu'un ticket ou un changement lié
au projet, ou un ticket lié à une de ses tâches, a une estimation :

- chacun compte une seule fois, même lié à la fois au projet et à une tâche ;
- ne pas saisir la même ressource dans le projet et dans un de ses tickets : elle compterait deux fois ;
- **Total partiel** : votre profil ne peut pas lire certains tickets ou changements liés, leurs montants manquent ;
- le budget visé et l'export CSV portent sur les lignes du projet seulement ; les sous-projets ne sont pas compris.

Un modèle de projet n'a pas d'estimation. Un projet à la corbeille garde la sienne, en lecture seule.

Après le déploiement, lier le nouveau serveur au ticket, au changement ou au projet par son onglet **Éléments**. Dès que
FinOps a importé un mois complet de coûts pour lui, l'onglet compare l'estimation et le coût réel.

Les prix publics ne tiennent pas compte de vos remises, réservations ou licences déjà payées. Pour AWS et Google
Cloud, saisir le prix à la main ou importer un fichier Infracost.

### Étape 23 : Suivre le coût d'un utilisateur, d'un poste ou d'un ticket

1. Ouvrez **Gestion > FinOps > Coûts**, puis **Coûts unitaires**, et cliquez sur **Nouvelle métrique**.
2. Donnez un nom (« Cloud par utilisateur »), l'unité et les coûts à diviser (toute l'entité,
   un fournisseur, un compte, un centre de coût ou une étiquette) ; les valeurs connues sont proposées.
   La devise, l'entité et les alertes sont dans **Autres réglages**.
3. Choisissez d'où viennent les valeurs mensuelles :
   - **saisie ou fichier CSV** (`mois;valeur`, par exemple `2026-01;250`) pour vos clients ou transactions ;
   - **GLPI** : utilisateurs actifs, ordinateurs, tickets résolus dans le mois ou résultats d'une
     recherche enregistrée. Utilisateurs, ordinateurs et recherches se comptent tels qu'ils sont
     aujourd'hui : l'historique se construit mois après mois. Les tickets se recomptent sur les
     12 derniers mois.
4. Lisez le tableau : coût, valeur, coût unitaire et évolution. Un mois sans valeur, à zéro ou sans
   coût importé affiche **Non calculable** et la raison.
5. Facultatif : dans **Autres réglages**, indiquez un coût unitaire maximal ou une hausse en % pour recevoir une alerte
   (tâche automatique `unitcostalerts`, modèle dans Configuration > Notifications).

Les chiffres ne sont montrés qu'aux personnes qui voient toutes les entités de la métrique.

### Étape 24 : Répartir les coûts et préparer les relevés de refacturation

1. **Configuration > Plugins > FinOps**, onglet **Général** : la **Clé de répartition par défaut**
   (au prorata des coûts directs) est proposée à chaque nouvelle règle de refacturation ;
   l'**Étiquette du centre de coût** (`cost-center`) désigne le centre de coût d'une ligne.
2. Importer un fichier de coûts (données fictives) avec des étiquettes :

   ```csv
   date,provider,account,service,resource,cost,currency,tags
   2026-10-03,ovhcloud,projet-demo,Public Cloud,vm-shop-01,300,EUR,cost-center=CC-VENTES;app=boutique
   2026-10-04,ovhcloud,projet-demo,Object Storage,stock-blog,100,EUR,cost-center=CC-COM;app=blog
   2026-10-05,ovhcloud,projet-demo,Network,reseau-commun,40,EUR,
   2026-10-06,support-demo,contrat-1,Support,support,60,EUR,cost-center=CC-COMMUN
   ```

3. **Gestion > FinOps > Répartition** : choisir les mois (**Du**, **Au**) et **Réparti par** (entité
   GLPI, centre de coût, étiquette avec sa **Clé d'étiquette** comme `app`, service, fournisseur ou
   compte), puis **Afficher**. Le relevé de **showback** donne le coût et la part de chaque
   destinataire ; la ligne **Non affecté** montre les coûts qui ne portent pas la valeur (ici les
   40 EUR de réseau sans étiquette). **Exporter en CSV** télécharge le relevé.
4. **Nouvelle règle de refacturation** : nom, entité (et entités filles), **Destinataires** (par
   exemple Centre de coût), **Coûts partagés** (les coûts non affectés sont toujours partagés ; on
   peut y ajouter un centre de coût comme `CC-COMMUN` ou une étiquette `shared=yes`) et **Clé de
   répartition** : directe, au prorata des coûts directs, à parts égales ou clé manuelle (une ligne
   `CC-VENTES=60` par destinataire, 100 % au plus).
5. Ouvrir la règle dans la liste : le **Relevé de refacturation** de la période donne, par
   destinataire, les coûts directs, la part des coûts partagés et le total. Avec l'exemple et le
   prorata, les 100 EUR partagés (40 de réseau et 60 de support) vont pour 75 EUR à CC-VENTES et
   25 EUR à CC-COM. Ce qui n'est pas réparti reste affiché en **Non affecté**. Le relevé s'exporte
   en CSV pour être transmis : rien n'est comptabilisé dans GLPI.

### Étape 25 : Compléter ou regrouper les étiquettes avec vos propres règles

Quand les étiquettes du fournisseur manquent ou s'écrivent de plusieurs façons (`prod`, `PRD`,
`Production`), une **étiquette virtuelle** donne la bonne valeur dans le plugin. Rien ne change chez le
fournisseur, ni dans les coûts importés.

1. **Gestion > FinOps > Répartition**, bouton **Étiquettes virtuelles**, puis **Nouvelle étiquette
   virtuelle**. Il faut le droit **Rattacher des ressources aux actifs, gérer les budgets**.
2. **Nom de l'étiquette** : par exemple `environnement`. Avec le nom d'une étiquette du fournisseur, elle
   la remplace dans le plugin. Avec le nom de l'étiquette du centre de coût (`cost-center`), elle fixe le
   centre de coût.
3. **Règles, dans l'ordre** : choisissez un champ (fournisseur, compte, service, région, ressource,
   étiquette du fournisseur, ou nom, groupe et lieu de l'actif rattaché), une comparaison, puis la valeur.
   Exemple : **Étiquette du fournisseur** `env` **est l'une de** `prod; PRD; production`, alors attribuer
   `Production`. La première règle qui convient l'emporte ; changez le numéro d'**Ordre** pour la déplacer.
4. **Quand aucune règle ne convient** : laisser le coût **non affecté** (choix proposé), garder
   l'étiquette du fournisseur de même nom, ou utiliser une valeur par défaut.
5. **Aperçu, sans enregistrer** : pour les mois choisis, le tableau donne les lignes et le montant pris
   par chaque règle, puis ce qui reste non affecté. Le total est toujours celui des coûts importés.
6. **Enregistrer**. Le lien **Voir les coûts répartis par cette étiquette** ouvre la répartition.

L'étiquette virtuelle sert ensuite comme une étiquette ordinaire : répartition et relevés de refacturation,
budgets, export comptable, centre de coût des coûts du support. La page **Ressources** indique combien de
ressources elle complète pour les étiquettes obligatoires.

À savoir :

- L'étiquette agit dans son entité et, si vous le demandez, dans les entités filles. Une entité fille peut
  avoir la sienne, de même nom : elle l'emporte chez elle.
- **Un mois clos garde ses chiffres** : ses règles sont conservées à la clôture. Un mois clos avant la
  création de l'étiquette garde les étiquettes du fournisseur. Rouvrir le mois applique les règles actuelles.
- La région est lue dans les fichiers importés à partir de cette version (CSV avec une colonne `region`,
  FOCUS, AWS, Azure). Les coûts déjà importés n'ont pas de région et ne sont pas modifiés.

### Étape 26 : Repérer les ressources sous-utilisées (VM zombies)

1. **Configuration > Plugins > FinOps**, onglet **Général** : **Seuil de CPU faible** (5 %),
   **Fenêtre d'observation** (14 jours) et **Économie estimée d'une taille plus petite** (50 % du
   coût mensuel) règlent les constats.
2. Le plugin ne lit que des coûts : il ne repère que ce que les données importées montrent. La
   lecture Sangfor SCP donne seule l'état des VM (`power`). Un fichier CSV peut ajouter, dans sa
   colonne `tags`, l'état (`power=off`), l'attachement d'un disque ou d'une adresse IP
   (`attached=no`), la quantité consommée (`usage=0`) ou l'utilisation CPU moyenne du jour en %
   (`cpu_avg=1.5`). Exemple (données fictives), daté des derniers jours :

   ```csv
   date,provider,account,service,resource,cost,currency,tags
   2026-11-01,demo-cloud,compte-demo,Compute,vm-oubliee,3,EUR,power=off;owner=jdupont
   2026-11-01,demo-cloud,compte-demo,Block storage,disque-libre,1,EUR,attached=no
   2026-11-01,demo-cloud,compte-demo,Compute,vm-calme,4,EUR,cpu_avg=1.5
   ```

3. **Gestion > FinOps > Optimisation** : les cartes donnent les **Constats à traiter**, l'**Économie
   mensuelle estimée** et les **Constats justifiés**. Le bloc **Ce que vos données permettent de
   mesurer**, à ouvrir sous la liste, indique pour chaque constat (VM arrêtée mais facturée, disque non attaché, adresse IP
   réservée non utilisée, facturée sans usage, CPU faible) combien de ressources portent la donnée,
   ou **Non mesurable : aucune donnée** ; il liste aussi ce que les sources actuelles ne mesurent
   jamais (mémoire, réseau, CPU des VM Sangfor, état des ressources OVHcloud).
4. Chaque ligne donne la ressource (lien vers sa fiche), la preuve du constat, le **coût mensuel**
   (dernier mois connu), l'**économie estimée** et l'action proposée. Rien n'est arrêté ni
   supprimé par le plugin.
5. **Créer un ticket** crée, sur ce clic seulement, un ticket prérempli dans l'entité de la
   ressource, avec le propriétaire (étiquette `owner`) en observateur, et l'ouvre pour le compléter.
   Le ticket reçoit un onglet **Optimisation FinOps** qui ramène à la ressource ; tant qu'il est
   ouvert, la ligne propose **Ouvrir le ticket** au lieu d'en créer un second.
6. Une ressource gardée volontairement (machine de secours, archive) : **Marquer comme justifiée**,
   avec la raison et une **Date de revue**. Le constat passe dans **Constats justifiés** jusqu'à
   cette date, puis revient dans la liste avec le badge **À revoir**. **Retirer la justification**
   le remet aussitôt à traiter.
7. **Être prévenu** : **Configuration > Plugins > FinOps**, onglet **Général**, case **Alerter sur les
   nouvelles ressources sous-utilisées** (décochée par défaut). Une notification par entité et par jour au
   plus, avec les nouveaux constats et les recommandations à étudier d'AWS, d'Azure et de Google Cloud sur
   une ressource existante. Chaque constat n'est signalé qu'une fois. Destinataires et modèle : **Configuration >
   Notifications**, « FinOps - Under-used resources ».

### Étape 27 : Lire les recommandations d'économies d'Azure Advisor et d'AWS Cost Optimization Hub

1. Prérequis : un compte AWS (chapitre « Lire les coûts AWS par Cost Explorer ») ou un abonnement
   Azure (chapitre « Lire les coûts Azure par l'API Cost Management ») déjà réglé. Côté AWS,
   activer **Cost Optimization Hub** dans la console AWS Billing and Cost Management (service sans
   frais supplémentaires) et ajouter l'action `cost-optimization-hub:ListRecommendations` à la
   politique IAM de la clé. Côté Azure, le rôle **Cost Management Reader** déjà donné suffit.
2. **Configuration > Plugins > FinOps**, onglet **Sources de coûts** : modifier le compte ou
   l'abonnement et cocher **Lire aussi les recommandations d'économies**, puis **Enregistrer**.
3. **Gestion > FinOps > Optimisation**, bouton **Recommandations des fournisseurs**. Le bloc
   **D'où viennent les recommandations** liste les comptes cochés ; **Lire les recommandations**
   interroge le fournisseur, en lecture seule, et affiche le bilan (nouvelles, mises à jour, plus
   proposées). Pour une lecture chaque jour, activer la tâche `providerrecommendations` dans
   **Configuration > Actions automatiques**.
4. Les cartes donnent les **Économies mensuelles identifiées** et **réalisées**, une ligne par
   devise, et le nombre de recommandations à étudier. Chaque ligne indique la ressource (lien vers
   sa fiche FinOps et vers l'actif GLPI rattaché quand ils sont connus), la recommandation (état
   actuel, puis cible), l'économie mensuelle estimée et le statut chez le fournisseur.
5. **Changer le statut** : **Retenue** quand l'équipe fera la modification, **Écartée** avec un motif
   obligatoire (exemple fictif : « engagement d'un an refusé »). Une recommandation retenue que le
   fournisseur ne propose plus après une lecture passe en **Réalisée** et compte dans les économies
   réalisées ; une recommandation non retenue qui disparaît passe en **Plus proposée**.
6. **Créer un ticket** crée, sur ce clic seulement, un ticket prérempli (ressource, recommandation,
   économie) et l'ouvre pour le compléter ; la ligne propose ensuite **Ouvrir le ticket**.
7. Tableau de bord de GLPI : ajouter la carte **FinOps : économies identifiées et réalisées
   (recommandations des fournisseurs)**. Le plugin n'applique, ne reporte et n'écarte jamais rien
   chez le fournisseur.

### Étape 28 : Repérer les machines inactives ou trop grandes de Google Cloud

Google signale gratuitement les machines virtuelles qui ne servent plus et celles qui sont trop grandes. Le
plugin peut lire ces recommandations. Il ne fait que lire : il n'arrête et ne modifie jamais une machine.
La lecture est décochée par défaut.

1. Prérequis : une connexion Google Cloud déjà réglée (chapitre « Lire les coûts Google Cloud dans
   BigQuery »).
2. Dans Google Cloud, choisir le **projet où le compte de service a été créé** et activer l'**API
   Recommender** (https://docs.cloud.google.com/recommender/docs/enabling).
3. Sur **chaque projet à contrôler**, menu **IAM**, donner au compte de service un rôle de plus :
   **Compute Recommender Viewer** (identifiant `roles/recommender.computeViewer`,
   https://docs.cloud.google.com/iam/docs/roles-permissions/recommender). C'est un rôle en lecture seule.
   Ne donner ni Éditeur ni Administrateur.
4. **Configuration > Plugins > FinOps**, onglet **Sources de coûts**, carte **Connexions Google Cloud
   (BigQuery)** : ouvrir **Modifier**, cocher **Lire aussi les recommandations d'économies**, puis remplir si
   besoin :
   - **Zones à contrôler** : par exemple `europe-west1-b, europe-west9-a`. Vide : les zones des machines
     trouvées dans les coûts des 45 derniers jours. Cela demande un export de facturation **détaillé** ; avec
     un export standard, écrire les zones ;
   - **Projets à contrôler** : vide, ce sont les projets de ces machines ou, si des zones sont écrites, le
     projet du compte de service. Changer cette liste demande de coller la clé de nouveau.
5. **Gestion > FinOps > Optimisation**, bouton **Recommandations des fournisseurs**, puis **Lire les
   recommandations** sur la ligne de la connexion. Le suivi est le même que pour AWS et Azure (chapitre
   précédent) : retenue, écartée avec un motif, ticket proposé. L'alerte sur les ressources sous-utilisées
   en tient compte.
6. Si la lecture échoue, le message dit quoi corriger, avec le projet et la zone en cause :
   - le compte de service n'a pas le droit de lire : refaire l'étape 3 sur ce projet ;
   - l'API Recommender n'est pas activée : refaire l'étape 2, puis attendre quelques minutes ;
   - projet ou zone inconnus : corriger leur écriture dans les réglages ;
   - nombre de lectures atteint : sans contrat de support, Google en accorde 100 par jour et par organisation
     (https://docs.cloud.google.com/recommender/quotas). Le plugin en fait au moins deux par zone, et 45 au
     plus par lecture, pour 20 zones au plus. Attendre le lendemain ou réduire la liste.
7. À savoir :
   - Google calcule ces recommandations une fois par jour, sur 14 jours pour une machine inactive
     (https://docs.cloud.google.com/compute/docs/instances/idle-vm-recommendations-overview) et sur 8 jours
     pour une machine trop grande
     (https://docs.cloud.google.com/compute/docs/instances/apply-machine-type-recommendations-for-instances).
     Certaines machines n'en reçoivent pas (avec GPU, avec disque SSD local, gérées par GKE) ;
   - l'économie est celle que Google estime, dans la devise qu'il indique, ramenée à 30 jours. Une machine
     arrêtée paie encore ses disques ;
   - une même machine peut être proposée à l'arrêt et à la réduction : le total ne compte que la plus grande
     des deux économies ;
   - les conseils d'agrandir une machine ne sont pas repris : ce ne sont pas des économies.

### Étape 29 : Trouver les licences Microsoft 365 payées et non utilisées

1. Dans le centre d'administration Microsoft Entra, **Inscriptions d'applications** : inscrire une
   application réservée à GLPI, puis lui créer un secret client (**Certificats et secrets**, colonne
   **Valeur**, affichée une seule fois). Noter la date d'expiration du secret.
2. **API autorisées > Ajouter une autorisation > Microsoft Graph > Autorisations d'application**, puis
   **Accorder le consentement d'administrateur**. Ces deux autorisations ne permettent que de lire :
   - `LicenseAssignment.Read.All`, la seule obligatoire : licences achetées, attribuées et suspendues ;
   - `User.Read.All`, **facultative** : licences encore attribuées à des comptes désactivés. Elle
     permet à l'application de lire les fiches des utilisateurs ; ne l'accorder que si ce chiffre est
     utile.
3. **Configuration > Plugins > FinOps**, onglet **Sources de coûts**, carte **Licences Microsoft 365
   (Microsoft Graph)** : **Ajouter un locataire Microsoft 365**. Donner un nom, l'entité, l'ID de
   l'annuaire (locataire), l'ID de l'application (client) et le secret. Cocher **Compter aussi les
   licences des comptes désactivés** seulement avec la seconde autorisation. **Tester la connexion**.
4. **Gestion > FinOps > Optimisation**, bouton **Licences Microsoft 365**, puis **Lire les licences**.
   Un tableau montre, par produit, les licences achetées, attribuées, disponibles et suspendues. Une
   donnée que Microsoft n'a pas donnée s'affiche **Non vérifié**, jamais zéro.
5. **Donner le prix** de chaque produit : le saisir comme sur la facture (par mois ou par an), ou le
   reprendre d'un contrat GLPI. Avec un contrat, ses lignes de coût en cours, qui ont une date de début
   et une date de fin, sont ramenées à un mois puis divisées par le nombre de licences achetées. Le
   contrat ne doit couvrir que ce produit.
6. La page affiche l'économie mensuelle estimée, une ligne par devise. Elle n'est obtenue que si
   l'organisation achète moins de licences au prochain renouvellement.
7. **Créer un ticket** crée, sur ce clic seulement, un ticket de revue prérempli. **Suivre les
   décisions** ouvre les recommandations : les retenir ou les écarter avec un motif (exemple fictif :
   « licences gardées pour les recrutements de janvier »).

Bon à savoir :

- Le plugin ne retire jamais une licence et ne modifie aucun compte.
- Il n'enregistre que des nombres : aucun nom, aucune adresse, aucune liste de comptes.
- Ces montants ne sont **pas ajoutés aux totaux de coûts** : la facture Microsoft est peut-être déjà
  importée, et la même licence compterait deux fois.
- Un compte désactivé peut garder sa licence volontairement (préavis, boîte partagée) : vérifier avant
  d'agir.
- Pour une lecture chaque jour, cocher **Lu par la tâche planifiée**, puis activer la tâche `m365licenses` dans
  **Configuration > Actions automatiques**.
- Seul le service Microsoft mondial est lu (`login.microsoftonline.com` et `graph.microsoft.com`), pas
  les clouds nationaux.

### Étape 30 : Repérer les hausses brutales de coût (anomalies)

1. **Configuration > Plugins > FinOps**, onglet **Général** : **Seuil d'anomalie** (3 écarts
   habituels), **Fenêtre de référence des anomalies** (28 jours), **Hausse minimale d'une anomalie**
   (10, dans la devise des coûts) et la case **Envoyer une notification GLPI pour chaque nouvelle
   anomalie** (désactivée par défaut ; destinataires dans Configuration > Notifications, notification
   « FinOps - Cost anomaly »).
2. Importez des coûts quotidiens sur au moins une semaine. Exemple (données fictives) : un service à
   20 EUR par jour qui passe à 200 EUR le dernier jour.

   ```csv
   date,provider,account,service,resource,cost,currency
   2026-11-01,demo-cloud,compte-demo,Compute,vm-demo,20,EUR
   2026-11-02,demo-cloud,compte-demo,Compute,vm-demo,20,EUR
   ...
   2026-11-15,demo-cloud,compte-demo,Compute,vm-demo,200,EUR
   ```

3. **Gestion > FinOps > Anomalies** : le bloc **Comment les anomalies sont détectées**, à ouvrir sous la
   liste, rappelle la méthode avec les seuils en vigueur. **Détecter maintenant** recalcule les 31 derniers jours des
   entités de la session ; l'action automatique `costanomalies` le fait chaque jour pour toutes les
   entités.
4. Chaque ligne donne le jour, le fournisseur et le service, le **coût du jour**, le **coût
   quotidien habituel** (médiane des jours précédents), la hausse et sa gravité (**Modérée** ou
   **Forte**, avec le score). Chaque devise forme sa propre série : les montants ne sont jamais
   additionnés entre devises.
5. Sur le tableau de bord de GLPI, la carte **FinOps : anomalies de coût des 30 derniers jours**
   donne leur nombre et ouvre cette page.

### Étape 31 : Suivre les réservations et les plans d'économies

1. Importez dans **Gestion > FinOps > Import** un **AWS Cost and Usage Report**, un export de coûts **Azure**
   ou un export **FOCUS**. Un fichier importé avant la version qui apporte cette page est à supprimer du
   journal des imports, puis à importer de nouveau.
2. Ouvrez **Gestion > FinOps > Optimisation**, puis **Engagements**.
3. Regardez dans l'ordre :
   - **Échéances** : les engagements qui se terminent bientôt. **Créer le contrat dans GLPI** prépare un contrat
     qui porte la date de fin ; il faut avoir le droit de créer un contrat. Rien n'est créé sans ce clic.
   - **Utilisation** : ce que vous avez réservé et qui a servi. Un montant inutilisé élevé est de l'argent perdu.
   - **Couverture** : la part de votre usage qui passe par un engagement, service par service.

À savoir :

- **Absent de l'export** veut dire que le fichier ne donne pas l'information, pas que la valeur est nulle. Pour
  Azure, l'utilisation demande l'export des coûts **amortis**.
- Seul l'export AWS donne la date de fin. Pour Azure et FOCUS, vérifiez-la auprès du fournisseur.
- La couverture compte tout l'usage d'un service, même ce qu'aucun engagement ne peut couvrir : elle peut être
  plus basse que dans la console du fournisseur.

### Étape 32 : Prévoir les coûts et suivre leurs tendances

1. **Gestion > FinOps > Coûts**, bouton **Prévisions et tendances** : une section par devise. La carte de gauche projette la fin du
   mois en cours (coût consommé, nombre de jours connus et fourchette probable) ; les suivantes
   prévoient les trois prochains mois, chacun avec sa fourchette.
2. Il faut au moins 3 mois complets de coûts pour prévoir les mois suivants. Exemple (données
   fictives) : 100, 110 et 120 EUR en janvier, février et mars donnent une prévision qui continue la
   hausse de 10 EUR par mois.

   ```csv
   date,provider,account,service,resource,cost,currency
   2026-01-01,demo-cloud,compte-demo,Compute,vm-demo,100,EUR
   2026-02-01,demo-cloud,compte-demo,Compute,vm-demo,110,EUR
   2026-03-01,demo-cloud,compte-demo,Compute,vm-demo,120,EUR
   ```

3. Le tableau des mois montre les coûts connus, le mois en cours puis les mois prévus. Les tableaux
   **Tendance par fournisseur** et **Tendance par service** indiquent, pour chacun, le coût du
   dernier mois, la moyenne mensuelle et un badge **En hausse**, **En baisse** ou **Stable**.
4. Comparez avec **Gestion > FinOps > Budgets** pour agir avant un dépassement.
5. Sur le tableau de bord de GLPI, les cartes **FinOps : coût projeté en fin de mois** et **FinOps :
   coûts des derniers mois et prévision** reprennent ces chiffres dans la devise principale.

### Étape 33 : Exporter les coûts d'un mois pour la comptabilité

1. **Configuration > Plugins > FinOps**, onglet **Général** : choisir le format que votre logiciel
   de comptabilité importe. **Export comptable : séparateur de colonnes** (point-virgule par
   défaut), **séparateur décimal** (virgule par défaut) et **encodage** (UTF-8 avec marque d'ordre
   des octets, qui s'ouvre avec ses accents dans Excel ; Windows-1252 ou ISO-8859-15 pour un
   logiciel plus ancien).
2. **Gestion > FinOps > Répartition**, encadré **Export comptable** : choisir le **Mois** (par
   exemple `2026-10` avec les coûts fictifs de l'étape sur la répartition) puis **Exporter pour la
   comptabilité**. Le fichier donne une ligne par entité, centre de coût et devise : mois, entité,
   identifiant de l'entité, centre de coût (vide pour les coûts sans étiquette `cost-center`),
   montant, devise et nombre de lignes de coût. Seules les entités dans lesquelles vous travaillez
   sont exportées ; une valeur qui commence par `=`, `+`, `-` ou `@` est précédée d'une apostrophe
   pour qu'aucun tableur ne l'exécute comme une formule.
3. Pour figer le mois une fois transmis, cocher **Clore le mois** avant d'exporter. Les coûts de ce
   mois ne peuvent plus être importés ni supprimés dans ces entités : un nouvel import les compte à
   part (« dans un mois clos ») et un import qui contient des coûts du mois ne se supprime plus.
4. Le **Journal des exports** garde chaque export (date, auteur, mois, entité, nombre de lignes,
   totaux, format) et chaque réouverture. Les **Mois clos** sont listés au-dessus ; **Rouvrir**
   (droit de purge) rend le mois de nouveau modifiable dans vos entités, par exemple pour importer
   une facture rectificative, puis on exporte et on clôt de nouveau.

L'export comptable demande le droit de modification sur FinOps : il est journalisé et peut clore
le mois. Avec le seul droit de lecture, le tableau de consommation reste exportable en CSV.

### Étape 34 : Suivre un forfait de temps sur un contrat

1. **Gestion > Contrats**, ouvrir le contrat du client (par exemple « Support Démo SA 2027 »), onglet
   **Forfaits de temps**, **Ajouter une période de crédit** : premier et dernier jour, unité (heures
   ou jours, avec le nombre d'heures d'une journée), quantité achetée (`0,5` pour une demi-journée),
   arrondi de chaque tâche, report du reliquat de la période précédente, seuils d'alerte (80 % et
   100 % par défaut), responsable du forfait et tarif horaire facultatif.
2. Lier les tickets du client au contrat (onglet **Contrats** du ticket). Le technicien saisit ses
   tâches avec leur durée, comme d'habitude : rien d'autre à faire.
3. Le ticket reçoit un onglet **Forfaits de temps** : solde du forfait, temps décompté sur ce ticket,
   liste des tâches. Un forfait presque ou totalement épuisé y est signalé. **Ne pas décompter**
   retire une tâche du décompte (garantie, geste commercial) avec un motif ; la tâche reste dans GLPI.
4. **Gestion > FinOps > Budgets**, bouton **Forfaits de temps** : tous les forfaits, filtres **À
   surveiller** et **En dépassement**. La fiche d'un forfait donne le **relevé** de la période ou d'un
   mois et l'**export CSV** à transmettre au client.
5. Les alertes partent par les notifications GLPI (modèle « FinOps - Time credit alert », cibles
   **Administrateur** et **Responsable du forfait**) pour les forfaits dont la case **Envoyer la
   notification GLPI** est cochée. La tâche automatique **timecreditalerts** vérifie chaque jour ;
   **Vérifier maintenant** fait de même tout de suite.

### Étape 35 : Suivre les coûts du support et facturer le temps passé

1. **Configuration > Plugins > FinOps**, onglet **Support** : indiquez le tarif horaire par défaut, le
   tarif propre à certains techniciens et les catégories de tâches non facturées (déplacements,
   formation interne...). Tarif vide : la tâche est listée sans montant ; 0 : gratuit.
2. **Gestion > FinOps > Coûts**, bouton **Coûts du support** : choisissez les mois et le regroupement
   (entité, catégorie, groupe, technicien, demandeur ou type). Le tableau additionne les coûts saisis
   dans l'onglet **Coûts** des tickets, problèmes et changements ; le temps des tâches est affiché à
   côté, sans y être ajouté. Un tiret signifie « rien de saisi ».
3. Bouton **Temps passé par client** : choisissez le client (une entité) et le mois. Chaque tâche de
   ticket a sa ligne et son état : à facturer, couverte par un forfait de temps, catégorie non
   facturée... Corrigez dans GLPI les tâches sans durée signalées en haut de page.
4. **Exporter le relevé (CSV)** donne le détail à joindre à la facture ; **Exporter pour la
   comptabilité** utilise le format réglé pour l'export comptable.
5. Le mois terminé, **Clore le mois** fige les lignes : une modification ultérieure dans GLPI ne change
   plus le relevé et une tâche close n'est jamais facturée deux fois. **Rouvrir** relit GLPI.
6. Dans l'onglet **Répartition**, cochez **Ajouter les coûts du support** pour les inclure dans le
   showback par entité ou par centre de coût.

Vous ne voyez que ce que vos droits GLPI laissent lire : un relevé partiel est signalé et ne peut être
ni clos ni envoyé en comptabilité.

### Étape 36 : Compter les contrats et les licences à côté du cloud

1. **Configuration > Plugins > FinOps**, onglet **Contrats et licences** : activez les contrats, les
   licences ou les deux, et indiquez la devise de ces montants (GLPI n'en enregistre pas).
2. **Gestion > FinOps > Coûts**, bouton **Contrats et licences** : chaque contrat (onglet **Coûts** de
   sa fiche) et chaque licence (valeur de l'onglet **Gestion**) apparaît avec son échéance, ses montants
   et la période sur laquelle ils sont répartis. Rien n'est encore compté.
3. Cochez les lignes à ajouter aux totaux, choisissez **Compter**, puis **Appliquer**. Si la facture
   arrive déjà par une source importée, ou si la licence est suivie dans la page Microsoft 365,
   choisissez plutôt cette réponse : elle reste hors du total. Une licence liée à un contrat qui porte
   un coût est couverte par ce contrat et n'est jamais comptée en plus.
4. Le tableau du haut montre, pour chacun des 12 derniers mois, les coûts importés, les contrats, les
   licences et le total, avec une table par devise.
5. Filtrez sur **À échéance**, **Expirés** ou **À vérifier** (abonnement sans contrat actif, contrat actif
   sans licence liée ou sans ligne de coût en cours), puis **Exporter (CSV)** si besoin.

À savoir : un contrat reconduit n'ajoute rien tant qu'une nouvelle ligne de coût n'est pas saisie. Un
mois clos garde les montants de sa clôture. Vous ne voyez que ce que vos droits GLPI laissent lire. Pour
être prévenu par courriel avant une échéance, activez les alarmes de GLPI sur les contrats et les
licences (**Administration > Entités**, onglet **Notifications**).

### Étape 37 : Mesurer la dépendance à un fournisseur

1. **Gestion > FinOps > Coûts**, bouton **Dépendance aux fournisseurs** : chaque fournisseur apparaît avec
   sa part de la dépense, son coût sur la période et celui du dernier mois terminé. Choisissez 1, 3, 6 ou
   12 mois ; le mois en cours, incomplet, n'est jamais compté.
2. En bas des tableaux, **Relier un fournisseur à un fournisseur GLPI** : choisissez par exemple `aws`,
   puis la fiche du fournisseur dans GLPI, et cliquez sur **Rattacher**. Un fournisseur de coûts peut avoir
   plusieurs fiches.
3. Si le plugin GRC Manager est actif, la criticité et les risques ouverts du fournisseur s'affichent à
   côté de son nom, ainsi que les processus métier qui en dépendent.
4. Le tableau **Coût des processus métier** additionne les coûts des éléments liés à chaque processus dans
   GRC Manager (onglet **Dépendances**) et rattachés à une ressource dans FinOps.

À savoir : un élément partagé par plusieurs processus compte dans chacun d'eux, leurs coûts ne
s'additionnent donc pas. Relier un fournisseur demande le droit de modifier de FinOps et l'accès à
l'entité de la fiche. Vous ne voyez que les fournisseurs et les processus que GLPI et GRC Manager vous
laissent lire ; rien n'est modifié dans GRC Manager.

### Étape 38 : Connaître le coût complet d'une application

1. Dans GLPI, **Gestion > Applicatifs**, ouvrez une application et ajoutez ses serveurs et ses logiciels dans
   l'onglet **Éléments**, ses contrats dans l'onglet **Contrats**.
2. Dans FinOps, rattachez les ressources facturées à ces serveurs ou à l'application (onglet **Ressources**),
   puis choisissez les contrats et les licences à compter (**Coûts > Contrats et licences**).
3. L'onglet **Coût** de l'application donne le total des 12 derniers mois terminés, le détail par nature et
   par mois, puis chaque élément avec la part comptée. **Aucun coût connu** signale ce qui manque au total.
4. **Gestion > FinOps > Coûts**, bouton **Coût des applications** : le total de chaque application sur 1, 3, 6
   ou 12 mois, une table par devise.

La règle : chaque coût n'est compté qu'une fois, et ce que partagent plusieurs éléments ou applications est
divisé en parts égales entre eux. Exemple : un serveur à 100 € par mois utilisé par deux applications compte
pour 50 € dans chacune ; un contrat qui couvre quatre serveurs, dont un seul dans l'application, y compte pour
un quart.

À savoir : le total est marqué **partiel** si vos droits ou vos entités vous cachent un élément. Les liens
d'aujourd'hui s'appliquent à tous les mois affichés, même clos. Le prix d'achat du matériel n'est pas compté.
Si le plugin GRC Manager est actif, les processus métier qui dépendent de l'application s'affichent aussi.

### Étape 39 : Facturer un forfait par catégorie, remettre un relevé et ouvrir la vue client

1. **Gestion > FinOps > Budgets**, bouton **Forfaits de temps**, ouvrir un forfait. Dans **Tarifs par
   catégorie de tâche**, choisir une catégorie (vide : toutes celles qui n'ont pas de tarif propre), le
   tarif horaire et son premier jour. Pour une hausse, ajouter un nouveau tarif avec sa date : les tâches
   plus anciennes gardent l'ancien. La valeur du temps consommé s'affiche par tarif ; le montant est
   arrondi au centième pour chaque tarif, sur le total de ses heures.
2. **Gestion > FinOps > Coûts > Coûts du support > Temps passé par client** : choisir le client et le
   mois. **Forfaits de temps à la fin du mois** donne le crédit, le temps consommé et le reste de chaque
   forfait. **Clore le mois** garde ces chiffres avec les lignes.
3. **Relevé client (PDF)** produit un document par client, sans nom de technicien ni montant ; **PDF avec
   tarifs et montants** les ajoute. Un mois non clos est marqué « Provisoire ». Il faut le droit de voir
   tous les tickets et les tâches privées, pour qu'aucune tâche ne manque.
4. Pour que les clients suivent eux-mêmes leur solde : **Administration > Profils**, ouvrir le profil de
   vos clients (interface simplifiée), onglet **FinOps**, cocher **Lecture** sur la ligne **Vue client des
   forfaits de temps**. À leur prochaine connexion, ils trouvent **Plugins > FinOps** dans leur menu.

La vue client montre les forfaits de l'entité active, le nom donné à chaque forfait, et le détail des seuls
tickets et tâches que la personne peut lire dans GLPI ; le temps des autres tâches est donné en un total.
Elle ne montre jamais de tarif, de montant, de commentaire ni de motif de tâche non décomptée. Un forfait
posé sur un contrat de l'entité parente n'y figure pas, car son solde est partagé entre plusieurs clients.

### Étape 40 : Facturer un déplacement, traiter les tickets hors contrat et écrire les coûts dans les tickets

1. **Gestion > FinOps > Coûts > Coûts du support > Temps passé par client**, choisir le client et le mois.
   Dans **Frais forfaitaires du mois**, ouvrir **Ajouter un frais forfaitaire** : date, type (déplacement,
   mise en route, autre), description, montant et, si besoin, numéro du ticket. Le frais s'ajoute au
   montant à facturer, au **PDF avec tarifs et montants** et à l'export comptable du relevé. Une fois le mois
   clos, il ne change plus : rouvrir le mois pour le corriger.
2. Bouton **Tickets hors contrat** de la même page : les tickets dont le temps n'est couvert par aucun
   forfait, avec la raison (aucun contrat lié, ou contrat sans forfait à ces dates) et les forfaits qui
   pourraient convenir. Lier le ticket au bon contrat (onglet **Contrats** du ticket), ajouter un forfait au
   contrat, ou facturer le temps à part.
3. Pour retrouver le temps décompté dans l'onglet **Coûts** des tickets : page de configuration du plugin,
   onglet **Support**, cocher **Écrire les coûts de ticket à partir des forfaits de temps** (désactivé par
   défaut). Ouvrir ensuite un forfait : la carte **Coûts des tickets dans GLPI** annonce ce qui sera ajouté,
   mis à jour ou retiré, puis **Écrire les coûts dans les tickets** le fait. Relancer après un changement met
   les coûts à jour, sans doublon.

Un coût saisi ou modifié à la main n'est jamais touché. Un ticket qui porte déjà un tel coût avec une durée est
laissé tel quel, pour ne pas compter son temps deux fois. Il faut les droits de GLPI sur les tickets et leurs
coûts. Retirer les coûts avant de supprimer un forfait ou de désinstaller le plugin : sinon ils restent dans
les tickets et sont ensuite considérés comme saisis à la main.

Un forfait posé sur le contrat d'une entité parente ne vaut pas de lui-même pour les entités filles : un ticket
d'une entité fille ne le consomme que s'il est lié à ce contrat. Pour donner ses propres heures à une entité
fille, y créer un contrat et un forfait.

### Étape 41 : Sauvegarder et restaurer les données du plugin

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

### Étape 42 : Enregistrer une vue des coûts et la recevoir par courriel

1. Ouvrez **Gestion > FinOps > Coûts**, puis **Vues enregistrées**, et cliquez sur **Nouvelle vue**.
2. Donnez un nom, choisissez la période (mois en cours, mois précédent ou 12 derniers mois), le
   regroupement et, si besoin, un fournisseur, un compte ou un service. La période avance toute seule.
3. La vue reste personnelle, sauf si vous choisissez un groupe. Partager une vue ou l'envoyer à
   d'autres demande le droit **Rattacher des ressources aux actifs, gérer les budgets** du plugin.
4. Dans **Envoyer par courriel**, choisissez **Chaque semaine**, **Chaque mois** ou **À la clôture du
   mois précédent** (clôture faite dans l'onglet **Répartition**). Ajoutez ensuite des personnes ou des
   groupes : vous êtes le premier destinataire.
5. Un administrateur active une fois l'envoi : **Configuration > Actions automatiques**, action
   **costviewreports**. Le texte du message se règle dans **Configuration > Notifications**, modèle
   « FinOps - Cost view report ».

Chaque personne reçoit seulement les coûts des entités qu'elle peut lire, calculés au moment de l'envoi.
Un compte désactivé ou sans droit ne reçoit rien. Une même période n'est jamais envoyée deux fois : le
**journal des envois** de la vue dit ce qui est parti, et pourquoi le reste ne l'est pas. Le message
contient les 50 premières lignes ; la vue complète et son fichier CSV s'ouvrent dans GLPI.

## 🇬🇧 English

This tutorial follows, step by step, an administrator discovering FinOps: installation, settings,
then cost tracking. All the data quoted is fictitious.

### Step 1: Install the plugin and set it up

1. Extract the archive into `plugins/` (folder `finops`), then **Setup > Plugins**: install and
   enable **FinOps**.
2. Open the plugin page (click its name in **Setup > Plugins**). **General** tab: choose the
   **default currency** (for example `EUR`), used when a cost line gives none, and the **largest
   file accepted** (5 MB by default). Save.
3. **Cost sources** tab: the list of sources, showing those already set up. Click the name of a provider
   to open its settings block. To begin without any setting, a CSV file is enough.
4. Give access to other profiles: **Administration > Profiles > (profile) > FinOps tab**. Read is
   enough to see the costs; importing, linking and deleting an import are separate rights.
5. The plugin has a single menu entry: **Management > FinOps**.

### Step 2: Import costs and link a resource to a computer

1. Prepare a CSV file (fictitious data) whose first line gives the column names:

   ```csv
   date,provider,account,service,resource,cost,currency,tags
   2026-10-01,aws,123456789012,Amazon EC2,i-0demo01,12.40,USD,team=web;env=prod
   2026-10-01,ovhcloud,projet-demo,Public Cloud,b2-7-demo,3.10,EUR,
   ```

   The `date`, `provider` and `cost` columns are required; other names are accepted
   (`subscription`, `amount`, `resource_id`...), French names included, with or without accents
   (`jour`, `fournisseur`, `compte`, `montant`, `devise`...). An English name wins over a French
   one. If the file has both `Coût` and `Montant` and no English name, it is refused and the message
   names the columns: keep only one. Separator: comma, semicolon or tab.

   An export in the **FOCUS** format (FinOps Open Cost and Usage Specification 1.0 or later,
   https://focus.finops.org/focus-specification/), produced by AWS, Azure, Google Cloud or Oracle,
   is uploaded as is: it is recognised from its columns and the preview shows the **FOCUS format**
   badge. The imported cost is the billed cost (`BilledCost`), all charge categories included
   (usage, purchases, taxes, credits, adjustments); the date is `ChargePeriodStart`, the account
   `SubAccountId` (or `BillingAccountId`), the resource `ResourceId`.

   An **AWS Cost and Usage Report** (legacy CUR or CUR 2.0 from AWS Data Exports,
   https://docs.aws.amazon.com/cur/latest/userguide/data-dictionary.html) is uploaded as is, as a
   `.csv` or compressed as `.csv.gz`: the preview shows the **AWS CUR format** badge. The imported
   cost is the unblended cost (`UnblendedCost`), all line item types included; the provider is
   `aws`, the account `UsageAccountId`, the resource `ResourceId`. The `resourceTags/user:*` tags
   of the legacy CUR are kept without the `user:` prefix (CUR 2.0 stores tags in a column whose CSV
   form AWS does not document: they are not read).

   An **Azure Cost Management** "Cost and usage details" export (actual or amortized cost,
   https://learn.microsoft.com/en-us/azure/cost-management-billing/automate/understand-usage-details-fields)
   is uploaded as is, as a `.csv` or `.csv.gz`: the preview shows the **Azure export** badge, with
   "actual cost" or "amortized cost" when the file tells. The imported cost is
   `CostInBillingCurrency` (before credits and taxes); the provider is `azure` (or the `Provider`
   column), the account `SubscriptionId`, the resource `ResourceId`, the tags `Tags` (JSON object).
   For a period, import the actual **or** the amortized export, not both: commitments
   (reservations, savings plans) would be counted twice.

   The **Google Cloud billing export** to BigQuery cannot be downloaded directly as CSV, because it holds
   nested data. The import page gives the query to run in the BigQuery console (**Google Cloud: run one
   of these queries**): put the name of your table in it, run it, then **Save results** as CSV and upload
   that file. The preview shows the **Google Cloud, standard export** (or **detailed**) badge. A new file
   for the same month corrects the revised amounts without creating duplicates; the preview announces
   these corrections and the button becomes **Import and correct**. See also "Read the Google Cloud costs in BigQuery".
2. **Management > FinOps > Import**: choose the entity, upload the file, click **Preview**. The
   preview counts the new, already imported and rejected lines (with the line number and the
   reason); nothing is written yet.
3. Click **Import the new lines**. Importing the same file again creates no duplicate; the log at
   the bottom of the page keeps every import, which can be deleted with its lines.
4. **Management > FinOps > Costs**: the cost of the month in progress, then one table per currency,
   months as rows, providers as columns.
   The orange card counts the resources not yet linked to an asset.
5. **Management > FinOps > Resources**: click a resource marked "Not linked", choose the asset type
   (computer, appliance, network device) and the asset, then **Link**. The computer gets a
   **FinOps** tab with its resources and their cost by month.

### Step 3: Read the cost files without uploading them by hand

GLPI can take the new files by itself from a server folder, an S3 storage (Amazon, MinIO, OVHcloud, Scaleway...)
or an Azure Blob container. The formats and the checks are those of the import by hand.

1. **Setup > Plugins > FinOps**, **Cost sources** tab, **Files read automatically** block: add a folder, an S3
   storage or an Azure container. Choose the entity that receives the costs; you need the right to import in it.
2. Click **Test**: GLPI says how many files it sees and opens the smallest one. Nothing is imported.
3. **Management > FinOps > Import**, **Read now**: the first read shows the result of each file.
4. When the result is right, turn on **costfiles** in **Setup > Automatic actions**. GLPI then reads the new
   files every hour.

**Which export to choose?** The export of a finished month. An export remade every day under a new name can hold
the same costs with revised amounts: they would be counted twice.

**Server folder.** For safety, the allowed folders are written on the server, in `config/local_define.php` of
GLPI:

```php
define('PLUGIN_FINOPS_IMPORT_DIRS', ['/srv/finops']);
```

Without this line, only `files/_plugins/finops/import` is allowed. The account of the web server only needs to
read the files. Symbolic links are not followed.

**Rights to give, and nothing more.**

| Storage | Rights | Official documentation |
|---|---|---|
| S3 | `s3:ListBucket` on the bucket, `s3:GetObject` on its files | [S3 policy examples](https://docs.aws.amazon.com/AmazonS3/latest/userguide/example-policies-s3.html) |
| Azure Blob | **Storage Blob Data Reader** role on the container | [Give access to a container](https://learn.microsoft.com/en-us/azure/storage/blobs/assign-azure-role-data-access) |
| Google Cloud Storage | S3 type, address `storage.googleapis.com`, HMAC key of a service account with the **Storage Object Viewer** role (not tested on a real account) | [HMAC keys](https://docs.cloud.google.com/storage/docs/authentication/hmackeys) |

**What the result of a file says:**

- **Refused**: the reason is written next to it. Replace the file with a corrected version, it will be read.
- **To check**: the file was replaced and lines already imported have changed. Delete the old import in the log,
  then click **Read again**.
- **Already read**: the same content exists under another name, nothing is added.

Good to know:

- A file changed less than two minutes ago waits for the next read: it may still be being copied.
- A read takes at most 50 new files; the others follow at the next read.
- A closed month never changes.
- `.csv` and `.csv.gz` files are read; Parquet is not.

### Step 4: See one total when costs are in several currencies

1. **Setup > Plugins > FinOps**, **Reference currency** field: enter a code, for example `EUR`. When empty, nothing
   is converted.
2. **Management > FinOps > Import**, **Monthly exchange rates** block: enter the rate of each month, or import a CSV
   file. You must be allowed to import costs in the root entity, because the rates serve every entity.
3. **Management > FinOps > Costs** then shows the **Converted total** next to the original amounts, with the rates
   used. So do **Contracts and licenses**, **Application costs** and the **Cost** tab of an application.

**Direction of the rate**: it is the value of 1 unit of the other currency, in your reference currency. If 1 USD is
worth 0.92 EUR and your reference is the euro, enter `0.92`.

Example of a CSV file:

```csv
month,currency,rate,reference_currency
2026-01,USD,0.92,EUR
2026-01,GBP,1.15,EUR
```

The `reference_currency` column is optional: it prevents importing a file made the other way round. If one line is
wrong, nothing is imported.

Good to know:

- A rate is missing? The amount of that month is not converted, it is flagged and the total is marked **partial**.
- Once a month is closed, its rates no longer change. Reopen the month to correct them; a missing rate can be
  added.
- The accounting export, dashboards, budgets and saved views stay in the original currency.

### Step 5: Read the costs of an OVHcloud account

1. On the OVHcloud API of your region (Europe or Canada), create an application and a consumer key
   with only **GET** rights on `/me`, `/me/bill/*` and `/cloud/project/*/usage/*`. The plugin never
   changes anything at OVHcloud.
2. **Setup > Plugins > FinOps**, **Cost sources** tab, **OVHcloud accounts** card: **Add an OVHcloud
   account**, give a name, the entity, the region, the three keys and, if needed, the identifiers of
   the Public Cloud projects (32 characters). The keys are encrypted by GLPI and never shown again;
   to change one, type it again, an empty field keeps it.
3. **Management > FinOps > Import**, **Read from OVHcloud** card: click **Read now**. The bills and
   the consumption of the listed projects come into the costs, like a CSV import. Reading again
   creates no duplicate.
4. If the read fails (keys refused, network, OVHcloud unavailable), nothing is written: the costs
   already read stay, the card shows the reason and the date of the last success.

### Step 6: Read the AWS costs through Cost Explorer

1. In the AWS IAM console, create a user for GLPI only, attach to it a policy that allows only the
   `ce:GetCostAndUsage` action (the template is shown in the card), then create an access key for it.
   The plugin never changes anything at AWS. With the management account of an AWS organisation, the
   costs of all member accounts are read.
2. **Setup > Plugins > FinOps**, **Cost sources** tab, **AWS accounts (Cost Explorer)** card: **Add
   an AWS account**, give a name, the entity, the access key ID, the secret access key, the number of
   months read and the number of paid calls allowed per read. The keys are encrypted by GLPI and
   never shown again; an empty field keeps the key. **Test the connection** checks the key and its
   right with a single call.
3. **Management > FinOps > Import**, **Read from AWS Cost Explorer** card: click **Read now**. The
   daily unblended costs per AWS account and service come into the costs of the `aws` provider, like
   the CUR file. Only the days that AWS marks final are imported; the next read asks only for the
   days not read yet.
4. AWS bills each call to Cost Explorer 0.01 USD, page of results included: the read message gives
   the number of calls made. A month already imported from a CUR file for the same AWS account is
   left out, so that the same costs are not counted twice.
5. Optional: tick **Read by the scheduled task**, then enable the `awscostexplorer` task in **Setup >
   Automatic actions** (disabled when the plugin is installed). It calls AWS only when a new month
   may be final.

### Step 7: Read the Azure costs through the Cost Management API

1. In the Microsoft Entra admin center, **App registrations**: register an application for GLPI
   only, then create a client secret for it (**Certificates & secrets**, **Value** column, shown
   only once). Note the expiry date of the secret.
2. In the Azure portal, on the subscription: **Access control (IAM) > Add role assignment**, role
   **Cost Management Reader**, assigned to this application. This role only allows reading costs:
   the plugin never changes anything in Azure. The Cost Details API covers Enterprise Agreement and
   Microsoft Customer Agreement subscriptions; for the others, import the export file.
3. **Setup > Plugins > FinOps**, **Cost sources** tab, **Azure subscriptions (Cost Management API)**
   card: **Add an Azure subscription**, give a name, the entity, the subscription ID, the directory
   (tenant) ID, the application (client) ID, the secret, the cost read (actual or amortized, the
   same as for the export files), the number of months and the number of calls allowed per read.
   The secret is encrypted by GLPI and never shown again; an empty field keeps it. **Test the
   connection** checks the service principal and its role.
4. **Management > FinOps > Import**, **Read from Azure Cost Management** card: click **Read now**.
   Azure prepares one report per finished month (often in about a minute); if it is not ready yet,
   the message says when to click again, and the report is then fetched without being asked for
   again. The lines arrive with the same columns as the Azure export file.
5. A month is read once it has been over for 5 days, then never asked for again. A month already
   imported from an export file of the same subscription is left out, so as not to count the same
   costs twice.
6. Optional: tick **Read by the scheduled task**, then enable the `azurecostdetails` task in
   **Setup > Automatic actions** (disabled when installed). It calls Azure only for a finished month
   not read yet, or to follow a report being prepared.

### Step 8: Read the Google Cloud costs in BigQuery

1. In the Google Cloud console, **Billing > Billing export**: turn on the **standard** export (costs per
   project and service) or the **detailed** one (cost of each resource) to a BigQuery dataset
   (https://docs.cloud.google.com/billing/docs/how-to/export-data-bigquery-setup). The first data can take
   several hours to arrive; earlier months are not all filled in.
2. Create a **service account** for GLPI only, with just two roles: **BigQuery Data Viewer** on this
   dataset, and **BigQuery Job User** on the project that runs the queries. Create a **JSON** key for it.
3. **Setup > Plugins > FinOps**, **Cost sources** tab, **Google Cloud connections (BigQuery)** card: **Add
   a Google Cloud connection**, give a name, the entity, the full name of the table
   (`project.dataset.gcp_billing_export_v1_...`), the number of months and the volume limit, then paste
   the whole content of the JSON file. The key is encrypted by GLPI and never shown again; an empty field
   keeps it. **Test the connection** checks the key and the rights, and imports nothing. Then delete the
   JSON file from your computer.
4. **Management > FinOps > Import**, **Read from Google Cloud** card: click **Estimate**. Google bills a
   query by the volume it reads (https://cloud.google.com/bigquery/pricing); the estimate is free and
   shows that volume. Then click **Read now**. A read that would exceed the limit (10 GiB at first) is
   refused before it runs, and is not billed.
5. The costs arrive by day, project and service. Credits and discounts are separate negative lines; taxes,
   adjustments and rounding errors are imported too, so that the total matches the invoice. The Google
   labels are kept, with `gcp:credit_type`, `gcp:cost_type` or `gcp:adjustment_type` on these lines.
6. Good to know: the month of a line is the month of its **invoice**, which can differ from the day of use
   (usage at the end of August may be invoiced in September). The monthly tables and the accounting export
   follow the invoice; budgets, anomalies and forecasts follow the day of use, in Pacific time as at
   Google.
7. Google can add late lines afterwards: reading again corrects the amounts already imported, without
   duplicates. A closed month never changes. A month already imported from another source for the same
   project (FOCUS file, other type of export) is left out, so as not to count the same costs twice.

### Step 9: Read generative AI costs (OpenAI, Anthropic)

1. In the console of the provider, an owner of the organization creates an **administration key**
   (Admin keys at OpenAI, Admin API keys at Anthropic). An ordinary API key does not give access to the
   costs. The plugin only calls the cost API: it changes nothing and never reads prompts or answers.
2. **Setup > Plugins > FinOps**, **Cost sources** tab, **Generative AI accounts** card: add an account
   with a name, the entity, the provider, the key and the number of months read. The key is encrypted
   by GLPI and never shown again; an empty field keeps it.
3. **Management > FinOps > Import**, **Read from a generative AI provider** card: click **Read now**.
   The finished days (UTC) arrive with the project or workspace as the account, the model as the
   service and the API key as the resource.
4. **Management > FinOps > Resources**: link each API key or project to a GLPI application. In
   **Allocation**, a rule on the account (project) or on the `api_key_id` tag gives the cost centre.
   Budgets, anomalies and forecasts work as they do for the cloud.
5. Good to know: the providers give identifiers, not names. Some costs have no API key (console use)
   and stay attached to their project. An amount revised by the provider is corrected at the next read,
   except in a closed month. For another provider, import its costs in the FOCUS or CSV format.

### Step 10: Read the Scaleway consumption

1. In the Scaleway console, create an **IAM application** with a policy that only contains the
   `BillingReadOnly` permission set, at Organization level, then an **API key** for this application.
   Note the secret key and the Organization ID.
2. **Setup > Plugins > FinOps**, **Cost sources** tab, **Scaleway accounts** card: add an account with a
   name, the entity, the Organization ID, the secret key and the number of months read. **Test the
   connection** checks the key without importing anything. The key is encrypted by GLPI and never shown
   again; an empty field keeps it. Changing the organization requires entering it again.
3. **Management > FinOps > Import**, **Read from Scaleway** card: click **Read now**. The project arrives
   as the account and the resource, the product category as the service.
4. **Management > FinOps > Resources**: link each project to a GLPI application. In **Allocation**, a rule
   on the account (project) gives the cost centre.
5. Good to know: Scaleway gives one total per month, without a detail per day. The current month is
   corrected at each read; a closed month never changes. Discounts (given as a single total) and taxes are
   not imported: the invoice may differ. These totals are left out of the anomaly detection.

### Step 11: Read a Sangfor HCI platform (SCP)

1. On Sangfor SCP (6.3.0 or later, the console that sees all the nodes), create an operator
   account with only **read** rights on the virtual machines and the hosts. The plugin never
   starts, stops or changes anything. A single aSV node, without SCP, is not read yet.
2. **Setup > Plugins > FinOps**, **Cost sources** tab, **Sangfor SCP platforms** card: **Add a
   Sangfor SCP platform**, give a name, the entity, the address (`https://scp.example.org`, no
   path), the user name and the password (encrypted by GLPI, never shown again). Leave **Accept a
   self-signed certificate** unticked, unless SCP keeps its factory certificate: installing the
   authority of the certificate on the GLPI server is safer.
3. Fill in the **price grid** (per month: one vCPU, 1 GB of memory, 1 GB of disk) to get a cost,
   or leave 0 for a plain inventory. vCPU and memory count only when the machine is not powered
   off; the disk always counts.
4. **Management > FinOps > Import**, **Read from Sangfor SCP** card: **Read now**. The inventory
   page opens: nodes, machines, allocations and cost of the month. Reading again creates no
   duplicate; the cost of a month is set by its first read.
5. In the **Asset in GLPI** column, check the proposed computer (same UUID or same name) and click
   **Link**. Without a proposal, **Choose an asset** opens the resources page.
6. If the read fails (login refused, certificate, network), nothing is written: the inventory and
   the costs already read stay, the card shows the reason and the date of the last success.

### Step 12: Cost the on-premises virtualization (Proxmox VE, Hyper-V, VMware vSphere)

The plugin reads the virtual machines and their allocations (vCPU, memory, disk), then computes their
cost from your prices. It never starts, stops or changes anything.

1. **Setup > Plugins > FinOps**, **Cost sources** tab, **On-premises virtualization** card: add a
   platform with a name, an entity and a **price grid per month** (one vCPU, 1 GB of memory, 1 GB of
   disk). An empty field is a missing price: the machines that need it are reported and get no cost.
   Write 0 for what is free.
   - **Proxmox VE**: an API token with the **PVEAuditor** role (the `pveum` commands are on the screen).
     Virtual machines and LXC containers are read, templates are not.
   - **VMware vSphere** (vCenter 7.0 or later): an account with the predefined role **Read-only**. The
     vCenter API does not say which machines are templates: if the inventory shows some, remove the read
     right of the account on them, or import the CSV file of the PowerCLI command, which leaves them out.
   - **Hyper-V**: no account. A CSV file is imported (step 3).
2. Click **Test the connection**. The login and the secret are encrypted by GLPI and never shown again;
   changing the address requires entering them again. Leave **Accept a self-signed certificate** off if
   you can: installing the authority of the certificate on the GLPI server is safer.
3. **Management > FinOps > Import**, **Read the on-premises virtualization** card:
   - **Read now** for Proxmox VE and vSphere;
   - for Hyper-V, open **PowerShell command that makes the CSV file**, run it on each host as
     administrator, then choose the file and **Import the file**. The cost is that of the day the command
     was run. The memory counted is the startup memory.
4. For a cost **every day**, tick **Read it every day** and enable the automatic action `virtplatforms`
   (**Setup > Automatic actions**, disabled at first). For a CSV file, schedule the command and import one
   file per day.
5. In the inventory, check the machines **without a cost** and the **days without a cost**, then link each
   machine to the computer proposed (same UUID, otherwise same name).
6. If needed, set **prices per host or cluster** (card of step 1): the host comes first, then the cluster,
   then the platform.

**Computation rules**

- Cost of a day = allocations x monthly prices / number of days in the month. One line per machine and per day read.
- A machine powered off, saved or suspended when it is read only costs its disk.
- A day without a reading has no cost: it is listed, never estimated.
- Reading the same day again corrects the amounts without duplicates; a closed month does not change.

**Do not count twice**: the plugin does not add the purchase price of the hosts, so their amortization
belongs in your prices. Leave out the support contracts and the licenses already counted in **Contracts
and licenses**. If a Kubernetes cluster read by OpenCost runs on these machines, keep the choice "only
split them" for it.

### Step 13: Read the OUTSCALE consumption

1. At OUTSCALE, create an **EIM user** whose policy only allows the `api:ReadConsumptionAccount` action, then
   an **access key** for this user
   ([OUTSCALE guide](https://docs.outscale.com/en/userguide/Tutorial-Getting-Your-Consumption-Using-an-EIM-User.html)).
   Note the access key ID, the secret key and the region of the account.
2. **Setup > Plugins > FinOps**, **Cost sources** tab, **OUTSCALE accounts** card: add an account with a
   name, the entity, the region, the two keys and the number of months read. For a paying account, **Also
   read the linked accounts** adds their consumption. **Test the connection** checks the key without
   importing anything. The keys are encrypted by GLPI and never shown again; empty fields keep them. Changing
   the region requires entering them again.
3. **Management > FinOps > Import**, **Read from OUTSCALE** card: click **Read now**. The OUTSCALE account
   number arrives as the account, the service (`TinaOS-FCU`, `TinaOS-OSU`...) as the service, and the virtual
   machine or volume as the resource.
4. **Management > FinOps > Resources**: link each resource to its asset or application.
5. Good to know: the read stops at yesterday and gives one total per month and resource, without a detail
   per day; these totals are left out of the anomaly detection. The current month is corrected at each read;
   a closed month never changes. If OUTSCALE has not computed the last days yet, the read stops at the last
   available day and says so.
6. Prices: only the prices and the currency given by OUTSCALE are used. A line without a price is counted
   and left out, never estimated; without a currency, nothing is imported. OUTSCALE gives these amounts for
   information: only the invoice is binding. For a missing amount, import the invoice figures with the
   **generic CSV** format.
7. This source follows the official OUTSCALE documentation; it has **not been tried with a real account
   yet**. Compare the first month read with the invoice, and report any difference on GitHub.

### Step 14: Split the cost of a Kubernetes cluster (OpenCost)

[OpenCost](https://opencost.io) is a free tool installed in the cluster. It computes what each
namespace and workload costs. The plugin only reads its
[`/allocation` API](https://opencost.io/docs/integrations/api); it never writes to the cluster.

1. Publish the OpenCost API (port 9003) over **https**, behind an ingress or a reverse proxy, because
   OpenCost has neither HTTPS nor a password. Limit the access to the GLPI server, or ask for a
   "Bearer" token in the proxy.
2. **Setup > Plugins > FinOps**, **Cost sources** tab, **Kubernetes clusters (OpenCost)** card:
   **Add a Kubernetes cluster**. Give a name, the entity that already receives the cost of the nodes,
   the address, the token if needed, and the **currency of OpenCost** (the one of its price settings:
   OpenCost does not send it).
3. Answer **How is this cluster billed?** so that the same cost is never counted twice:
   - **Its nodes are already in the imported costs** (default choice): the cost of the nodes, from AWS,
     Azure, OVHcloud, Sangfor or a file, is split between the namespaces. No total changes. In **Costs
     that pay for the nodes**, choose the provider, account, service or tag (`key=value`) to split.
     Without it, only the estimate is shown.
   - **It is billed nowhere else** (your own servers, for example): its costs are added to the totals,
     once each month is over.
4. **Management > FinOps > Import**, **Read from OpenCost (Kubernetes)** card: **Read now**. Only
   finished days (UTC) are read, once each: reading again creates no duplicate.
5. The page of the cluster shows, per namespace and workload, the cost according to OpenCost and the
   share of the billed cost. **Idle capacity** (paid, but used by no workload) has its own line; a
   setting shares it between the namespaces.
6. **Application in GLPI** column: an application with the same name as the namespace is proposed (the
   Docker Inventory plugin creates one per namespace). Click **Link**. The FinOps tab of the
   application then shows its share of the cluster.
7. **Management > FinOps > Allocation**: the **Tag** axis with the key `namespace` shows the cost of the
   nodes split between the namespaces.

Prometheus only keeps 15 days by default. To lose no day, tick **Scheduled read** and enable the
**opencostallocation** automatic action (Setup > Automatic actions).

Good to know:

- A failed read keeps the days already read; the next one continues from there.
- Changing the answer of step 3 computes the months that are not closed again. A closed month no longer
  changes.
- Deleting a cluster keeps the cost lines already added to the totals. Before adding it again, delete
  its imports in **Management > FinOps > Import**, otherwise its costs would count twice.

### Step 15: Know the cost of containerized services

You need the **Docker Inventory** plugin (0.33.0 or later), active, and a profile that can read its services. FinOps reads
its tables, writes nothing in them and opens no connection to Portainer, Kubernetes or Proxmox.

1. In Docker Inventory, import the services. Each host is matched with the GLPI computer of the same name. To value the
   oversizing, tick the option that measures usage on the connection.
2. In FinOps, **Resources** tab, link the billed resource of each host to this computer.
3. **Management > FinOps > Costs**, **Containerized services** button: choose a complete month. The page gives the cost
   of each service, its oversized part, then the hosts and what is not reserved on them.
4. Read **Services without a known cost**: the reason says what to fix (host without a cost, unknown size, no
   reservation...).

**Calculation rules**

- Share of a service = processor and memory reservations x running instances / size of the host. Without a reservation,
  its limit is used, as in Docker Inventory.
- Size of the host: the billed one for an on-premises machine, otherwise the processors (cores) and memory of the
  computer in GLPI.
- On-premises machine: processor, memory and disk are separated with the current prices; the disk is not divided. Other
  host, or missing price: half for the processor, half for the memory.
- If the reservations exceed the size of the host, its cost is divided in proportion, and never exceeded.
- A host read by several connections is divided only once.

Example: a host with 4 cores and 16 GB costs 120 € per month. A service that reserves 1 core and 2 GB costs
60 x 1/4 + 60 x 2/16 = 22.50 € on it.

**Good to know**: this cost is already in the imported costs, it is not added to any total. The reservations of the last
inventory are applied to the chosen month. Reducing a reservation only lowers the bill if the host is then reduced. A
Proxmox VE LXC container is a machine with its own cost: it is not listed here.

### Step 16: Read the carbon footprint next to the costs

Off by default. FinOps shows emissions in kg CO2e: the **provider figures**, imported from a file, and, if you want, an
**estimate** for the rest. The two are never added together.

1. **Setup > Plugins > FinOps**, **General** tab, **Carbon footprint** card: tick **Show the carbon footprint**. To
   estimate the costs without a provider figure, choose a **factor set**. Save.
2. Produce the file of the provider:
   - **AWS**: Billing and Cost Management console > **Data Exports**, standard export of the **Carbon emissions** table,
     all columns, CSV format
     ([documentation](https://docs.aws.amazon.com/cur/latest/userguide/carbon-emissions-columns.html)).
   - **Azure**: **ItemDetailsReport**, **Resource** category, scopes 1, 2 and 3, for a single month, with the API or the
     script of Microsoft
     ([documentation](https://learn.microsoft.com/en-us/azure/carbon-optimization/tutorial-export-python)). The CSV file
     of the portal is not read.
   - **Google Cloud**: **Carbon Footprint** export to BigQuery, then the table in JSON (one object per line) or the
     result of the query published by Google
     ([documentation](https://docs.cloud.google.com/carbon-footprint/docs/export)).
3. **Management > FinOps > Import**, **Import a carbon file** button: choose the entity that holds the costs, upload the
   file, check the preview, confirm. For Azure, also give the month and confirm the scopes: the report does not say
   them.
4. **Management > FinOps > Costs**, **Carbon** button: choose the detail (month, provider, service, region, application)
   and the period. Read the share of **costs without carbon data** first.

**How to read the figures**

| Column | Where it comes from |
|---|---|
| Provider figure | calculated by AWS, Azure or Google Cloud, scopes 1, 2 and 3 of the provider (your scope 3) |
| Estimated figure | amount spent x factor: an order of magnitude, not a measure |
| Cost without carbon data | neither of them; the reason is given below the table |

- **Market-based** takes into account the electricity contracts of the provider, **location-based** uses the average
  electricity of the place. These are two views of the same emissions: do not add them.
- An account present in the provider file is never estimated.
- By application, the figure of the resource itself is used (Azure). AWS and Google Cloud give none: the total of the
  account is shared by cost and becomes an estimate.
- On-premises machines are not estimated with the supplied set. For computers, monitors and network equipment, see the
  Carbon plugin of GLPI.

**Factor sets.** The supplied set is a United States average for hosting (EPA, version 1.3.0, public domain): 0.093 kg
CO2e per 2022 dollar. It knows neither the region nor the service. A cost in euros needs the dollar rate of that month
(step 4). Example: €300 at 1 USD = €0.90 is 333.33 USD, that is 31 kg CO2e. For a factor
closer to your case, add your own set in the same card, with its source and its license.

**Good to know**: providers publish their figures several weeks late and correct them. Importing the file again corrects
the open months; a closed month must be reopened.

### Step 17: Check mandatory tags and owners

1. **Setup > Plugins > FinOps**, **General** tab: enter the **mandatory tags** separated by commas
   (by default `owner, cost-center, env`) and the **owner tag** (by default `owner`), then
   **Save**. An empty field turns the check off.
2. Import a cost file whose `tags` column carries these tags (fictitious data):

   ```csv
   date,provider,account,service,resource,cost,currency,tags
   2026-10-01,aws,123456789012,Amazon EC2,i-0demo01,12.40,USD,owner=a.martin;cost-center=CC42;env=prod
   2026-10-01,aws,123456789012,Amazon S3,bucket-demo,1.10,USD,env=dev
   ```

3. **Management > FinOps > Resources**: the **Mandatory tags** card gives the compliance rate, then
   the detail by provider and by account. The owner is shown in green when its value is the login
   or email of a GLPI user, in orange otherwise, in red when the tag is missing.
4. Turn on **Tagging to fix only** to list the resources to rework. Tags are fixed on the provider
   side: they are read again at the next import.

### Step 18: Confirm the proposed links to GLPI assets

1. **Setup > Plugins > FinOps**, **General** tab: the **Matching rules for assets** field gives the
   order of the rules (by default `instance_id, vm_uuid, serial, name, glpi_id_tag`). Removing a rule
   turns it off; an empty field turns the proposals off.
2. Create in GLPI a test computer whose **serial number** is `SN-DEMO-01`, then import a cost file
   (fictitious data):

   ```csv
   date,provider,account,service,resource,cost,currency,tags
   2026-10-01,ovhcloud,projet-demo,Public Cloud,SN-DEMO-01,3.10,EUR,
   2026-10-01,aws,123456789012,Amazon EC2,i-0demo02,12.40,USD,glpi_id=Computer:12
   ```

3. **Management > FinOps > Resources**: the resources not linked yet show **Proposed:** and the asset
   found, with the rule (**Found by: Serial number**). "Several assets match" flags an ambiguous
   rule: link that resource by hand.
4. Check the right proposals (the box in the header checks them all), then
   **Link the checked resources to the proposed assets**. For a single resource: open it, check the
   asset with **Open the proposed asset**, then **Confirm the proposal**.
5. The **Resources not linked to an asset** card of the Costs page shows what is left to do.

### Step 19: Add to GLPI the billed machines it does not know

1. **Management > FinOps > Resources**, **Machines missing from GLPI** button. The page lists the virtual
   machines seen in the costs of the last 45 days with no linked asset and no asset that looks like them.
   When an asset looks like them, they are still to be linked from the Resources page.
2. A machine is recognized by the identifier format of its provider: AWS EC2, Azure, Google Cloud,
   OVHcloud, OUTSCALE, Sangfor, Proxmox VE, Hyper-V and vSphere. A reading that only gives costs per service
   (AWS Cost Explorer) or per project (Scaleway) names no machine: import the detailed export (CUR for AWS).
3. Check the machines to add, choose their status and type, then **Create the checked computers**. Each
   computer is created in the entity of its resource and linked to its costs (**FinOps** tab). The update
   right of the plugin and the right to create a computer are required.
4. If the GLPI agent inventories the same machine later, the import rules of GLPI decide whether it
   completes this computer or creates another one.

### Step 20: Follow a budget and be warned before it is exceeded

1. **Setup > Plugins > FinOps**, **General** tab: the **Default warning threshold** (80 %) and
   **Default exceeded threshold** (100 %) fields are proposed for every new budget; the **Cost center
   tag** (`cost-center`) is used by the budgets with a cost center scope.
2. Import a cost file (fictitious data) dated in the current month, for example ten days at 10 EUR:

   ```csv
   date,provider,account,service,resource,cost,currency,tags
   2026-11-01,ovhcloud,projet-demo,Public Cloud,vm-web-01,10,EUR,cost-center=MKT;env=prod
   2026-11-02,ovhcloud,projet-demo,Public Cloud,vm-web-01,10,EUR,cost-center=MKT;env=prod
   ```

3. **Management > FinOps > Budgets**, **New budget**: name, amount and currency, **Period** (monthly,
   quarterly, yearly) and **Scope** (whole entity, one provider, one account, one cost center or a
   `key=value` tag). The **Scope value** (`ovhcloud`, `projet-demo`, `MKT` or `env=prod`) is picked
   among those of the imported costs; another one can be typed. The **More settings** block holds the
   entity, the thresholds, the **Budget owner**, who receives the alerts, and an optional **GLPI
   budget**, which links this follow-up to the
   envelope of Management > Budgets, which gets a FinOps tab.
4. For the current period, the list shows the **consumed** amount, the **projection** at the end of
   the period (the observed daily rate extended to the whole period) and the **status**: within
   budget, at risk (projection above the budget), warning threshold reached, exceeded. The **Exceeded
   budgets** and **Budgets at risk** cards filter the list; the Costs page repeats them.
5. Alerts go through the GLPI notifications: **Setup > Notifications**, template "FinOps - Budget
   alert" and three notifications (threshold reached, exceeded, projection above), targets
   **Administrator** and **Budget owner**. The **budgetalerts** automatic action (Setup > Automatic
   actions) checks every day; **Check now** does the same at once. An alert is sent once per budget,
   per period and per level; the **Alert history** of the budget keeps them.
6. To handle an overspend, open the budget: the **Create a ticket** button (budget exceeded, at its
   warning threshold or at risk) or the one on a line of the **Alert history** creates a prefilled
   ticket (period, amount, consumed, projection, link to the budget) and opens it so that you can
   complete it. Nothing is created without this click. The **Tickets of this budget** section lists
   them and the ticket gets a **FinOps** tab that leads back to the budget. A ticket still open for
   the same period is reused instead of creating a second one.

### Step 21: Follow the purchase orders and what is really left on a budget

The data of this example is fictitious. You need a supplier (Management > Suppliers) and a budget in
Management > Budgets with an amount and dates, for example "IT" with 10,000 EUR for the year.

1. **Setup > Plugins > FinOps**, **Purchases** tab: turn on **Use purchase orders**, choose the
   **Amounts compared with the budgets** (excluding or including tax, as in your budgets) and save.
2. **Management > FinOps > Budgets**, **Purchase orders** button, then **New order**: what is ordered, the
   number of the purchase order, the supplier and the **Budget charged**. **Create the draft**.
3. Under **Order lines**, add "14-inch laptop", asset type **Computer**, quantity 5, unit price 1000,
   tax 20, then **Add the line**. The **Budget** box tells what will be left once the order is approved.
   Attach the quote in the **Documents** tab.
4. Optional: **Create the purchase request (ticket)** opens a GLPI ticket. Choose the approver in the
   Approvals tab of this ticket; the order can be approved once the request is granted.
5. **Approve the order**: 5,000 EUR become a **Committed amount** and the **Available** amount of the budget
   drops accordingly. Nothing is sent to the supplier; **Mark as sent to the supplier** records the sending.
6. On delivery, **Receipts** tab: **In this delivery** already offers the quantity left to receive;
   set it to 2, enter the delivery note number, then **Record the receipt**. GLPI then offers to create
   the 2 computers: check the name, paste the serial numbers, **Create the records**. The supplier, price and order number are copied to their Management tab.
7. When the invoice arrives, **Invoices** tab: number, date and amounts. The screen compares what is
   ordered, received and invoiced. The invoiced amount leaves the committed amount and joins the **Spent**
   amount: it is never counted twice.
8. When nothing more is expected, **Settle the order**: what is not invoiced is given back to the budget.
9. The **Purchase orders** list can be filtered (drafts, in progress, late deliveries) and exported to CSV:
   orders, lines or invoices. The **FinOps** tab of the GLPI budget and the **Purchase orders** tab of the
   supplier show the same orders.

For a cloud purchase whose costs FinOps already imports, turn on **Already in the imported costs** on the
order: it is followed, but not counted a second time. A FinOps budget exceeded by the sum of the spent and
committed amounts triggers the **Budget exceeded by the purchase orders** alert (Setup > Notifications).

### Step 22: Estimate the cost of a request before deploying it

The data in this example is made up. The estimate is made on a ticket, a change or a project. It stays an
estimate: it is never added to the costs, to the committed amounts or to the budgets.

1. **Setup > Plugins > FinOps**, **Purchases** tab: turn on **Use estimates** and save. **Allow the
   Azure public prices** is a separate, optional choice.
2. Open the ticket "New payroll server", **FinOps estimate** tab.
3. Under **Add a resource**: "Payroll licence", unit price 120.50, price per **Month**, then **Add to the
   estimate**. For a price per hour, also give the hours per month: 730 for a machine that is always on, about 200
   for office hours.
4. Azure server: under **Look up an Azure public price**, enter the region `westeurope` and the size
   `Standard_D2s_v5`, then **Look up the price**. Only the region, the size and the currency go to Microsoft.
   Choose the right line (with or without Windows), then **Add to the estimate**. If Azure does not publish this
   price, the screen says so and nothing is added.
5. Server on your premises: under **On-premises virtual machine**, choose the platform and enter the vCPU, memory
   and disk. The price comes from the price list of this platform (Management > FinOps, virtualization).
6. Terraform project: produce a file with Infracost on your computer or in your integration pipeline, with one of
   the two commands shown on screen, then import it under **Import an Infracost file**. A new file replaces the
   lines of the previous one and keeps the others.
7. **Budget concerned**: choose a budget, then **Compare with this budget**. The screen shows what would be left.
   A monthly FinOps budget is compared with one month of the estimate, a yearly budget with 12 months.
8. A **This estimate is too low** banner points out the unknown or incomplete prices: complete them with the
   pencil of the line.
9. **Export the estimate (CSV)** to attach it to an approval.

For a project, open **Tools > Projects**, the project "New site", **FinOps estimate** tab: steps 3 to 9 are the same.
The **Project with its tickets and changes** box appears as soon as a ticket or a change linked to the project, or a
ticket linked to one of its tasks, has an estimate:

- each one counts once, even when it is linked to both the project and a task;
- do not enter the same resource in the project and in one of its tickets: it would count twice;
- **Partial total**: your profile cannot read some of the linked tickets or changes, their amounts are missing;
- the budget concerned and the CSV export cover the lines of the project only; sub-projects are not included.

A project template has no estimate. A project in the trash keeps its own, read only.

After the deployment, link the new server to the ticket, the change or the project in its **Items** tab. As soon as
FinOps has imported a full month of costs for it, the tab compares the estimate with the actual cost.

The public prices ignore your discounts, reservations and licences already paid for. For AWS and Google Cloud,
enter the price by hand or import an Infracost file.

### Step 23: Follow the cost of a user, a computer or a ticket

1. Open **Management > FinOps > Costs**, then **Unit costs**, and click **New metric**.
2. Give a name ("Cloud per user"), the unit and the costs to divide (whole entity, provider,
   account, cost center or tag); the known values are offered. The currency, the entity and the alerts
   are under **More settings**.
3. Choose where the monthly values come from:
   - **typed in or CSV file** (`month;value`, for example `2026-01;250`) for customers or transactions;
   - **GLPI**: active users, computers, tickets solved in the month or results of a saved search.
     Users, computers and searches are counted as they are today: the history builds up month after
     month. Tickets can be counted again for the last 12 months.
4. Read the table: cost, value, unit cost and change. A month without a value, at zero or without
   imported cost shows **Not computable** and the reason.
5. Optional: under **More settings**, give a maximum unit cost or an increase in % to be alerted (automatic action
   `unitcostalerts`, template in Setup > Notifications).

The figures are only shown to people who see all the entities of the metric.

### Step 24: Allocate the costs and prepare the chargeback statements

1. **Setup > Plugins > FinOps**, **General** tab: the **Default allocation key** (pro rata of the
   direct costs) is proposed for every new chargeback rule; the **Cost center tag** (`cost-center`)
   names the cost center of a line.
2. Import a cost file (fictitious data) with tags:

   ```csv
   date,provider,account,service,resource,cost,currency,tags
   2026-10-03,ovhcloud,demo-project,Public Cloud,vm-shop-01,300,EUR,cost-center=CC-SALES;app=shop
   2026-10-04,ovhcloud,demo-project,Object Storage,blog-storage,100,EUR,cost-center=CC-COM;app=blog
   2026-10-05,ovhcloud,demo-project,Network,shared-network,40,EUR,
   2026-10-06,support-demo,contract-1,Support,support,60,EUR,cost-center=CC-SHARED
   ```

3. **Management > FinOps > Allocation**: choose the months (**From**, **To**) and **Allocated by**
   (GLPI entity, cost center, tag with its **Tag key** such as `app`, service, provider or account),
   then **Show**. The **showback** statement gives the cost and share of each recipient; the
   **Unallocated** line shows the costs that do not carry the value (here the 40 EUR of untagged
   network). **Export CSV** downloads the statement.
4. **New chargeback rule**: name, entity (and child entities), **Recipients** (for example Cost
   center), **Shared costs** (the unallocated costs are always shared; you can add a cost center such
   as `CC-SHARED` or a tag `shared=yes`) and **Allocation key**: direct, pro rata of the direct costs,
   equal parts or manual key (one `CC-SALES=60` line per recipient, 100 % at most).
5. Open the rule in the list: the **Chargeback statement** of the period gives, for each recipient,
   the direct costs, the share of the shared costs and the total. With the example and pro rata, the
   100 EUR shared (40 of network and 60 of support) go 75 EUR to CC-SALES and 25 EUR to CC-COM.
   Whatever is not spread stays shown as **Unallocated**. The statement is exported in CSV to be
   sent: nothing is booked in GLPI.

### Step 25: Fill in or group the tags with your own rules

When the tags of the provider are missing or written in several ways (`prod`, `PRD`, `Production`), a
**virtual tag** gives the right value in the plugin. Nothing changes at the provider, nor in the imported
costs.

1. **Management > FinOps > Allocation**, button **Virtual tags**, then **New virtual tag**. This needs the
   **Link resources to assets, manage budgets** right.
2. **Tag name**: for example `environment`. With the name of a provider tag, it replaces that tag in the
   plugin. With the name of the cost center tag (`cost-center`), it sets the cost center.
3. **Rules, in order**: choose a field (provider, account, service, region, resource, provider tag, or
   name, group and location of the linked asset), a comparison, then the value. Example: **Provider tag**
   `env` **is one of** `prod; PRD; production`, then assign `Production`. The first rule that fits wins;
   change its **Order** number to move it.
4. **When no rule fits**: leave the cost **unallocated** (proposed choice), keep the provider tag of the
   same name, or use a default value.
5. **Preview, without saving**: for the chosen months, the table gives the lines and the amount taken by
   each rule, then what stays unallocated. The total is always the one of the imported costs.
6. **Save**. The link **Show the costs allocated by this tag** opens the allocation.

The virtual tag then works like any other tag: allocation and chargeback statements, budgets, accounting
export, cost center of the support costs. The **Resources** page says how many resources it completes for
the mandatory tags.

Good to know:

- The tag acts in its entity and, if you ask for it, in the child entities. A child entity can have its
  own tag with the same name: it wins there.
- **A closed month keeps its figures**: its rules are kept when it is closed. A month closed before the tag
  was created keeps the provider tags. Reopening the month applies the current rules.
- The region is read from the files imported from this version on (CSV with a `region` column, FOCUS, AWS,
  Azure). Costs already imported have no region and are not modified.

### Step 26: Find the under-used resources (zombie VMs)

1. **Setup > Plugins > FinOps**, **General** tab: **Low CPU threshold** (5 %), **Observation
   window** (14 days) and **Estimated saving of a smaller size** (50 % of the monthly cost) tune the
   findings.
2. The plugin only reads costs: it only finds what the imported data shows. The Sangfor SCP reading
   gives the power state of the VMs on its own (`power`). A CSV file can add, in its `tags` column,
   the state (`power=off`), the attachment of a disk or an IP address (`attached=no`), the consumed
   quantity (`usage=0`) or the average CPU usage of the day in % (`cpu_avg=1.5`). Example
   (fictitious data), dated from the last days:

   ```csv
   date,provider,account,service,resource,cost,currency,tags
   2026-11-01,demo-cloud,demo-account,Compute,forgotten-vm,3,EUR,power=off;owner=jdoe
   2026-11-01,demo-cloud,demo-account,Block storage,free-disk,1,EUR,attached=no
   2026-11-01,demo-cloud,demo-account,Compute,quiet-vm,4,EUR,cpu_avg=1.5
   ```

3. **Management > FinOps > Optimization**: the cards give the **Findings to review**, the
   **Estimated monthly saving** and the **Justified findings**. The **What your data can measure**
   block, to open below the list, tells, for each finding (stopped but still billed, unattached disk, reserved IP address not
   in use, billed without usage, low CPU usage), how many resources carry the data, or **Not
   measurable: no data**; it also lists what the current sources never measure (memory, network,
   CPU of the Sangfor VMs, state of the OVHcloud resources).
4. Each line gives the resource (link to its page), the evidence of the finding, the **monthly
   cost** (last known month), the **estimated saving** and the proposed action. The plugin never
   stops or deletes anything.
5. **Create a ticket** creates, on this click only, a prefilled ticket in the entity of the
   resource, with the owner (`owner` tag) as observer, and opens it to be completed. The ticket gets
   a **FinOps optimization** tab that leads back to the resource; while it is open, the line offers
   **Open the ticket** instead of creating a second one.
6. A resource kept on purpose (standby machine, archive): **Mark as justified**, with the reason and
   a **Review date**. The finding moves to **Justified findings** until that date, then comes back
   in the list with the **Review due** badge. **Remove the justification** puts it back to review at
   once.
7. **Be alerted**: **Setup > Plugins > FinOps**, **General** tab, **Alert on new under-used resources**
   (off by default). At most one notification per entity and per day, with the new findings and the AWS,
   Azure and Google Cloud recommendations to review on an existing resource. Each finding is reported once. Recipients and
   template: **Setup > Notifications**, "FinOps - Under-used resources".

### Step 27: Read the savings recommendations of Azure Advisor and AWS Cost Optimization Hub

1. Prerequisite: an AWS account (chapter "Read the AWS costs through Cost Explorer") or an Azure
   subscription (chapter "Read the Azure costs through the Cost Management API") already set. On
   AWS, enable **Cost Optimization Hub** in the AWS Billing and Cost Management console (no extra
   charge) and add the `cost-optimization-hub:ListRecommendations` action to the IAM policy of the
   key. On Azure, the **Cost Management Reader** role already given is enough.
2. **Setup > Plugins > FinOps**, tab **Cost sources**: edit the account or the subscription, tick
   **Also read the savings recommendations**, then **Save**.
3. **Management > FinOps > Optimization**, button **Provider recommendations**. The block **Where
   the recommendations come from** lists the ticked accounts; **Read the recommendations** queries
   the provider, read only, and shows the result (new, updated, no longer proposed). For a daily
   read, enable the `providerrecommendations` task in **Setup > Automatic actions**.
4. The cards give the **Identified** and **Achieved monthly savings**, one line per currency, and
   the number of recommendations to review. Each line shows the resource (link to its FinOps record
   and to the linked GLPI asset when they are known), the recommendation (current state, then
   target), the estimated monthly saving and the status at the provider.
5. **Change the status**: **Accepted** when the team will make the change, **Dismissed** with a
   required reason (fictitious example: "one-year commitment refused"). An accepted recommendation
   that the provider no longer proposes after a read becomes **Achieved** and counts in the achieved
   savings; a recommendation not accepted that disappears becomes **No longer proposed**.
6. **Create a ticket** creates, on this click only, a prefilled ticket (resource, recommendation,
   saving) and opens it to be completed; the line then offers **Open the ticket**.
7. GLPI dashboard: add the card **FinOps: identified and achieved savings (provider
   recommendations)**. The plugin never applies, postpones or dismisses anything at the provider.

### Step 28: Find the idle or oversized virtual machines of Google Cloud

Google points out, free of charge, the virtual machines that are no longer used and those that are too large.
The plugin can read these recommendations. It only reads: it never stops or changes a machine. Reading is
off by default.

1. Prerequisite: a Google Cloud connection already set (chapter "Read the Google Cloud costs in BigQuery").
2. In Google Cloud, choose the **project where the service account was created** and enable the
   **Recommender API** (https://docs.cloud.google.com/recommender/docs/enabling).
3. On **each project to check**, **IAM** menu, give the service account one more role: **Compute
   Recommender Viewer** (`roles/recommender.computeViewer`,
   https://docs.cloud.google.com/iam/docs/roles-permissions/recommender). It is a read-only role. Do not give
   Editor or Admin.
4. **Setup > Plugins > FinOps**, tab **Cost sources**, card **Google Cloud connections (BigQuery)**: open
   **Edit**, tick **Also read the savings recommendations**, then fill in if needed:
   - **Zones to check**: for example `europe-west1-b, europe-west9-a`. Empty: the zones of the machines found
     in the costs of the last 45 days. This needs a **detailed** billing export; with a standard export, enter
     the zones;
   - **Projects to check**: empty, the projects of these machines or, when zones are entered, the project of
     the service account. Changing this list requires pasting the key again.
5. **Management > FinOps > Optimization**, button **Provider recommendations**, then **Read the
   recommendations** on the line of the connection. The follow-up is the same as for AWS and Azure (previous
   chapter): accepted, dismissed with a reason, proposed ticket. The alert on under-used resources takes them
   into account.
6. If the read fails, the message says what to correct, with the project and zone concerned:
   - the service account may not read: do step 3 again on this project;
   - the Recommender API is not enabled: do step 2 again, then wait a few minutes;
   - unknown project or zone: correct how they are written in the settings;
   - number of reads reached: without a support plan, Google allows 100 per day and per organization
     (https://docs.cloud.google.com/recommender/quotas). The plugin makes at least two per zone, and at most 45
     per read, for at most 20 zones. Wait until the next day or shorten the list.
7. Good to know:
   - Google computes these recommendations once a day, over 14 days for an idle machine
     (https://docs.cloud.google.com/compute/docs/instances/idle-vm-recommendations-overview) and over 8 days
     for an oversized one
     (https://docs.cloud.google.com/compute/docs/instances/apply-machine-type-recommendations-for-instances).
     Some machines get none (with GPUs, with local SSDs, managed by GKE);
   - the saving is the one Google estimates, in the currency it gives, brought to 30 days. A stopped machine
     still pays for its disks;
   - the same machine can be proposed for stopping and for resizing: the total only counts the larger of the
     two savings;
   - advice to enlarge a machine is not kept: it is not a saving.

### Step 29: Find the Microsoft 365 licenses paid for and not used

1. In the Microsoft Entra admin center, **App registrations**: register an application for GLPI only,
   then create a client secret for it (**Certificates & secrets**, **Value** column, shown only once).
   Note the expiry date of the secret.
2. **API permissions > Add a permission > Microsoft Graph > Application permissions**, then **Grant
   admin consent**. Both permissions only allow reading:
   - `LicenseAssignment.Read.All`, the only required one: licenses bought, assigned and suspended;
   - `User.Read.All`, **optional**: licenses still assigned to disabled accounts. It lets the
     application read the user profiles; grant it only if this figure is useful to you.
3. **Setup > Plugins > FinOps**, **Cost sources** tab, **Microsoft 365 licenses (Microsoft Graph)**
   card: **Add a Microsoft 365 tenant**. Give a name, the entity, the directory (tenant) ID, the
   application (client) ID and the secret. Tick **Also count the licenses of disabled accounts** only
   with the second permission. **Test the connection**.
4. **Management > FinOps > Optimization**, **Microsoft 365 licenses** button, then **Read the
   licenses**. A table shows, for each product, the licenses bought, assigned, available and suspended.
   A figure Microsoft did not give is shown as **Not verified**, never as zero.
5. **Give the price** of each product: enter it as on your invoice (per month or per year), or take it
   from a GLPI contract. With a contract, its cost lines in progress, which have a start date and an end
   date, are brought to one month then divided by the number of licenses bought. The contract must cover
   this product only.
6. The page shows the estimated monthly saving, one line per currency. It is obtained only if your
   organization buys fewer licenses at the next renewal.
7. **Create a ticket** creates, on this click only, a pre-filled review ticket. **Follow the decisions**
   opens the recommendations: accept them, or dismiss them with a reason (fictitious example: "licenses
   kept for the January hires").

Good to know:

- The plugin never removes a license and never changes an account.
- It only stores numbers: no name, no address, no list of accounts.
- These amounts are **not added to the cost totals**: your Microsoft invoice may already be imported,
  and the same license would be counted twice.
- A disabled account may keep its license on purpose (notice period, shared mailbox): check before
  acting.
- For a daily read, tick **Read by the scheduled task**, then enable the `m365licenses` task in **Setup >
  Automatic actions**.
- Only the worldwide Microsoft service is read (`login.microsoftonline.com` and `graph.microsoft.com`),
  not the national clouds.

### Step 30: Spot sudden cost increases (anomalies)

1. **Setup > Plugins > FinOps**, **General** tab: **Anomaly threshold** (3 times the usual spread),
   **Anomaly reference window** (28 days), **Minimum increase of an anomaly** (10, in the currency of
   the costs) and the **Send a GLPI notification for each new anomaly** switch (off by default;
   recipients in Setup > Notifications, notification "FinOps - Cost anomaly").
2. Import daily costs over at least a week. Example (fictitious data): a service at 20 EUR a day that
   jumps to 200 EUR on the last day.

   ```csv
   date,provider,account,service,resource,cost,currency
   2026-11-01,demo-cloud,demo-account,Compute,vm-demo,20,EUR
   2026-11-02,demo-cloud,demo-account,Compute,vm-demo,20,EUR
   ...
   2026-11-15,demo-cloud,demo-account,Compute,vm-demo,200,EUR
   ```

3. **Management > FinOps > Anomalies**: the **How anomalies are detected** block, to open below the list,
   recalls the method
   with the current thresholds. **Detect now** checks again the last 31 days of the session
   entities; the `costanomalies` automatic action does it every day for all entities.
4. Each row gives the day, the provider and service, the **cost of the day**, the **usual daily
   cost** (median of the previous days), the increase and its severity (**Moderate** or **Strong**,
   with the score). Each currency is its own series: amounts are never added across currencies.
5. On the GLPI dashboard, the **FinOps: cost anomalies of the last 30 days** card gives their number
   and opens this page.

### Step 31: Follow reservations and savings plans

1. In **Management > FinOps > Import**, import an **AWS Cost and Usage Report**, an **Azure** cost export or a
   **FOCUS** export. A file imported before the version that brings this page must be deleted from the import
   log, then imported again.
2. Open **Management > FinOps > Optimization**, then **Commitments**.
3. Look, in this order, at:
   - **End dates**: the commitments that end soon. **Create the contract in GLPI** prepares a contract that
     carries the end date; you need the right to create a contract. Nothing is created without this click.
   - **Utilization**: how much of what you reserved was used. A large unused amount is money lost.
   - **Coverage**: the share of your usage that goes through a commitment, service by service.

Good to know:

- **Not in the export** means that the file does not give the information, not that the value is zero. For
  Azure, utilization needs the **amortized** cost export.
- Only the AWS export gives the end date. For Azure and FOCUS, check it with the provider.
- Coverage counts all the usage of a service, even what no commitment can cover: it can be lower than in the
  console of the provider.

### Step 32: Forecast the costs and follow their trends

1. **Management > FinOps > Costs**, **Forecast and trends** button: one section per currency. The left card projects the end of
   the current month (cost consumed, number of days known and likely range); the next ones forecast
   the next three months, each with its range.
2. At least 3 complete months of costs are needed to forecast the next months. Example (fictitious
   data): 100, 110 and 120 EUR in January, February and March give a forecast that continues the
   increase of 10 EUR a month.

   ```csv
   date,provider,account,service,resource,cost,currency
   2026-01-01,demo-cloud,demo-account,Compute,vm-demo,100,EUR
   2026-02-01,demo-cloud,demo-account,Compute,vm-demo,110,EUR
   2026-03-01,demo-cloud,demo-account,Compute,vm-demo,120,EUR
   ```

3. The table of months shows the known costs, the current month and then the forecast months. The
   **Trend by provider** and **Trend by service** tables give, for each one, the cost of the last
   month, the monthly average and a **Rising**, **Falling** or **Stable** badge.
4. Compare with **Management > FinOps > Budgets** to act before an overrun.
5. On the GLPI dashboard, the **FinOps: projected cost at the end of the month** and **FinOps: costs
   of the last months and forecast** cards show these figures in the main currency.

### Step 33: Export the costs of a month for accounting

1. **Setup > Plugins > FinOps**, **General** tab: choose the format your accounting software
   imports. **Accounting export: column separator** (semicolon by default), **decimal separator**
   (comma by default) and **encoding** (UTF-8 with byte order mark, which opens with its accents in
   Excel; Windows-1252 or ISO-8859-15 for older software).
2. **Management > FinOps > Allocation**, **Accounting export** box: choose the **Month** (for
   example `2026-10` with the fictitious costs of the allocation step), then **Export for
   accounting**. The file has one row per entity, cost center and currency: month, entity, entity
   ID, cost center (empty for the costs without a `cost-center` tag), amount, currency and number of
   cost lines. Only the entities you are working in are exported; a value starting with `=`, `+`,
   `-` or `@` is prefixed with an apostrophe so that no spreadsheet runs it as a formula.
3. To freeze the month once it has been sent, tick **Close the month** before exporting. The costs
   of this month can then no longer be imported or deleted in these entities: a new import counts
   them apart ("in a closed month") and an import that holds costs of the month can no longer be
   deleted.
4. The **Export journal** keeps every export (date, author, month, entity, number of rows, totals,
   format) and every reopening. The **Closed months** are listed above it; **Reopen** (purge right)
   makes the month editable again in your entities, for example to import a corrected invoice, then
   export and close it again.

The accounting export needs the update right on FinOps: it is recorded and can close the month.
With the read right only, the consumption table can still be exported in CSV.

### Step 34: Follow a time credit on a contract

1. **Management > Contracts**, open the contract of the customer (for example "Support Demo SA
   2027"), tab **Time credits**, **Add a credit period**: first and last day, unit (hours or days,
   with the number of hours in a day), quantity bought (`0.5` for half a day), rounding of each task,
   carry over of the previous period, warning thresholds (80 % and 100 % by default), time credit
   manager and optional hourly rate.
2. Link the tickets of the customer to the contract (**Contracts** tab of the ticket). Technicians
   enter their tasks with their duration as usual: nothing else to do.
3. The ticket gets a **Time credits** tab: balance of the credit, time counted on this ticket, list of
   the tasks. A credit nearly or fully used up is flagged there. **Do not count** removes a task from
   the count (warranty, goodwill) with a reason; the task stays in GLPI.
4. **Management > FinOps > Budgets**, button **Time credits**: every credit, filters **To watch** and
   **Overrun**. The page of a credit gives the **statement** of the period or of one month and the
   **CSV export** to send to the customer.
5. Alerts go through the GLPI notifications (template "FinOps - Time credit alert", targets
   **Administrator** and **Time credit manager**) for the credits whose **Send the GLPI
   notification** box is ticked. The automatic action **timecreditalerts** checks every day; **Check
   now** does the same at once.

### Step 35: Follow the support costs and bill the time spent

1. **Setup > Plugins > FinOps**, **Support** tab: give the default hourly rate, the own rate of some
   technicians and the task categories not billed (travel, internal training...). Empty rate: the task
   is listed without amount; 0: free of charge.
2. **Management > FinOps > Costs**, **Support costs** button: choose the months and the grouping
   (entity, category, group, technician, requester or type). The table adds up the costs entered in the
   **Costs** tab of the tickets, problems and changes; the time of the tasks is shown next to them and
   never added. A dash means "nothing entered".
3. **Time spent by customer** button: choose the customer (an entity) and the month. Each ticket task
   has its line and its status: to bill, covered by a time credit, category not billed... Correct in
   GLPI the tasks without duration reported at the top of the page.
4. **Export the statement (CSV)** gives the detail to attach to the invoice; **Export for accounting**
   uses the format set for the accounting export.
5. Once the month is over, **Close the month** freezes the lines: a later change in GLPI no longer
   changes the statement and a closed task is never billed twice. **Reopen** reads GLPI again.
6. In the **Allocation** tab, tick **Add the support costs** to include them in the showback by entity
   or cost center.

You only see what your GLPI rights let you read: a partial statement is flagged and can be neither
closed nor sent to accounting.

### Step 36: Count the contracts and licenses next to the cloud

1. **Setup > Plugins > FinOps**, **Contracts and licenses** tab: turn on the contracts, the licenses or
   both, and give the currency of these amounts (GLPI stores none).
2. **Management > FinOps > Costs**, **Contracts and licenses** button: each contract (**Costs** tab of
   its form) and each license (value of the **Management** tab) is listed with its end date, its amounts
   and the period they are spread over. Nothing is counted yet.
3. Tick the lines to add to the totals, choose **Count it**, then **Apply**. If the invoice already
   comes from an imported source, or if the license is followed on the Microsoft 365 page, choose that
   answer instead: it stays out of the total. A license linked to a contract that has costs is covered by
   this contract and never counted in addition.
4. The table at the top shows, for each of the last 12 months, the imported costs, the contracts, the
   licenses and the total, with one table per currency.
5. Filter on **Due soon**, **Expired** or **To check** (subscription without an active contract, active
   contract without a linked license or a current cost line), then **Export (CSV)** if needed.

Good to know: a renewed contract adds nothing until a new cost line is entered. A closed month keeps the
amounts of its closing. You only see what your GLPI rights let you read. To be warned by email before an
end date, turn on the alarms of GLPI on contracts and licenses (**Administration > Entities**,
**Notifications** tab).

### Step 37: Measure how much you depend on a provider

1. **Management > FinOps > Costs**, **Provider dependency** button: each provider is listed with its share
   of the spending, its cost over the period and its cost in the last complete month. Choose 1, 3, 6 or 12
   months; the current month, incomplete, is never counted.
2. Below the tables, **Link a provider to a GLPI supplier**: choose for example `aws`, then the supplier in
   GLPI, and click **Link**. A cost provider can have several suppliers.
3. If the GRC Manager plugin is active, the criticality and the open risks of the supplier are shown next
   to its name, with the business processes that depend on it.
4. The **Cost of the business processes** table adds up the costs of the items linked to each process in
   GRC Manager (**Dependencies** tab) and to a resource in FinOps.

Good to know: an item shared by several processes counts in each of them, so do not add their costs up.
Linking a supplier requires the FinOps update right and access to the entity of the supplier. You only see
the suppliers and the processes that GLPI and GRC Manager let you read; nothing is changed in GRC Manager.

### Step 38: Know the full cost of an application

1. In GLPI, **Management > Appliances**, open an application and add its servers and software in the **Items**
   tab, its contracts in the **Contracts** tab.
2. In FinOps, link the billed resources to these servers or to the application (**Resources** tab), then choose
   the contracts and licenses to count (**Costs > Contracts and licenses**).
3. The **Cost** tab of the application gives the total of the last 12 complete months, the detail by nature and
   by month, then each item with the share that is counted. **No known cost** shows what the total is missing.
4. **Management > FinOps > Costs**, **Application costs** button: the total of each application over 1, 3, 6 or
   12 months, one table per currency.

The rule: each cost is counted only once, and what several items or applications share is divided equally
between them. Example: a server at 100 € per month used by two applications counts for 50 € in each; a contract
covering four servers, only one of them in the application, counts for a quarter.

Good to know: the total is marked **partial** if your rights or entities hide an item from you. The links of
today apply to every month shown, even closed ones. The purchase price of the equipment is not counted. If the
GRC Manager plugin is active, the business processes that depend on the application are shown too.

### Step 39: Rate a credit by category, hand over a statement and open the customer view

1. **Management > FinOps > Budgets**, **Time credits** button, open a credit. In **Rates by task
   category**, choose a category (empty: all those without their own rate), the hourly rate and its first
   day. For an increase, add a new rate with its date: older tasks keep the old one. The value of the
   consumed time is shown by rate; the amount is rounded to the cent for each rate, on the total of its
   hours.
2. **Management > FinOps > Costs > Support costs > Time spent by customer**: choose the customer and the
   month. **Time credits at the end of the month** gives the credit, the time used and the time left of
   each credit. **Close the month** keeps these figures with the lines.
3. **Customer statement (PDF)** produces a document per customer, without technician names or amounts;
   **PDF with rates and amounts** adds the rates and amounts. A month that is not closed is marked
   "Provisional". You need the right to see all tickets and private tasks, so that no task is missing.
4. To let customers follow their own balance: **Administration > Profiles**, open the profile of your
   customers (simplified interface), **FinOps** tab, tick **Read** on the **Customer view of the time
   credits** line. At their next login they find **Plugins > FinOps** in their menu.

The customer view shows the credits of the active entity, the name given to each credit, and the detail of
only the tickets and tasks the person can read in GLPI; the time of the other tasks is given as one total.
It never shows a rate, an amount, a comment or the reason why a task is not counted. A credit set on a
contract of the parent entity is not listed, because its balance is shared between several customers.

### Step 40: Bill a trip, handle tickets outside any contract and write the costs in the tickets

1. **Management > FinOps > Costs > Support costs > Time spent by customer**, choose the customer and the
   month. In **Flat fees of the month**, open **Add a flat fee**: date, type (travel, setup, other),
   description, amount and, if needed, the ticket number. The fee is added to the amount to bill, to the
   **PDF with rates and amounts** and to the accounting export of the statement. Once the month is closed it
   no longer changes: reopen the month to correct it.
2. **Tickets outside any contract** button on the same page: the tickets whose time is covered by no time
   credit, with the reason (no linked contract, or a contract without a credit on these dates) and the
   credits that could apply. Link the ticket to the right contract (**Contracts** tab of the ticket), add a
   credit to the contract, or bill the time separately.
3. To find the counted time in the **Costs** tab of the tickets: configuration page of the plugin, **Support**
   tab, tick **Write ticket costs from the time credits** (off by default). Then open a credit: the **Ticket
   costs in GLPI** card tells what will be added, updated or removed, and **Write the costs in the tickets**
   does it. Running it again after a change updates the costs, without duplicates.

A cost entered or changed by hand is never touched. A ticket that already has such a cost with a duration is
left as it is, so that its time is not counted twice. You need the GLPI rights on the tickets and their costs.
Remove the costs before deleting a credit or uninstalling the plugin: otherwise they stay in the tickets and
are then treated as entered by hand.

A credit set on the contract of a parent entity does not apply by itself to the child entities: a ticket of a
child entity uses it only if it is linked to that contract. To give a child entity its own hours, create a
contract and a credit in it.

### Step 41: Back up and restore the plugin data

The plugin backs up its data before changing or deleting it: an uninstallation made by mistake or
an update that fails halfway does not lose the data. Common component of all our plugins
(`glpi-plugin-template`).

**What is saved**: all the plugin tables (structure and rows: cost imports and lines, resources,
AWS accounts, Azure subscriptions, OVHcloud and Sangfor accounts, budgets, chargeback rules,
anomalies, time credits, accounting exports...), its settings (**Setup > Plugins > FinOps**) and
its right in each profile. Not saved: the GLPI objects (budgets, contracts, tickets, assets), which
the uninstallation does not delete; the settings of the plugin automatic actions, notifications
and display preferences, which the reinstallation creates again with their default values.

**When**:

- **before the uninstallation**: full export. If the export fails (full disk, directory not
  writable), the uninstallation stops with a message, **nothing is deleted** and the plugin stays
  installed, with its automatic actions;
- **before each update**: copy `pre-update-<version>.jsonl.gz`. It is **never overwritten**: if the
  update fails and is run again, the copy keeps the state from before the first attempt. If the
  copy fails, the update is not run;
- **on demand**: `php bin/console plugins:finops:backup:create`.

**Where**: `files/_plugins/finops/backups/` (in the GLPI files directory, outside the web root),
readable by the web server account only. No GLPI page lists or downloads these files: everything
goes through the server console.

**Restore** (console, in the GLPI directory, with the web server account):

```sh
php bin/console plugins:finops:backup:list                        # existing backups
php bin/console plugins:finops:backup:restore <file>              # simulation: nothing is written
php bin/console plugins:finops:backup:restore <file> --apply      # restore
php bin/console plugins:finops:backup:rollback [--apply]          # copy from before the last update
```

The list gives, for each file, the **data version** it holds and, for a copy taken before an
update, the version the update was going to (**Before update to**).

1. After an uninstallation, **first reinstall and enable the plugin** (the commands only exist for
   an enabled plugin), then restore the `uninstall-<date>-<time>.jsonl.gz` file.
2. The simulation shows, table by table, the number of rows in the backup and the number of current
   rows they would replace. With `--apply`, the replaced state is saved first
   (`pre-restore-<date>-<time>.jsonl.gz`).
3. Data older than the installed plugin (or a copy from before an update) set the plugin back to
   **to be updated**: run its update (**Setup > Plugins**) to replay the migration, then enable it.
   Data from a newer version are refused.
4. The files are signed with the GLPI encryption key (`config/glpicrypt.key`): a file that was
   changed, truncated or comes from another GLPI instance is refused before anything is written. To
   restore on another server, the same key is needed.

**If the plugin no longer enables after a failed update**: GLPI only loads the commands of an
enabled plugin. To run the rollback, set the plugin back to "enabled" for the version of its files
(version shown in **Setup > Plugins**), on a backed-up database:

```sql
UPDATE glpi_plugins SET state = 1, version = '<files version>' WHERE directory = 'finops';
```

then `php bin/console plugins:finops:backup:rollback` (simulation) and
`php bin/console plugins:finops:backup:rollback --apply`. The plugin is back to "to be updated":
fix the cause of the failure, then run the update again.

**Secrets**: the AWS keys, the Azure secret, the OVHcloud keys and the Sangfor credentials,
encrypted with the GLPI key, stay encrypted in the backup; on restore, they are read with that same
key. A value whose name suggests a secret without being encrypted is never copied.

**Personal data, retention**: a backup holds the plugin data, including GLPI account and user names
(import authors, budget and time credit owners). Handle these files like the GLPI database: limited
access, entry in the record of processing activities, retention period of your policy. The plugin
never deletes a backup: remove the ones no longer needed by hand.

### Step 42: Save a cost view and receive it by email

1. Open **Management > FinOps > Costs**, then **Saved views**, and click **New view**.
2. Give a name, choose the period (current month, previous month or last 12 months), the grouping and,
   if needed, a provider, an account or a service. The period moves forward by itself.
3. The view stays personal unless you choose a group. Sharing a view or sending it to others needs the
   **Link resources to assets, manage budgets** right of the plugin.
4. In **Send by email**, choose **Every week**, **Every month** or **When the previous month is closed**
   (closed in the **Allocation** tab). Then add people or groups: you are the first recipient.
5. An administrator turns the sending on once: **Setup > Automatic actions**, action
   **costviewreports**. The text of the message is set in **Setup > Notifications**, template
   "FinOps - Cost view report".

Each person only receives the costs of the entities they may read, computed when the message is sent. A
disabled account, or one without the right, receives nothing. The same period is never sent twice: the
**sending log** of the view says what was sent, and why the rest was not. The message holds the first 50
lines; the whole view and its CSV file open in GLPI.
