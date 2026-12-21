### Added

- **Prévisions et tendances des coûts** (issue #17). Nouvel écran **Prévisions et tendances**,
  ouvert depuis **Gestion > FinOps > Coûts**, une section par devise (jamais d'addition entre
  devises), sur les coûts des entités de la session :
  - projection de la fin du mois en cours : coût consommé plus la moyenne quotidienne multipliée
    par les jours restants, avec une fourchette (1,96 écart type des coûts quotidiens multiplié par
    la racine des jours restants), jamais sous le coût déjà consommé ;
  - prévision des trois mois suivants par régression linéaire sur les 12 derniers mois complets (au
    moins 3), avec l'intervalle de prévision à 95 % qui s'élargit avec l'horizon, jamais négative ;
  - tendance de chaque fournisseur et de chaque service sur les 6 derniers mois complets, en % du
    coût mensuel moyen (en hausse, en baisse ou stable sous 5 %).

  La méthode est expliquée sur la page. Le tableau de bord de GLPI gagne deux cartes : **FinOps :
  coût projeté en fin de mois** (avec la fourchette) et **FinOps : coûts des derniers mois et
  prévision** (barres), dans la devise principale.
