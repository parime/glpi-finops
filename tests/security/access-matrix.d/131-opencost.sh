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

# Issue #131 : clusters Kubernetes lus par OpenCost. Aucune lecture réelle n'est lancée (elle appellerait OpenCost).
# Fragment de tests/security/access-matrix.sh.

# Coûts par namespace : droit de lecture du plugin et entité du cluster.
readable "front/opencost.php?id=$(id opencost_A)"
[ "$ROLE" != none ] && expect "front/opencost.php : cluster de B" $DENY "$(code "$P/opencost.php?id=$(id opencost_B)")"
if [ "$ROLE" != none ]; then
  oc=$(page "$P/opencost.php?id=$(id opencost_A)")
  contains "OpenCost : namespace de A" "namespace-securite-a" oui "$oc"
  contains "OpenCost : aucun jeton en clair" "securiteOpenCostToken" non "$oc"
fi

# Page d'import : clusters des entités de la session seulement.
if [ "$ROLE" = manager ] || [ "$ROLE" = admin ]; then
  imp=$(page "$P/import.php")
  contains "import : cluster OpenCost de A" "finops-opencost-securite-a" oui "$imp"
  contains "import : cluster OpenCost de B" "finops-opencost-securite-b" $SEE_B "$imp"
fi
if [ "$ROLE" = admin ]; then
  conf=$(page "$P/config.php?tab=sources")
  contains "configuration : clusters OpenCost" "finops-opencost-securite-a" oui "$conf"
  contains "configuration : aucun jeton OpenCost en clair" "securiteOpenCostToken" non "$conf"
fi

# Lecture : droit d'import du plugin et entité du cluster.
case $ROLE in none|reader)
  expect "front/opencost.php : lecture du cluster de A" 403 \
    "$(code -d "read=1&id=$(id opencost_A)&_glpi_csrf_token=$(csrf)" "$P/opencost.php")" ;;
esac
[ "$ROLE" != admin ] && expect "front/opencost.php : lecture du cluster de B" 403 \
  "$(code -d "read=1&id=$(id opencost_B)&_glpi_csrf_token=$(csrf)" "$P/opencost.php")"
expect "front/opencost.php : lecture sans jeton CSRF" 403 \
  "$(code -H 'Sec-Fetch-Site: cross-site' -d "read=1&id=$(id opencost_A)" "$P/opencost.php")"

# Rattachement : droit de modifier les ressources du plugin et entité du cluster.
case $ROLE in none|reader)
  expect "front/opencost.php : rattacher les namespaces de A" 403 \
    "$(code -d "link_all=1&id=$(id opencost_A)&_glpi_csrf_token=$(csrf)" "$P/opencost.php")" ;;
esac
[ "$ROLE" != admin ] && expect "front/opencost.php : rattacher les namespaces de B" 403 \
  "$(code -d "link_all=1&id=$(id opencost_B)&_glpi_csrf_token=$(csrf)" "$P/opencost.php")"

# Gestion des clusters : droit de configuration de GLPI (aucun des profils de test sauf super-admin).
if [ "$ROLE" != admin ]; then
  expect "front/opencost.php : ajout d'un cluster" 403 \
    "$(code -d "add=1&name=x&entities_id=$(id a)&api_host=x.example.test&currency=EUR&_glpi_csrf_token=$(csrf)" "$P/opencost.php")"
  expect "front/opencost.php : modification du cluster de A" 403 \
    "$(code -d "update=1&id=$(id opencost_A)&name=x&_glpi_csrf_token=$(csrf)" "$P/opencost.php")"
  expect "front/opencost.php : suppression du cluster de A" 403 \
    "$(code -d "purge=1&id=$(id opencost_A)&_glpi_csrf_token=$(csrf)" "$P/opencost.php")"
fi
