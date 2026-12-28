### Added

- **Recommandations d'économies des fournisseurs** (issue #132). Nouvelle page **Gestion > FinOps >
  Optimisation > Recommandations des fournisseurs**, ouverte depuis la page d'optimisation et la
  carte du tableau de bord : recommandations de la catégorie Coût d'**Azure Advisor** et d'**AWS
  Cost Optimization Hub** (redimensionnement, ressources inactives, réservations, Savings Plans),
  lues en lecture seule avec les mêmes identifiants que les lectures de coûts (#3, #4). Il suffit de
  cocher **Lire aussi les recommandations d'économies** sur un compte AWS ou un abonnement Azure
  (Configuration > Plugins > FinOps, onglet Sources de coûts) ; bouton **Lire les recommandations**
  sur la page, ou tâche planifiée quotidienne `providerrecommendations`, désactivée à
  l'installation. Chaque recommandation est rattachée à la ressource FinOps de même identifiant
  (et donc à l'actif GLPI lié), avec l'économie mensuelle estimée dans sa devise (jamais
  additionnée entre devises), l'effort ou l'impact et le statut chez le fournisseur. Suivi dans
  GLPI : **À étudier**, **Retenue**, **Écartée** (motif obligatoire) ; une recommandation retenue
  que le fournisseur ne propose plus devient **Réalisée**. Ticket prérempli proposé, créé seulement
  sur clic. Nouvelle carte de tableau de bord « économies identifiées et réalisées ». Rien n'est
  jamais appliqué, reporté ni écarté chez le fournisseur. Tests sur de faux serveurs bâtis d'après
  la documentation officielle d'AWS et de Microsoft.
