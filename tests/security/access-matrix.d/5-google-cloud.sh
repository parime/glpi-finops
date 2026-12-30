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

# Issue #5 : exports de facturation Google Cloud. Aucune estimation, aucune lecture ni aucun test réel n'est lancé (ils appelleraient Google).
# Fragment de tests/security/access-matrix.sh.

# Page d'import : connexions des entités de la session seulement, aucune clé affichée.
if [ "$ROLE" = manager ] || [ "$ROLE" = admin ]; then
  imp=$(page "$P/import.php")
  contains "import : connexion Google Cloud de A" "finops-gcp-securite-a" oui "$imp"
  contains "import : connexion Google Cloud de B" "finops-gcp-securite-b" $SEE_B "$imp"
  contains "import : aucune clé Google Cloud en clair" "securiteCleGoogle" non "$imp"
fi
if [ "$ROLE" = admin ]; then
  conf=$(page "$P/config.php?tab=sources")
  contains "configuration : connexions Google Cloud" "finops-gcp-securite-a" oui "$conf"
  contains "configuration : aucune clé Google Cloud en clair" "securiteCleGoogle" non "$conf"
fi

# Estimation et lecture : droit d'import du plugin et entité de la connexion.
case $ROLE in none|reader)
  expect "front/gcp.php : lecture de la connexion de A" 403 \
    "$(code -d "read=1&id=$(id gcp_A)&_glpi_csrf_token=$(csrf)" "$P/gcp.php")" ;;
esac
[ "$ROLE" != admin ] && expect "front/gcp.php : lecture de la connexion de B" 403 \
  "$(code -d "read=1&id=$(id gcp_B)&_glpi_csrf_token=$(csrf)" "$P/gcp.php")"
expect "front/gcp.php : lecture sans jeton CSRF" 403 \
  "$(code -H 'Sec-Fetch-Site: cross-site' -d "read=1&id=$(id gcp_A)" "$P/gcp.php")"
case $ROLE in none|reader)
  expect "front/gcp.php : estimation de la connexion de A" 403 \
    "$(code -d "estimate=1&id=$(id gcp_A)&_glpi_csrf_token=$(csrf)" "$P/gcp.php")" ;;
esac
[ "$ROLE" != admin ] && expect "front/gcp.php : estimation de la connexion de B" 403 \
  "$(code -d "estimate=1&id=$(id gcp_B)&_glpi_csrf_token=$(csrf)" "$P/gcp.php")"
expect "front/gcp.php : estimation sans jeton CSRF" 403 \
  "$(code -H 'Sec-Fetch-Site: cross-site' -d "estimate=1&id=$(id gcp_A)" "$P/gcp.php")"

# Gestion des connexions : droit de configuration de GLPI (aucun des profils de test sauf super-admin).
if [ "$ROLE" != admin ]; then
  expect "front/gcp.php : ajout d'une connexion" 403 \
    "$(code -d "add=1&name=x&entities_id=$(id a)&_glpi_csrf_token=$(csrf)" "$P/gcp.php")"
  expect "front/gcp.php : modification de la connexion de A" 403 \
    "$(code -d "update=1&id=$(id gcp_A)&name=x&_glpi_csrf_token=$(csrf)" "$P/gcp.php")"
  expect "front/gcp.php : test de la connexion de A" 403 \
    "$(code -d "test=1&id=$(id gcp_A)&_glpi_csrf_token=$(csrf)" "$P/gcp.php")"
  expect "front/gcp.php : suppression de la connexion de A" 403 \
    "$(code -d "purge=1&id=$(id gcp_A)&_glpi_csrf_token=$(csrf)" "$P/gcp.php")"
fi
