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

# Issue #3 : comptes AWS Cost Explorer. Aucune lecture ni aucun test de connexion réels ne sont
# lancés (ils appelleraient AWS, chaque appel étant facturé). Fragment de
# tests/security/access-matrix.sh.

# Page d'import : comptes des entités de la session seulement, aucune clé affichée.
if [ "$ROLE" = manager ] || [ "$ROLE" = admin ]; then
  imp=$(page "$P/import.php")
  contains "import : compte AWS de A" "finops-aws-securite-a" oui "$imp"
  contains "import : compte AWS de B" "finops-aws-securite-b" $SEE_B "$imp"
  contains "import : aucune clé AWS en clair" "securiteAwsSecret" non "$imp"
  contains "import : aucun identifiant de clé AWS en clair" "AKIASECURITE" non "$imp"
fi
if [ "$ROLE" = admin ]; then
  conf=$(page "$P/config.php?tab=sources")
  contains "configuration : comptes AWS" "finops-aws-securite-a" oui "$conf"
  contains "configuration : aucune clé AWS en clair" "securiteAwsSecret" non "$conf"
  contains "configuration : aucun identifiant de clé AWS en clair" "AKIASECURITE" non "$conf"
fi

# Lecture : droit d'import du plugin et entité du compte.
case $ROLE in none|reader)
  expect "front/aws.php : lecture du compte de A" 403 \
    "$(code -d "read=1&id=$(id aws_A)&_glpi_csrf_token=$(csrf)" "$P/aws.php")" ;;
esac
[ "$ROLE" != admin ] && expect "front/aws.php : lecture du compte de B" 403 \
  "$(code -d "read=1&id=$(id aws_B)&_glpi_csrf_token=$(csrf)" "$P/aws.php")"
expect "front/aws.php : lecture sans jeton CSRF" 403 \
  "$(code -H 'Sec-Fetch-Site: cross-site' -d "read=1&id=$(id aws_A)" "$P/aws.php")"

# Gestion des comptes et test de connexion : droit de configuration de GLPI (aucun des profils de
# test sauf super-admin).
if [ "$ROLE" != admin ]; then
  expect "front/aws.php : ajout d'un compte" 403 \
    "$(code -d "add=1&name=x&entities_id=$(id a)&_glpi_csrf_token=$(csrf)" "$P/aws.php")"
  expect "front/aws.php : modification du compte de A" 403 \
    "$(code -d "update=1&id=$(id aws_A)&name=x&_glpi_csrf_token=$(csrf)" "$P/aws.php")"
  expect "front/aws.php : test de connexion du compte de A" 403 \
    "$(code -d "test=1&id=$(id aws_A)&_glpi_csrf_token=$(csrf)" "$P/aws.php")"
  expect "front/aws.php : suppression du compte de A" 403 \
    "$(code -d "purge=1&id=$(id aws_A)&_glpi_csrf_token=$(csrf)" "$P/aws.php")"
fi
