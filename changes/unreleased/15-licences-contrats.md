### Added

- **Contrats et licences de GLPI à côté des coûts importés** (issue #15), dans **Gestion > FinOps >
  Coûts > Contrats et licences**. Les lignes de coût des contrats et la valeur des licences sont lues
  dans GLPI, jamais modifiées, et réparties par jour sur leur période ; la règle appliquée est affichée
  pour chaque montant. Désactivé par défaut (onglet **Contrats et licences** de la configuration, avec
  la monnaie des montants), et rien n'est compté sans une décision par contrat ou licence : une facture
  déjà importée ou une licence déjà suivie dans la page Microsoft 365 s'écarte du total, et une licence
  liée à un contrat qui porte un coût n'est jamais comptée en plus. Filtres des éléments expirés ou à
  échéance, contrôles de cohérence entre contrats et abonnements, export CSV. Les droits de GLPI sur les
  contrats, les licences et les informations financières s'appliquent ; un mois clos garde ses montants.
