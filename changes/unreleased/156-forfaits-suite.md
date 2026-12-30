### Added

- **Tarifs d'un forfait de temps par catégorie de tâche** (issue #156), dans la fiche du forfait
  (**Gestion > FinOps > Budgets > Forfaits de temps**), chacun à partir d'une date : une tâche garde le
  tarif en vigueur le jour où elle a été faite, une sous-catégorie sans tarif suit sa catégorie parente,
  et le taux horaire du forfait s'applique aux autres. La valeur consommée est détaillée par tarif, avec
  la règle d'arrondi à l'écran.
- **Relevé du temps passé en PDF** (issue #156), à remettre au client depuis **Coûts > Temps passé par
  client** : une partie par entité, avec le solde de ses forfaits à la fin du mois et ses tâches, sans nom
  de technicien ; tarifs et montants seulement dans la variante prévue pour cela. Clore le mois garde
  aussi ces soldes et le nom du client : le relevé d'un mois clos ne change plus.
- **Vue client des forfaits de temps** (issue #156), en lecture seule dans l'interface simplifiée :
  solde, tâches des tickets que la personne peut lire et mois clos de son entité, sans tarif ni montant.
  Désactivée par défaut : elle s'ouvre avec un droit à part, dans l'onglet FinOps du profil des clients.
