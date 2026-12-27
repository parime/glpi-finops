### Fixed

- **Commentaires CSRF** (PR #157). Les pages ne citent plus le hook `csrf_compliant`, que GLPI
  ignore depuis la version 11.0, et le hook est retiré de `setup.php`. Le contrôle CSRF reste fait
  par le cœur sur chaque envoi : jeton sous GLPI 11, en-têtes `Origin` et `Sec-Fetch-Site` sous
  GLPI 12. Aucun changement de comportement.
