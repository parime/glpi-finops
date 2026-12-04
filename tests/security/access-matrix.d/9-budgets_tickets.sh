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

# Issue #9 : ticket proposé pour un budget en dépassement (budgets de setup.d/9-budgets.php). Créé
# seulement sur la demande de l'utilisateur : lecture du budget et droit de créer un ticket. Les
# profils de test du plugin n'ont pas le droit de créer un ticket : seul le super-admin y parvient.
# Fragment de tests/security/access-matrix.sh.

expect "front/budget.php : ticket sans jeton CSRF" 403 \
  "$(code -H 'Sec-Fetch-Site: cross-site' -d "create_ticket=1&id=$(id budget_A)" "$P/budget.php")"
case $ROLE in
  none|reader|manager)
    expect "front/budget.php : ticket pour le budget de A sans droit sur les tickets" 403 \
      "$(code -d "create_ticket=1&_glpi_csrf_token=$(csrf)&id=$(id budget_A)" "$P/budget.php")"
    ;;
  admin)
    expect "front/budget.php : ticket pour le budget de A" 302 "$(code -d "create_ticket=1&_glpi_csrf_token=$(csrf)&id=$(id budget_A)" "$P/budget.php")"
    # Le ticket est relié au budget : la fiche du budget le liste.
    contains "ticket relié au budget de A" 'ti ti-ticket me-1"></i>#' oui "$(page "$P/budget.php?id=$(id budget_A)")"
    ;;
esac
if [ "$ROLE" = manager ]; then
  expect "front/budget.php : ticket pour le budget de B" 403 "$(code -d "create_ticket=1&_glpi_csrf_token=$(csrf)&id=$(id budget_B)" "$P/budget.php")"
fi
