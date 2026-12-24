### Fixed

- **Boutons qui se chevauchaient** (issue #137) : sur l'onglet Budgets, « + Nouveau budget »
  passait sous « Vérifier maintenant » (1440 px), et « Vérifier maintenant » sortait de l'écran à
  1024 px. Les deux boutons passent à la ligne au lieu de se comprimer, et descendent sous les
  chiffres clés quand la place manque. Même défaut corrigé sur l'onglet Répartition (« Afficher » et
  « Exporter en CSV » tronqués à 1024 px). Les autres groupes de boutons (en-têtes de cartes des
  onglets Budgets, Répartition, Anomalies, Import, Ressources et Sangfor) peuvent aussi passer à la
  ligne. Classes Bootstrap de GLPI, sans CSS propre au plugin.
