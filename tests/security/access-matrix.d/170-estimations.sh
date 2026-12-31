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

# Issue #170 : estimations avant déploiement, avec les données de setup.d/170-estimations.php. Fragment de
# tests/security/access-matrix.sh (ROLE, P, id, code, page, csrf, expect, contains, tab, SEE_B, DENY).

form=$P/estimate.form.php
estimate() { tab Change 'GlpiPlugin%5CFinops%5CEstimate%241' "$(id "estimate_$1")"; }
export_url() { echo "$P/estimate.export.php?itemtype=Change&items_id=$(id "estimate_$1")"; }
send() { code -d "$2&itemtype=Change&items_id=$(id "estimate_$1")&_glpi_csrf_token=$(csrf)" "$form"; }

# Onglet et export : droit FinOps et droit de lire le changement, jamais celui de l'autre entité.
if [ "$ROLE" = none ]; then see=non status=403; else see=oui status=200; fi
contains "estimation du changement de A" "Ressource securite A" "$see" "$(estimate A)"
contains "estimation du changement de B" "Ressource securite B" "$SEE_B" "$(estimate B)"
contains "budget visé par le changement de B" "Enveloppe estimation securite B" "$SEE_B" "$(estimate B)"
expect "front/estimate.export.php : changement de A" "$status" "$(code "$(export_url A)")"
expect "front/estimate.export.php : changement de B" "$DENY" "$(code "$(export_url B)")"
expect "front/estimate.export.php : type d'objet non prévu" 403 \
  "$(code "$P/estimate.export.php?itemtype=User&items_id=$(id manager)")"

# Écrire : droit UPDATE du plugin et droit de modifier le changement.
expect "front/estimate.form.php : ajouter sans jeton CSRF" 403 "$(code -H 'Sec-Fetch-Site: cross-site' \
  -d "save_line=1&name=x&itemtype=Change&items_id=$(id estimate_A)" "$form")"
new="save_line=1&name=Ligne+$ROLE&unit_price=1&price_unit=month&currency=EUR"
case $ROLE in
  none|reader)
    for write in "$new" "delete_line=1" "clear=1" "set_budget=1&target=" "add_grid=1" "import_infracost=1" \
      "search_azure=1" "add_azure=1"; do
      expect "front/estimate.form.php : ${write%%=*} sur le changement de A" 403 "$(send A "$write")"
    done
    ;;
  manager|admin)
    expect "front/estimate.form.php : ajouter une ligne au changement de A" 302 "$(send A "$new")"
    contains "ligne ajoutée au changement de A" "Ligne $ROLE" oui "$(estimate A)"
    # Recherche de prix publics non autorisée par la configuration : refusée avant tout appel.
    expect "front/estimate.form.php : prix publics désactivés" 403 \
      "$(send A "search_azure=1&region=westeurope&sku=Standard_D2s_v5&currency=EUR")"
    ;;
esac
if [ "$ROLE" = manager ]; then
  for write in "$new" "clear=1" "set_budget=1&target=" "import_infracost=1"; do
    expect "front/estimate.form.php : ${write%%=*} sur le changement de B" 403 "$(send B "$write")"
  done
fi

# Réglages : droit de configuration de GLPI.
if [ "$ROLE" != admin ]; then
  expect "front/config.php : réglages des estimations" 403 \
    "$(code -d "update_estimates=1&estimates=0&_glpi_csrf_token=$(csrf)" "$P/config.php")"
fi
true
