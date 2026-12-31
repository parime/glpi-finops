#
# -------------------------------------------------------------------------
# FinOps plugin for GLPI
# Copyright (C) 2026 Vincent GUILLOTTE
# https://github.com/parime/glpi-finops
# -------------------------------------------------------------------------
# LICENSE
#
# This program is free software: you can redistribute it and/or modify
# it under the terms of the GNU General Public License as published by
# the Free Software Foundation, either version 3 of the License, or
# (at your option) any later version. See LICENSE for the full text.
# -------------------------------------------------------------------------
#

# Issue #24 : sources de fichiers lus automatiquement. Aucune lecture ni aucun test réels ne sont lancés
# (le stockage est fictif). Fragment de tests/security/access-matrix.sh.

# Page d'import : sources et fichiers des entités de la session seulement, aucune clé affichée.
if [ "$ROLE" = manager ] || [ "$ROLE" = admin ]; then
  imp=$(page "$P/import.php")
  contains "import : source de fichiers de A" "finops-fichiers-securite-a" oui "$imp"
  contains "import : fichier lu dans A" "fichier-securite-a.csv" oui "$imp"
  contains "import : source de fichiers de B" "finops-fichiers-securite-b" $SEE_B "$imp"
  contains "import : fichier lu dans B" "fichier-securite-b.csv" $SEE_B "$imp"
  contains "import : aucune clé de stockage en clair" "fichiersSecurite" non "$imp"
fi
if [ "$ROLE" = admin ]; then
  conf=$(page "$P/config.php?tab=sources")
  contains "configuration : sources de fichiers" "finops-fichiers-securite-a" oui "$conf"
  contains "configuration : aucune clé de stockage en clair" "fichiersSecurite" non "$conf"
  contains "configuration : aucun identifiant de clé en clair" "identifiantFichiersSecurite" non "$conf"
fi

# Test, lecture et relecture d'un fichier : droit d'import du plugin et entité de la source.
for action in test read forget; do
  case $ROLE in none|reader)
    expect "front/importsource.php : $action sur la source de A" 403 \
      "$(code -d "$action=1&id=$(id files_A)&_glpi_csrf_token=$(csrf)" "$P/importsource.php")" ;;
  esac
  [ "$ROLE" != admin ] && expect "front/importsource.php : $action sur la source de B" 403 \
    "$(code -d "$action=1&id=$(id files_B)&_glpi_csrf_token=$(csrf)" "$P/importsource.php")"
done
expect "front/importsource.php : lecture sans jeton CSRF" 403 \
  "$(code -H 'Sec-Fetch-Site: cross-site' -d "read=1&id=$(id files_A)" "$P/importsource.php")"

# Réglage des sources : droit de configuration de GLPI (aucun des profils de test sauf super-admin).
if [ "$ROLE" != admin ]; then
  expect "front/importsource.php : ajout d'une source" 403 \
    "$(code -d "add=1&kind=folder&name=x&entities_id=$(id a)&_glpi_csrf_token=$(csrf)" "$P/importsource.php")"
  expect "front/importsource.php : modification de la source de A" 403 \
    "$(code -d "update=1&id=$(id files_A)&name=x&_glpi_csrf_token=$(csrf)" "$P/importsource.php")"
  expect "front/importsource.php : suppression de la source de A" 403 \
    "$(code -d "purge=1&id=$(id files_A)&_glpi_csrf_token=$(csrf)" "$P/importsource.php")"
fi
