### Security

- **Contrôles de sécurité communs v1.18.1** (parime/glpi-plugin-security#62) : images Docker de la
  CI tirées avec miroir et relances (action `docker-pull`), et seuil du cliquet de couverture
  (`.github/coverage-baseline.txt`, 90,2 %).
- **CI : tests unitaires exécutables sans GLPI** : le job SonarQube Cloud les lance avec
  `tests/bootstrap-unit.php`, qui charge des doublures minimales du cœur GLPI. Ils n'y échouent
  plus, et le cliquet de couverture devient bloquant au lieu d'indicatif.
