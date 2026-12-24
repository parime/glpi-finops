### Changed

- **CI : une PR de documentation seule ne lance plus les jobs lourds** (glpi-plugin-security
  v1.15.6). README et autres `.md` de la racine, `.md` et captures de `docs/`, fragments de
  CHANGELOG, formulaires d'issue et fiche du catalogue (`finops.xml`) : installations dans un vrai
  GLPI, PHPUnit, parcours des pages, mise à jour et tests d'intégration sont sautés (« skipped »,
  accepté pour un contrôle exigé). Tout autre fichier, même inconnu, lance tout ; push, nuit et
  lancement manuel aussi. Les contrôles légers (fragments, fiche du catalogue par xmllint, charte,
  archive, secrets, CodeQL) et l'analyse SonarQube Cloud tournent toujours. « Quality Gate »
  échoue désormais si un job attendu échoue ou est annulé : avant, il était sauté, ce que GitHub
  compte comme réussi.
