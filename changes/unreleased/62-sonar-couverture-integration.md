### Changed

- **CI : couverture des tests d'intégration dans SonarQube Cloud** (parime/glpi-plugin-security#62) :
  la suite PHPUnit complète, lancée dans un vrai GLPI 12, est mesurée avec pcov et son rapport est
  transmis à SonarQube Cloud avec celui des tests unitaires. L'analyse devient un job de la CI
  (`ci.yml`), le workflow `sonar.yml` séparé est supprimé.
