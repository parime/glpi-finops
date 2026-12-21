### Added

- **Import des rapports AWS Cost and Usage Report (CUR) en CSV** (issue #3). Un export CUR,
  historique (en-têtes `lineItem/UsageStartDate`...) ou CUR 2.0 d'AWS Data Exports (en-têtes
  `line_item_usage_start_date`...), se dépose dans **Gestion > FinOps > Import**, tel quel ou
  compressé en gzip (`.csv.gz`, forme de livraison d'AWS) : il est reconnu à ses colonnes et
  l'aperçu affiche le badge « Format AWS CUR ». Correspondance d'après la documentation d'AWS
  (https://docs.aws.amazon.com/cur/latest/userguide/data-dictionary.html et
  https://docs.aws.amazon.com/cur/latest/userguide/table-dictionary-cur2.html) : date
  `UsageStartDate`, fournisseur `aws`, compte `UsageAccountId`, service `product/ProductName` ou
  le code produit, ressource `ResourceId`, coût non mixé `UnblendedCost`, devise `CurrencyCode`,
  étiquettes `resourceTags/user:*` (sans le préfixe `user:`) et `resourceTags/aws:*` du CUR
  historique. Tous les types de ligne sont gardés avec leur signe (les lignes `SavingsPlanNegation`
  compensent l'usage couvert par un Savings Plan), pour que le total corresponde à la facture. La
  décompression est bornée par la taille maximale d'import. Le format apparaît aussi dans
  **Configuration > Sources de coûts**. L'export FOCUS d'AWS reste lu par l'import FOCUS ; l'API
  Cost Explorer viendra plus tard.
