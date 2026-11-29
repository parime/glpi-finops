### Added

- **Budgets et alertes de surcoût** (issue #9) : Gestion > FinOps > Budgets. Un budget donne un
  montant par mois, trimestre ou année pour une portée : toute une entité (avec ou sans ses entités
  filles), un fournisseur, un compte, un centre de coût (étiquette `cost-center`, réglable) ou une
  étiquette `clé=valeur`. La page compare chaque budget aux coûts importés de la période en cours
  (même devise seulement) : consommé, reste, projection de fin de période au rythme courant, statut
  (dans les clous, en risque, seuil d'alerte atteint, dépassé), filtres « dépassés » et « en risque ».
- Alertes : seuil d'alerte (80 % par défaut), dépassement (100 %) et projection au-dessus du budget,
  notées une seule fois par budget et par période (historique visible sur la fiche du budget) et
  envoyées par les notifications GLPI (modèle « FinOps - Budget alert », trois événements, cibles
  « Administrateur » et « Responsable du budget », réglables dans Configuration > Notifications).
  Tâche automatique quotidienne « budgetalerts » et bouton « Vérifier maintenant ».
- Lien facultatif avec un budget natif de GLPI (Gestion > Budgets) : l'enveloppe reste dans GLPI, le
  budget FinOps en suit la consommation cloud ; le budget natif reçoit un onglet FinOps.
- Page d'accueil (Coûts) : cartes « Budgets dépassés », « Budgets en risque » et « Budgets actifs ».

### Changed

- Configuration > Plugins > FinOps, onglet Général : seuils d'alerte et de dépassement proposés à la
  création d'un budget, étiquette du centre de coût.
- Droits du plugin : « Rattacher des ressources aux actifs » devient « Rattacher des ressources aux
  actifs, gérer les budgets » ; « Supprimer un import » devient « Supprimer un import ou un budget ».
