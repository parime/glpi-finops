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

# Issue #4 : abonnements Azure lus par l'API Cost Details. Aucune lecture ni aucun test de connexion
# réels ne sont lancés (ils appelleraient Azure). Fragment de tests/security/access-matrix.sh.

# Page d'import : abonnements des entités de la session seulement, aucun secret affiché.
if [ "$ROLE" = manager ] || [ "$ROLE" = admin ]; then
  imp=$(page "$P/import.php")
  contains "import : abonnement Azure de A" "finops-azure-securite-a" oui "$imp"
  contains "import : abonnement Azure de B" "finops-azure-securite-b" $SEE_B "$imp"
  contains "import : aucun secret Azure en clair" "securiteAzureSecret" non "$imp"
fi
if [ "$ROLE" = admin ]; then
  conf=$(page "$P/config.php?tab=sources")
  contains "configuration : abonnements Azure" "finops-azure-securite-a" oui "$conf"
  contains "configuration : aucun secret Azure en clair" "securiteAzureSecret" non "$conf"
fi

# Lecture : droit d'import du plugin et entité de l'abonnement.
case $ROLE in none|reader)
  expect "front/azure.php : lecture de l'abonnement de A" 403 \
    "$(code -d "read=1&id=$(id azure_A)&_glpi_csrf_token=$(csrf)" "$P/azure.php")" ;;
esac
[ "$ROLE" != admin ] && expect "front/azure.php : lecture de l'abonnement de B" 403 \
  "$(code -d "read=1&id=$(id azure_B)&_glpi_csrf_token=$(csrf)" "$P/azure.php")"
expect "front/azure.php : lecture sans jeton CSRF" 403 \
  "$(code -H 'Sec-Fetch-Site: cross-site' -d "read=1&id=$(id azure_A)" "$P/azure.php")"

# Gestion des abonnements et test de connexion : droit de configuration de GLPI (aucun des profils
# de test sauf super-admin).
if [ "$ROLE" != admin ]; then
  expect "front/azure.php : ajout d'un abonnement" 403 \
    "$(code -d "add=1&name=x&entities_id=$(id a)&_glpi_csrf_token=$(csrf)" "$P/azure.php")"
  expect "front/azure.php : modification de l'abonnement de A" 403 \
    "$(code -d "update=1&id=$(id azure_A)&name=x&_glpi_csrf_token=$(csrf)" "$P/azure.php")"
  expect "front/azure.php : test de connexion de l'abonnement de A" 403 \
    "$(code -d "test=1&id=$(id azure_A)&_glpi_csrf_token=$(csrf)" "$P/azure.php")"
  expect "front/azure.php : suppression de l'abonnement de A" 403 \
    "$(code -d "purge=1&id=$(id azure_A)&_glpi_csrf_token=$(csrf)" "$P/azure.php")"
fi
