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

# Issue #168 : étiquettes virtuelles, avec les données de setup.d/168-virtual-tags.php.
# Fragment de tests/security/access-matrix.sh (ROLE, P, id, code, page, csrf, expect, contains, readable,
# SEE_B, DENY).

readable front/virtualtag.php

vt="$P/virtualtag.php"
month="from=2026-08&to=2026-08"
rows="rows[0][conditions][0][field]=service&rows[0][conditions][0][operator]=is"
rows="$rows&rows[0][conditions][0][value]=Compute&rows[0][value]=VALEUR-APERCU"
if [ "$ROLE" = none ]; then
  expect "front/virtualtag.php : étiquette de A sans droit" 403 "$(code "$vt?id=$(id virtual_A)")"
else
  list=$(page "$vt?id=$(id virtual_A)&$month")
  contains "étiquettes virtuelles : celle de A" "secu-virtuelle-a" oui "$list"
  contains "étiquettes virtuelles : celle de B" "secu-virtuelle-b" $SEE_B "$list"
  # Effet : 30 EUR répartis par la règle, 42 EUR en tout.
  contains "étiquettes virtuelles : effet sur A" "30.00 EUR" oui "$list"
  back=$(page "$P/allocation.php?$month&dimension=tag&tag_key=secu-virtuelle-a")
  contains "répartition par l'étiquette virtuelle de A" "VALEUR-SECU-A" oui "$back"
  back=$(page "$P/allocation.php?$month&dimension=tag&tag_key=secu-virtuelle-b")
  contains "répartition par l'étiquette virtuelle de B" "VALEUR-SECU-B" $SEE_B "$back"
  # Identifiant 0 : un nouvel objet pour GLPI, jamais une étiquette.
  expect "front/virtualtag.php : identifiant 0" 404 "$(code "$vt?id=0")"
  for action in preview save purge; do
    expect "front/virtualtag.php : $action de l'identifiant 0" 404 \
      "$(code -d "$action=1&id=0&name=x&_glpi_csrf_token=$(csrf)" "$vt")"
  done
fi
expect "front/virtualtag.php : étiquette de B" "$DENY" "$(code "$vt?id=$(id virtual_B)")"

new="name=creee-$ROLE&$rows&$month"
expect "front/virtualtag.php : créer sans jeton CSRF" 403 \
  "$(code -H 'Sec-Fetch-Site: cross-site' -d "save=1&$new&entities_id=$(id a)" "$vt")"
case $ROLE in
  none|reader)
    for action in preview save; do
      expect "front/virtualtag.php : $action d'une nouvelle étiquette" 403 \
        "$(code -d "$action=1&$new&entities_id=$(id a)&_glpi_csrf_token=$(csrf)" "$vt")"
      expect "front/virtualtag.php : $action de l'étiquette de A" 403 \
        "$(code -d "$action=1&id=$(id virtual_A)&$new&_glpi_csrf_token=$(csrf)" "$vt")"
    done
    expect "front/virtualtag.php : supprimer l'étiquette de A" 403 \
      "$(code -d "purge=1&id=$(id virtual_A)&_glpi_csrf_token=$(csrf)" "$vt")"
    ;;
  manager|admin)
    expect "front/virtualtag.php : aperçu dans A" 200 \
      "$(code -d "preview=1&$new&entities_id=$(id a)&_glpi_csrf_token=$(csrf)" "$vt")"
    contains "aperçu : rien n'est enregistré" "creee-$ROLE" non "$(page "$vt")"
    expect "front/virtualtag.php : créer dans A" 302 \
      "$(code -d "save=1&$new&entities_id=$(id a)&_glpi_csrf_token=$(csrf)" "$vt")"
    contains "étiquette créée dans A visible" "creee-$ROLE" oui "$(page "$vt")"
    ;;
esac
if [ "$ROLE" = manager ]; then
  for action in preview save; do
    expect "front/virtualtag.php : $action dans B" 403 \
      "$(code -d "$action=1&$new&entities_id=$(id b)&_glpi_csrf_token=$(csrf)" "$vt")"
    expect "front/virtualtag.php : $action de l'étiquette de B" 403 \
      "$(code -d "$action=1&id=$(id virtual_B)&$new&_glpi_csrf_token=$(csrf)" "$vt")"
  done
  expect "front/virtualtag.php : supprimer l'étiquette de B" 403 \
    "$(code -d "purge=1&id=$(id virtual_B)&_glpi_csrf_token=$(csrf)" "$vt")"
fi
:
