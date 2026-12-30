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

# Issue #27 : organisations Scaleway. Aucune lecture ni aucun test réel n'est lancé (il appellerait Scaleway).
# Fragment de tests/security/access-matrix.sh.

# Page d'import : comptes des entités de la session seulement, aucune clé affichée.
if [ "$ROLE" = manager ] || [ "$ROLE" = admin ]; then
  imp=$(page "$P/import.php")
  contains "import : compte Scaleway de A" "finops-scaleway-securite-a" oui "$imp"
  contains "import : compte Scaleway de B" "finops-scaleway-securite-b" $SEE_B "$imp"
  contains "import : aucune clé Scaleway en clair" "securiteCleScaleway" non "$imp"
fi
if [ "$ROLE" = admin ]; then
  conf=$(page "$P/config.php?tab=sources")
  contains "configuration : comptes Scaleway" "finops-scaleway-securite-a" oui "$conf"
  contains "configuration : aucune clé Scaleway en clair" "securiteCleScaleway" non "$conf"
fi

# Lecture : droit d'import du plugin et entité du compte.
case $ROLE in none|reader)
  expect "front/scaleway.php : lecture du compte de A" 403 \
    "$(code -d "read=1&id=$(id scaleway_A)&_glpi_csrf_token=$(csrf)" "$P/scaleway.php")" ;;
esac
[ "$ROLE" != admin ] && expect "front/scaleway.php : lecture du compte de B" 403 \
  "$(code -d "read=1&id=$(id scaleway_B)&_glpi_csrf_token=$(csrf)" "$P/scaleway.php")"
expect "front/scaleway.php : lecture sans jeton CSRF" 403 \
  "$(code -H 'Sec-Fetch-Site: cross-site' -d "read=1&id=$(id scaleway_A)" "$P/scaleway.php")"

# Gestion des comptes : droit de configuration de GLPI (aucun des profils de test sauf super-admin).
if [ "$ROLE" != admin ]; then
  expect "front/scaleway.php : ajout d'un compte" 403 \
    "$(code -d "add=1&name=x&entities_id=$(id a)&_glpi_csrf_token=$(csrf)" "$P/scaleway.php")"
  expect "front/scaleway.php : modification du compte de A" 403 \
    "$(code -d "update=1&id=$(id scaleway_A)&name=x&_glpi_csrf_token=$(csrf)" "$P/scaleway.php")"
  expect "front/scaleway.php : test du compte de A" 403 \
    "$(code -d "test=1&id=$(id scaleway_A)&_glpi_csrf_token=$(csrf)" "$P/scaleway.php")"
  expect "front/scaleway.php : suppression du compte de A" 403 \
    "$(code -d "purge=1&id=$(id scaleway_A)&_glpi_csrf_token=$(csrf)" "$P/scaleway.php")"
fi
