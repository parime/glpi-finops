### Added

- **Cartes FinOps du tableau de bord de GLPI** (issue #23). Le catalogue des cartes du tableau de
  bord natif (Accueil > Tableau de bord, mode édition) propose un groupe **FinOps** :
  - coût du dernier mois importé ;
  - évolution sur le mois précédent, en pourcentage ;
  - principaux fournisseurs et principaux services du mois (nombres, barres ou camembert) ;
  - ressources non rattachées à un actif ;
  - budgets dépassés, menacés ou dans le budget ;
  - sources de coûts (comptes OVHcloud et Sangfor) dont la dernière lecture a échoué.

  Les cartes ne sont proposées et calculées qu'avec le droit de lecture de FinOps : sur un tableau
  de bord partagé, un profil sans ce droit ne voit pas la carte et n'en reçoit aucune donnée. Tous
  les chiffres sont limités aux entités de la session. Les montants portent sur la devise
  principale du mois, jamais additionnée à une autre devise. Chaque carte mène à l'écran FinOps
  correspondant ; le lien vers les sources n'est donné qu'à qui peut les régler.
