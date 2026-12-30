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

# Issue #156 : tarifs par catégorie, relevé PDF et vue client, avec les données de setup.d/138, 156 et
# 166. Fragment de tests/security/access-matrix.sh (ROLE, P, id, code, page, csrf, expect, contains).
# La vue client a son propre droit : seul le profil lecteur l'a (setup.d/156-forfaits-suite.php).

customer=$P/customercredit.php
case $ROLE in
  reader)
    expect "front/customercredit.php : vue client" 200 "$(code "$customer")"
    contains "vue client : forfait de A" "Forfait securite A" oui "$(page "$customer")"
    contains "vue client : forfait de B" "Forfait securite B" non "$(page "$customer")"
    contains "vue client : ticket illisible" "Ticket forfait securite A" non "$(page "$customer")"
    expect "front/customercredit.php : forfait de B" 403 "$(code "$customer?id=$(id timecredit_B)")"
    ;;
  none|manager)
    expect "front/customercredit.php : sans le droit de la vue client" 403 "$(code "$customer")"
    expect "front/customercredit.php : forfait de A sans ce droit" 403 "$(code "$customer?id=$(id timecredit_A)")"
    ;;
esac

rate="add_rate=1&id=$(id timecredit_A)&taskcategories_id=0&category_rate=50&rate_begin=2027-01-01"
expect "front/timecredit.php : tarif sans jeton CSRF" 403 \
  "$(code -H 'Sec-Fetch-Site: cross-site' -d "$rate" "$P/timecredit.php")"
case $ROLE in
  none|reader)
    expect "front/timecredit.php : ajouter un tarif" 403 "$(code -d "$rate&_glpi_csrf_token=$(csrf)" "$P/timecredit.php")"
    expect "front/timecredit.php : supprimer un tarif" 403 \
      "$(code -d "delete_rate=1&id=$(id timecredit_A)&_glpi_csrf_token=$(csrf)" "$P/timecredit.php")"
    ;;
  manager)
    expect "front/timecredit.php : ajouter un tarif au forfait de A" 302 \
      "$(code -d "$rate&_glpi_csrf_token=$(csrf)" "$P/timecredit.php")"
    expect "front/timecredit.php : ajouter un tarif au forfait de B" 403 \
      "$(code -d "add_rate=1&id=$(id timecredit_B)&category_rate=5&rate_begin=2027-01-01&_glpi_csrf_token=$(csrf)" "$P/timecredit.php")"
    ;;
esac

pdf_month=$(date -d "$(date +%Y-%m-15) -1 month" +%Y-%m)
pdf="format=pdf&recursive=0&month=$pdf_month"
if [ "$ROLE" = admin ]; then
  contains "relevé PDF de A" "%PDF-" oui "$(page "$P/supporttime.export.php?$pdf&entity=$(id a)" | head -c 5)"
else
  expect "front/supporttime.export.php : relevé PDF de A" 403 "$(code "$P/supporttime.export.php?$pdf&entity=$(id a)")"
  expect "front/supporttime.export.php : relevé PDF de B" 403 "$(code "$P/supporttime.export.php?$pdf&entity=$(id b)")"
fi
