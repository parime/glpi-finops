### Added

- **Export comptable** (issue #22) : Gestion > FinOps > Répartition, encadré « Export comptable ».
  Les coûts d'un mois, par entité et centre de coût (étiquette `cost-center`, réglable), une ligne
  par entité, centre de coût et devise (mois, entité, identifiant de l'entité, centre de coût,
  montant à deux décimales, devise, nombre de lignes de coût), dans un fichier CSV que la
  comptabilité importe sans retraitement. Seules les entités actives de la session sont exportées.
  Les cellules de texte qui commencent par `=`, `+`, `-`, `@`, une tabulation, un retour chariot ou
  un saut de ligne sont préfixées d'une apostrophe (injection de formules) ; les montants négatifs
  restent des nombres.
- **Journal des exports** : qui, quand, quel mois, depuis quelle entité (et ses entités filles),
  nombre de lignes, totaux par devise et format du fichier ; les réouvertures de mois y figurent
  aussi.
- **Mois clos figé** : un export peut clore le mois dans les entités exportées. L'import (fichier
  CSV, OVHcloud, Sangfor SCP) n'y ajoute alors plus aucune ligne (lignes comptées à part dans
  l'aperçu et dans le message de fin d'import) et un import qui contient des coûts de ce mois ne se
  supprime plus. Liste des mois clos sur la page Répartition ; rouvrir un mois demande le droit de
  purge et ne concerne que les entités de la session.
- Configuration > Plugins > FinOps, onglet Général : **séparateur de colonnes** (point-virgule,
  virgule, tabulation, barre verticale), **séparateur décimal** (virgule ou point) et **encodage**
  (UTF-8 avec marque d'ordre des octets, UTF-8, Windows-1252, ISO-8859-15) de l'export comptable.

### Security

- Export comptable : droit de modification du plugin (l'export écrit au journal et peut clore le
  mois), vérifié côté serveur ; requête POST avec jeton CSRF ; réouverture d'un mois : droit de
  purge. Coûts, journal et mois clos limités aux entités de la session. Matrice d'accès et test XSS
  de bout en bout complétés (`tests/security/*.d/22-accounting-export.*`).
