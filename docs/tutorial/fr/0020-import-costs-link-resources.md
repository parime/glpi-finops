### Importer des coûts et rattacher une ressource à un ordinateur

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
