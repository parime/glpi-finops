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

# Issue #9 : budgets et alertes, avec les données de setup.d/9-budgets.php.
# Fragment de tests/security/access-matrix.sh (ROLE, P, id, code, page, csrf, expect, contains, readable,
# SEE_B, DENY).

readable front/budget.php

# Budgets de B : jamais visibles hors super-admin ; la fiche d'un budget de B est refusée.
if [ "$ROLE" != none ]; then
  list=$(page "$P/budget.php")
  contains "budgets : budget de A" "Budget securite A" oui "$list"
  contains "budgets : budget de B" "Budget securite B" $SEE_B "$list"
  contains "budgets : filtre des dépassés" "Budget securite A" oui "$(page "$P/budget.php?status=exceeded")"
  expect "front/budget.php : budget de A" 200 "$(code "$P/budget.php?id=$(id budget_A)")"
fi
[ "$ROLE" = none ] && expect "front/budget.php : budget de A sans droit" 403 "$(code "$P/budget.php?id=$(id budget_A)")"
expect "front/budget.php : budget de B" "$DENY" "$(code "$P/budget.php?id=$(id budget_B)")"

# Créer, modifier, vérifier : droit UPDATE du plugin ; supprimer : droit PURGE ; toujours l'entité du budget.
new="add=1&name=Budget+cree+$ROLE&scope_type=entity&period=month&amount=50&currency=EUR&_glpi_csrf_token=$(csrf)"
expect "front/budget.php : créer sans jeton CSRF" 403 \
  "$(code -H 'Sec-Fetch-Site: cross-site' -d "add=1&name=x&entities_id=$(id a)&scope_type=entity&period=month&amount=5" "$P/budget.php")"
case $ROLE in
  none|reader)
    expect "front/budget.php : créer un budget" 403 "$(code -d "$new&entities_id=$(id a)" "$P/budget.php")"
    expect "front/budget.php : modifier le budget de A" 403 \
      "$(code -d "update=1&id=$(id budget_A)&name=x&_glpi_csrf_token=$(csrf)" "$P/budget.php")"
    expect "front/budget.php : supprimer le budget de A" 403 \
      "$(code -d "purge=1&id=$(id budget_A)&_glpi_csrf_token=$(csrf)" "$P/budget.php")"
    expect "front/budget.php : vérifier maintenant" 403 "$(code -d "check=1&_glpi_csrf_token=$(csrf)" "$P/budget.php")"
    ;;
  manager|admin)
    expect "front/budget.php : créer un budget dans A" 302 "$(code -d "$new&entities_id=$(id a)" "$P/budget.php")"
    contains "budget créé dans A visible" "Budget cree $ROLE" oui "$(page "$P/budget.php")"
    expect "front/budget.php : vérifier maintenant" 302 "$(code -d "check=1&_glpi_csrf_token=$(csrf)" "$P/budget.php")"
    # Historique des alertes du budget de A : sa table n'apparaît qu'avec au moins une alerte.
    contains "alerte enregistrée pour le budget de A" 'table table-sm' oui "$(page "$P/budget.php?id=$(id budget_A)")"
    ;;
esac
if [ "$ROLE" = manager ]; then
  # Entité B : création refusée, modification et suppression refusées.
  code -d "add=1&name=Budget+cree+B&entities_id=$(id b)&scope_type=entity&period=month&amount=50&_glpi_csrf_token=$(csrf)" \
    "$P/budget.php" > /dev/null
  contains "budget créé dans B refusé" "Budget cree B" non "$(page "$P/budget.php")"
  expect "front/budget.php : modifier le budget de B" 403 \
    "$(code -d "update=1&id=$(id budget_B)&name=x&_glpi_csrf_token=$(csrf)" "$P/budget.php")"
  expect "front/budget.php : supprimer le budget de B" 403 \
    "$(code -d "purge=1&id=$(id budget_B)&_glpi_csrf_token=$(csrf)" "$P/budget.php")"
fi
