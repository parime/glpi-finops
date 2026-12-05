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

# Issue #7 : showback et chargeback, avec les données de setup.d/7-allocation.php.
# Fragment de tests/security/access-matrix.sh (ROLE, P, id, code, page, csrf, expect, contains, readable,
# SEE_B, DENY).

readable front/allocation.php

month="from=2026-08&to=2026-08"
# Showback : coûts de B jamais visibles hors super-admin, ni à l'écran ni dans l'export CSV.
if [ "$ROLE" != none ]; then
  list=$(page "$P/allocation.php?$month&dimension=cost_center")
  contains "répartition : centre de coût de A" "CC-SECU-A" oui "$list"
  contains "répartition : centre de coût de B" "CC-SECU-B" $SEE_B "$list"
  contains "répartition : règle de A" "Regle securite A" oui "$list"
  contains "répartition : règle de B" "Regle securite B" $SEE_B "$list"
  csv=$(page "$P/allocation.php?$month&dimension=cost_center&export=showback")
  contains "export showback : centre de coût de A" "CC-SECU-A" oui "$csv"
  contains "export showback : centre de coût de B" "CC-SECU-B" $SEE_B "$csv"
  expect "front/allocation.php : relevé de la règle de A" 200 "$(code "$P/allocation.php?$month&rule=$(id rule_A)")"
  expect "front/allocation.php : export de la règle de A" 200 \
    "$(code "$P/allocation.php?$month&rule=$(id rule_A)&export=chargeback")"
fi
if [ "$ROLE" = none ]; then
  expect "front/allocation.php : export sans droit" 403 "$(code "$P/allocation.php?$month&export=showback")"
  expect "front/allocation.php : règle de A sans droit" 403 "$(code "$P/allocation.php?rule=$(id rule_A)")"
fi
expect "front/allocation.php : règle de B" "$DENY" "$(code "$P/allocation.php?rule=$(id rule_B)")"
expect "front/allocation.php : export de la règle de B" "$DENY" \
  "$(code "$P/allocation.php?rule=$(id rule_B)&export=chargeback")"

# Créer et modifier une règle : droit UPDATE du plugin ; supprimer : droit PURGE ; toujours l'entité de la règle.
new="add=1&name=Regle+creee+$ROLE&dimension=cost_center&shared_scope=none&method=direct&_glpi_csrf_token=$(csrf)"
expect "front/allocation.php : créer sans jeton CSRF" 403 \
  "$(code -H 'Sec-Fetch-Site: cross-site' -d "add=1&name=x&entities_id=$(id a)&dimension=cost_center" "$P/allocation.php")"
case $ROLE in
  none|reader)
    expect "front/allocation.php : créer une règle" 403 "$(code -d "$new&entities_id=$(id a)" "$P/allocation.php")"
    expect "front/allocation.php : modifier la règle de A" 403 \
      "$(code -d "update=1&id=$(id rule_A)&name=x&_glpi_csrf_token=$(csrf)" "$P/allocation.php")"
    expect "front/allocation.php : supprimer la règle de A" 403 \
      "$(code -d "purge=1&id=$(id rule_A)&_glpi_csrf_token=$(csrf)" "$P/allocation.php")"
    ;;
  manager|admin)
    expect "front/allocation.php : créer une règle dans A" 302 "$(code -d "$new&entities_id=$(id a)" "$P/allocation.php")"
    contains "règle créée dans A visible" "Regle creee $ROLE" oui "$(page "$P/allocation.php")"
    ;;
esac
if [ "$ROLE" = manager ]; then
  code -d "add=1&name=Regle+creee+B&entities_id=$(id b)&dimension=cost_center&_glpi_csrf_token=$(csrf)" \
    "$P/allocation.php" > /dev/null
  contains "règle créée dans B refusée" "Regle creee B" non "$(page "$P/allocation.php")"
  expect "front/allocation.php : modifier la règle de B" 403 \
    "$(code -d "update=1&id=$(id rule_B)&name=x&_glpi_csrf_token=$(csrf)" "$P/allocation.php")"
  expect "front/allocation.php : supprimer la règle de B" 403 \
    "$(code -d "purge=1&id=$(id rule_B)&_glpi_csrf_token=$(csrf)" "$P/allocation.php")"
fi
