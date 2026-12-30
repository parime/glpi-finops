### Added

- **Dépendance aux fournisseurs** (issue #14), dans **Gestion > FinOps > Coûts > Dépendance aux
  fournisseurs** : part de chaque fournisseur dans la dépense des 1, 3, 6 ou 12 derniers mois terminés,
  une table par monnaie. Chaque fournisseur de coûts se relie à la main à un ou plusieurs fournisseurs de
  GLPI. Si GRC Manager est actif, la page montre aussi leur criticité, leurs risques ouverts, les processus
  métier qui en dépendent et le coût de ces processus ; GRC Manager est seulement lu, avec ses propres
  droits. Sans lui, les parts restent complètes et la page le signale.
- **API de lecture des coûts pour les autres plugins** (issue #14) : la classe
  `GlpiPlugin\Finops\CostApi`, versionnée, donne le coût mensuel par fournisseur, par compte, par élément
  de GLPI et par fournisseur de GLPI, dans les droits et les entités de la session. Voir
  `docs/cost-api.md`.
