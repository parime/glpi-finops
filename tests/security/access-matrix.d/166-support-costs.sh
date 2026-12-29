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

# Issue #166 : coûts du support et relevé du temps passé, avec les données de setup.d/166-support-costs.php.
# Fragment de tests/security/access-matrix.sh (ROLE, P, id, code, page, csrf, expect, contains, readable,
# SEE_B, DENY). Les profils de test n'ont aucun droit sur les tickets : les pages s'ouvrent, sans donnée.

readable front/supportcost.php front/supportcost.export.php front/supporttime.php

expect "front/supportcost.php : entité B" "$DENY" "$(code "$P/supportcost.php?entity=$(id b)")"
expect "front/supportcost.export.php : entité B" "$DENY" "$(code "$P/supportcost.export.php?entity=$(id b)")"
expect "front/supporttime.php : entité B" "$DENY" "$(code "$P/supporttime.php?entity=$(id b)")"
expect "front/supporttime.export.php : entité B" "$DENY" "$(code "$P/supporttime.export.php?entity=$(id b)")"

support_month=$(date -d "$(date +%Y-%m-15) -1 month" +%Y-%m)
support="entity=$(id a)&recursive=0&month=$support_month"
expect "front/supporttime.form.php : clore sans jeton CSRF" 403 \
  "$(code -H 'Sec-Fetch-Site: cross-site' -d "close=1&$support" "$P/supporttime.form.php")"
if [ "$ROLE" = admin ]; then
  contains "temps passé : ticket de A" "Ticket support securite A" oui "$(page "$P/supporttime.php?$support")"
  contains "temps passé : ticket de B absent du relevé de A" "Ticket support securite B" non "$(page "$P/supporttime.php?$support")"
  expect "front/supporttime.export.php : relevé de A" 200 "$(code "$P/supporttime.export.php?$support")"
  expect "front/supporttime.form.php : clore" 302 "$(code -d "close=1&$support&_glpi_csrf_token=$(csrf)" "$P/supporttime.form.php")"
  contains "temps passé : mois clos" 'name="reopen"' oui "$(page "$P/supporttime.php?$support")"
  expect "front/supporttime.form.php : rouvrir" 302 "$(code -d "reopen=1&$support&_glpi_csrf_token=$(csrf)" "$P/supporttime.form.php")"
  contains "temps passé : mois rouvert" 'name="reopen"' non "$(page "$P/supporttime.php?$support")"
  expect "front/config.php : onglet Support" 200 "$(code "$P/config.php?tab=support")"
else
  # Ni la page, ni le fichier, ni la clôture sans le droit de GLPI sur les tâches des tickets.
  contains "temps passé : ticket de A illisible" "Ticket support securite A" non "$(page "$P/supporttime.php?$support")"
  expect "front/supporttime.export.php : relevé de A" 403 "$(code "$P/supporttime.export.php?$support")"
  expect "front/supporttime.export.php : export comptable" 403 \
    "$(code -d "accounting=1&$support&_glpi_csrf_token=$(csrf)" "$P/supporttime.export.php")"
  expect "front/supporttime.form.php : clore" 403 "$(code -d "close=1&$support&_glpi_csrf_token=$(csrf)" "$P/supporttime.form.php")"
  expect "front/supporttime.form.php : rouvrir" 403 "$(code -d "reopen=1&$support&_glpi_csrf_token=$(csrf)" "$P/supporttime.form.php")"
  expect "front/config.php : tarifs du support" 403 \
    "$(code -d "update_support=1&support_rate=5&_glpi_csrf_token=$(csrf)" "$P/config.php")"
fi
