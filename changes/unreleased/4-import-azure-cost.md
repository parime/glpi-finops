### Added

- **Import des exports Azure Cost Management en CSV** (issue #4). Un export « Cost and usage
  details » d'Azure, coût réel (« actual ») ou coût amorti (« amortized »), Enterprise Agreement
  ou Microsoft Customer Agreement, se dépose dans **Gestion > FinOps > Import**, tel quel ou
  compressé en gzip : il est reconnu à ses colonnes (noms comparés sans tenir compte de la casse ni
  des espaces, comme l'annonce la documentation) et l'aperçu affiche le badge « Export Azure, coût
  réel » ou « coût amorti » quand le fichier permet de le dire (achats d'engagements ou heures
  inutilisées). Correspondance d'après la documentation de Microsoft
  (https://learn.microsoft.com/en-us/azure/cost-management-billing/automate/understand-usage-details-fields) :
  date `Date` (`BillingPeriodStartDate` pour les lignes d'arrondi), fournisseur `Provider` ou
  `azure`, compte `SubscriptionId`, service `MeterCategory` puis `ProductName`, ressource
  `ResourceId`, coût `CostInBillingCurrency`, devise `BillingCurrencyCode` ou `BillingCurrency`,
  étiquettes `Tags` (objet JSON). Les dates JJ/MM/AAAA ou MM/JJ/AAAA sont lues dans l'ordre déduit
  du fichier ; une date indécidable rejette la ligne plutôt que de la mal dater. Il ne faut pas
  importer l'export réel et l'export amorti d'une même période. L'export FOCUS d'Azure reste lu
  par l'import FOCUS ; l'API viendra plus tard.
