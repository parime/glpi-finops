### Added

- **Coûts du support** (issue #166), Gestion > FinOps > Coûts > Coûts du support : coûts saisis dans
  GLPI sur les tickets, problèmes et changements et temps de leurs tâches, par entité, catégorie,
  groupe, technicien, demandeur ou type, avec tendance mensuelle et export CSV. Le showback de l'onglet
  Répartition peut les ajouter, par entité ou centre de coût.
- **Temps passé par client** (issue #166), même page : relevé mensuel, une ligne par tâche de ticket
  (date, ticket, technicien, durée, catégorie, facturation), valorisé au tarif du technicien ou au
  tarif par défaut. Les tâches couvertes par un forfait de temps sont signalées et non facturées.
  Export CSV, export comptable, clôture qui fige le mois et réouverture, inscrits au journal.
- Configuration, onglet **Support** : tarif horaire par défaut, tarif de chaque technicien et
  catégories de tâches non facturées. Seules les données que vos droits GLPI laissent lire sont
  comptées ; un total partiel est signalé.
