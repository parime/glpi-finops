### Changed

- **CI : couverture mesurée aussi sur GLPI 11** (suite de #93) : le job GLPI 12 devient une matrice
  GLPI 11 et 12 (le nom du contrôle requis GLPI 12 ne change pas ; matrice d'accès, test XSS et
  PHPStan GLPI 12 restent sur GLPI 12). SonarQube Cloud fusionne les deux rapports de couverture,
  ce qui mesure les branches propres à GLPI 11 : liste `GLPI_SERVERSIDE_URL_ALLOWLIST` de
  `Compat\Http` et refus des transports OVHcloud et Sangfor SCP avant tout appel.
- **Tests** : la copie d'adresse soumise à la liste (sans port ni identifiants) est vérifiée sur
  GLPI 11 et 12 ; sur GLPI 12, aucune adresse n'est refusée à ce niveau ; le refus affiche le même
  message explicite pour OVHcloud et Sangfor SCP.
