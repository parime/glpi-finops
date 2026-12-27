### Added

- **Forfaits de temps** (issue #138). Une période de crédit (dates, heures ou jours achetés,
  demi-journées possibles, report du reliquat) se pose sur un contrat GLPI, depuis son nouvel onglet
  **Forfaits de temps**. Le décompte lit la durée des tâches des tickets liés au contrat (liaison
  native contrat et ticket), datées dans la période : rien n'est recopié, modifier une tâche modifie
  le solde. Arrondi réglable par tâche (5 à 60 minutes), tâche marquable « non décomptée » avec un
  motif (garantie, geste commercial), taux horaire facultatif pour valoriser la consommation et le
  dépassement. Seuils d'alerte réglables (80 % et 100 % par défaut), tâche automatique
  `timecreditalerts` et notification GLPI facultative (cibles administrateur et responsable du
  forfait). Le ticket lié reçoit un onglet avec le solde, le temps décompté sur ce ticket et un
  avertissement quand le forfait s'épuise. Page **Gestion > FinOps > Budgets > Forfaits de temps** :
  forfaits à surveiller ou en dépassement, relevé mensuel des tâches et export CSV.

### Changed

- Droits de gestion (budgets, règles de refacturation) et création des notifications (budgets,
  anomalies) mis en commun, sans changement visible.
