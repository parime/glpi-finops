### Security

- **Exports CSV** (export comptable, relevés de showback et de chargeback) : une seule fonction de
  neutralisation, `AccountingCsv::neutralizeRow()`, appliquée à chaque ligne écrite, en-têtes
  compris ; la copie `AllocationMath::csvCell()` est retirée. Toute cellule qui commence par `=`,
  `+`, `-`, `@`, une tabulation, un retour chariot ou un saut de ligne (et leurs formes pleine
  chasse) est préfixée d'une apostrophe ; les nombres, montants négatifs compris, restent des
  nombres.
- **Appels sortants** (OVHcloud, Sangfor SCP, vérification de la dernière version) : respecte la
  liste `GLPI_SERVERSIDE_URL_ALLOWLIST` de GLPI 11 (protocole et hôte ; le port n'est pas contrôlé,
  pour ne pas couper les connecteurs existants), celle des webhooks, flux RSS et calendriers
  externes du cœur. Une adresse refusée n'est jamais appelée, avant toute résolution DNS, avec un
  message explicite. Les redirections restent refusées. GLPI 12 n'a plus cette liste (contextes de
  réseaux privés du client HTTP du cœur, inchangés).
