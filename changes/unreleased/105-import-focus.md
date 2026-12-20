### Added

- **Import des exports au format FOCUS** (issue #105). Un fichier de coûts au format FOCUS
  (FinOps Open Cost and Usage Specification 1.0 ou plus récente, produit par AWS, Azure, Google
  Cloud, Oracle...) se dépose dans **Gestion > FinOps > Import** comme un CSV : il est reconnu à
  ses colonnes obligatoires et l'aperçu affiche le badge « Format FOCUS ». Correspondance d'après
  la spécification officielle (https://focus.finops.org/focus-specification/) : date
  `ChargePeriodStart`, fournisseur `ServiceProviderName` ou `ProviderName`, compte `SubAccountId`
  ou `BillingAccountId`, service `ServiceName`, ressource `ResourceId` ou `ResourceName`, coût
  `BilledCost` (coût facturé, jamais additionné à `EffectiveCost`), devise `BillingCurrency`,
  étiquettes `Tags`. Toutes les catégories de charge sont gardées avec leur signe, pour que le
  total corresponde aux factures. Le format apparaît aussi dans **Configuration > Sources de
  coûts**. Le CSV commun ne change pas.
