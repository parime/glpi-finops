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

# Issue #167 : coûts unitaires, avec les données de setup.d/167-unit-costs.php.
# Fragment de tests/security/access-matrix.sh (ROLE, P, id, code, page, csrf, expect, contains, readable,
# SEE_B, DENY).

readable front/unitcost.php

if [ "$ROLE" != none ]; then
  list=$(page "$P/unitcost.php")
  contains "coûts unitaires : métrique de A" "Metrique securite A" oui "$list"
  contains "coûts unitaires : métrique de B" "Metrique securite B" $SEE_B "$list"
  expect "front/unitcost.php : métrique de A" 200 "$(code "$P/unitcost.php?id=$(id metric_A)")"
fi
[ "$ROLE" = none ] && expect "front/unitcost.php : métrique de A sans droit" 403 "$(code "$P/unitcost.php?id=$(id metric_A)")"
expect "front/unitcost.php : métrique de B" "$DENY" "$(code "$P/unitcost.php?id=$(id metric_B)")"

value="save_value=1&month=2026-01&value=5&_glpi_csrf_token=$(csrf)"
case $ROLE in
  none|reader)
    expect "front/unitcost.php : créer une métrique" 403 \
      "$(code -d "add=1&name=x&unit=u&entities_id=$(id a)&_glpi_csrf_token=$(csrf)" "$P/unitcost.php")"
    expect "front/unitcost.php : saisir une valeur" 403 "$(code -d "$value&id=$(id metric_A)" "$P/unitcost.php")"
    expect "front/unitcost.php : supprimer" 403 \
      "$(code -d "purge=1&id=$(id metric_A)&_glpi_csrf_token=$(csrf)" "$P/unitcost.php")"
    expect "front/unitcost.php : vérifier maintenant" 403 "$(code -d "check=1&_glpi_csrf_token=$(csrf)" "$P/unitcost.php")"
    ;;
  manager|admin)
    expect "front/unitcost.php : saisir une valeur dans A" 302 "$(code -d "$value&id=$(id metric_A)" "$P/unitcost.php")"
    expect "front/unitcost.php : vérifier maintenant" 302 "$(code -d "check=1&_glpi_csrf_token=$(csrf)" "$P/unitcost.php")"
    ;;
esac
if [ "$ROLE" = manager ]; then
  expect "front/unitcost.php : saisir une valeur dans B" 403 "$(code -d "$value&id=$(id metric_B)" "$P/unitcost.php")"
  expect "front/unitcost.php : supprimer la métrique de B" 403 \
    "$(code -d "purge=1&id=$(id metric_B)&_glpi_csrf_token=$(csrf)" "$P/unitcost.php")"
fi
