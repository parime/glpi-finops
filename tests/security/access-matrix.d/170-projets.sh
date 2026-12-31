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

# Issue #170 : estimation des projets, avec les données de setup.d/170-projets.php. Fragment de
# tests/security/access-matrix.sh (ROLE, P, id, code, csrf, expect, contains, tab, SEE_B, DENY).

pform=$P/estimate.form.php
project_tab() { tab Project 'GlpiPlugin%5CFinops%5CEstimate%241' "$(id "project_$1")"; }
project_csv() { echo "$P/estimate.export.php?itemtype=Project&items_id=$(id "project_$1")"; }
project_send() { code -d "$2&itemtype=Project&items_id=$(id "project_$1")&_glpi_csrf_token=$(csrf)" "$pform"; }

if [ "$ROLE" = none ]; then see=non status=403; else see=oui status=200; fi
contains "estimation du projet de A" "Projet estime A" "$see" "$(project_tab A)"
contains "changement de A lié au projet de A" "Changement de projet A" "$see" "$(project_tab A)"
contains "changement de B lié au projet de A" "Changement de projet B" "$SEE_B" "$(project_tab A)"
# 4321 : sans les milliers, séparés par une espace insécable selon le format de la personne.
contains "montant du changement de B lié au projet de A" "321.00" "$SEE_B" "$(project_tab A)"
contains "estimation du projet de B" "Projet estime B" "$SEE_B" "$(project_tab B)"
expect "front/estimate.export.php : projet de A" "$status" "$(code "$(project_csv A)")"
expect "front/estimate.export.php : projet de B" "$DENY" "$(code "$(project_csv B)")"

line="save_line=1&name=Projet+$ROLE&unit_price=1&price_unit=month&currency=EUR"
case $ROLE in
  none|reader)
    expect "front/estimate.form.php : ligne sur le projet de A" 403 "$(project_send A "$line")"
    expect "front/estimate.form.php : effacer l'estimation du projet de A" 403 "$(project_send A clear=1)"
    ;;
  manager|admin)
    expect "front/estimate.form.php : ligne sur le projet de A" 302 "$(project_send A "$line")"
    contains "ligne ajoutée au projet de A" "Projet $ROLE" oui "$(project_tab A)"
    ;;
esac
if [ "$ROLE" = manager ]; then
  expect "front/estimate.form.php : ligne sur le projet de B" 403 "$(project_send B "$line")"
fi
true
