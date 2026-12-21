### Added

- **Anomalies de coût** (issue #18). Nouvel écran **Gestion > FinOps > Anomalies** qui signale les
  hausses brutales de coût, par fournisseur et par service, avec une méthode simple et expliquée à
  l'écran :
  - coût quotidien habituel : médiane des jours précédents sur une fenêtre réglable (28 jours par
    défaut), un jour sans coût comptant pour zéro ;
  - écart habituel : écart absolu médian (MAD) multiplié par 1,4826, au moins un dixième du coût
    habituel ;
  - anomalie quand le coût du jour dépasse le coût habituel d'au moins 3 écarts habituels (réglable)
    et d'au moins 10 (montant minimal réglable, dans la devise des coûts) ; gravité « forte » à partir
    du double du seuil.

  Chaque entité, fournisseur, service et devise forme une série distincte : des montants en devises
  différentes ne sont jamais additionnés. Une action automatique quotidienne recalcule les 31
  derniers jours dans toutes les entités ; le bouton **Détecter maintenant** (droit de modification
  de FinOps) le fait pour les entités de la session, qui sont aussi les seules affichées. Les seuils
  se règlent dans la page de configuration du plugin, qui propose aussi une **notification GLPI**
  facultative (« FinOps - Cost anomaly », désactivée par défaut, au plus 20 envois par détection). Le
  tableau de bord de GLPI gagne la carte **FinOps : anomalies de coût des 30 derniers jours**.
