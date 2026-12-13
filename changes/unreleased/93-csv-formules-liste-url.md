### Security

- **Exports CSV** (export comptable, relevés de showback et de chargeback) : une seule fonction de
  neutralisation, `AccountingCsv::neutralizeRow()`, appliquée à chaque ligne écrite, en-têtes
  compris ; la copie `AllocationMath::csvCell()` est retirée. Toute cellule qui commence par `=`,
  `+`, `-`, `@`, une tabulation, un retour chariot ou un saut de ligne (et leurs formes pleine
  chasse) est préfixée d'une apostrophe ; les nombres, montants négatifs compris, restent des
  nombres.
- **Appels sortants** (OVHcloud, Sangfor SCP, vérification de la dernière version) : en GLPI 11,
  une adresse refusée par la liste d'adresses autorisées côté serveur de GLPI
  (`GLPI_SERVERSIDE_URL_ALLOWLIST`, celle des webhooks, flux RSS et calendriers externes du cœur)
  n'est plus jamais appelée, avant toute résolution DNS, avec un message explicite. Les redirections
  restent refusées. GLPI 12 n'a plus cette liste (contextes de réseaux privés du client HTTP du
  cœur, inchangés).

### Changed

- Sangfor SCP avec un **port explicite** (`https://scp.example.org:4430`) en GLPI 11 : la liste
  par défaut de GLPI refuse tout port. L'administrateur ajoute une expression qui accepte cette
  adresse à `GLPI_SERVERSIDE_URL_ALLOWLIST` dans `config/local_define.php` du serveur GLPI.
