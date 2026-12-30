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

# Issue #169 : vues de coûts enregistrées, avec les données de setup.d/169-cost-views.php.
# Fragment de tests/security/access-matrix.sh (ROLE, P, id, code, page, csrf, expect, contains, readable,
# DENY).

readable front/costview.php

if [ "$ROLE" = none ]; then
  expect "front/costview.php : vue de A sans droit" 403 "$(code "$P/costview.php?id=$(id view_A)")"
  expect "front/costview.export.php : vue de A sans droit" 403 "$(code "$P/costview.export.php?id=$(id view_A)")"
else
  expect "front/costview.php : vue reçue dans A" 200 "$(code "$P/costview.php?id=$(id view_A)")"
  expect "front/costview.export.php : vue reçue dans A" 200 "$(code "$P/costview.export.php?id=$(id view_A)")"
fi
expect "front/costview.php : vue de B" "$DENY" "$(code "$P/costview.php?id=$(id view_B)")"
expect "front/costview.export.php : vue de B" "$DENY" "$(code "$P/costview.export.php?id=$(id view_B)")"
# Vue personnelle d'une autre personne : refusée même à qui lit l'entité.
expect "front/costview.php : vue personnelle d'un autre" "$DENY" "$(code "$P/costview.php?id=$(id view_private)")"
expect "front/costview.export.php : vue personnelle d'un autre" "$DENY" \
  "$(code "$P/costview.export.php?id=$(id view_private)")"

if [ "$ROLE" != none ]; then
  # Identifiant 0 : un nouvel objet pour GLPI, jamais une vue.
  expect "front/costview.export.php : identifiant 0" 404 "$(code "$P/costview.export.php?id=0")"
  expect "front/costview.php : destinataire d'une vue 0" 404 \
    "$(code -d "add_me=1&id=0&_glpi_csrf_token=$(csrf)" "$P/costview.php")"
fi
if [ "$ROLE" != admin ]; then
  for action in update add_me add_user add_group remove_recipient purge; do
    expect "front/costview.php : $action sur la vue d'un autre" 403 \
      "$(code -d "$action=1&id=$(id view_A)&name=x&users_id=$(id reader)&_glpi_csrf_token=$(csrf)" "$P/costview.php")"
  done
fi
[ "$ROLE" = none ] && expect "front/costview.php : créer une vue sans droit" 403 \
  "$(code -d "add=1&name=x&entities_id=$(id a)&_glpi_csrf_token=$(csrf)" "$P/costview.php")"
:
