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

# Issue #138 : forfaits de temps, avec les données de setup.d/138-time-credits.php.
# Fragment de tests/security/access-matrix.sh (ROLE, P, id, code, page, csrf, expect, contains, tab,
# readable, SEE_B, DENY). Les profils de test n'ont aucun droit sur les contrats ni les tickets.

readable front/timecredit.php

if [ "$ROLE" != none ]; then
  list=$(page "$P/timecredit.php")
  contains "forfaits : forfait de A" "Forfait securite A" oui "$list"
  contains "forfaits : forfait de B" "Forfait securite B" $SEE_B "$list"
  expect "front/timecredit.php : forfait de A" 200 "$(code "$P/timecredit.php?id=$(id timecredit_A)")"
  expect "front/timecredit.php : relevé CSV de A" 200 "$(code "$P/timecredit.php?id=$(id timecredit_A)&export=csv")"
fi
[ "$ROLE" = none ] && expect "front/timecredit.php : forfait de A sans droit" 403 "$(code "$P/timecredit.php?id=$(id timecredit_A)")"
expect "front/timecredit.php : forfait de B" "$DENY" "$(code "$P/timecredit.php?id=$(id timecredit_B)")"
expect "front/timecredit.php : relevé CSV de B" "$DENY" "$(code "$P/timecredit.php?id=$(id timecredit_B)&export=csv")"

expect "front/timecredit.php : créer sans jeton CSRF" 403 \
  "$(code -H 'Sec-Fetch-Site: cross-site' -d "add=1&contracts_id=$(id contract_A)&begin_date=2027-01-01&end_date=2027-12-31&quantity=5" "$P/timecredit.php")"
new="add=1&contracts_id=$(id contract_A)&name=Forfait+cree+$ROLE&begin_date=2027-01-01&end_date=2027-12-31&unit=hour&quantity=5&_glpi_csrf_token=$(csrf)"
exclude="exclude_task=1&tickettasks_id=$(id timecredit_task)&reason=test&_glpi_csrf_token=$(csrf)"
case $ROLE in
  none|reader)
    expect "front/timecredit.php : créer un forfait" 403 "$(code -d "$new" "$P/timecredit.php")"
    expect "front/timecredit.php : modifier le forfait de A" 403 \
      "$(code -d "update=1&id=$(id timecredit_A)&quantity=9&_glpi_csrf_token=$(csrf)" "$P/timecredit.php")"
    expect "front/timecredit.php : supprimer le forfait de A" 403 \
      "$(code -d "purge=1&id=$(id timecredit_A)&_glpi_csrf_token=$(csrf)" "$P/timecredit.php")"
    expect "front/timecredit.php : vérifier maintenant" 403 "$(code -d "check=1&_glpi_csrf_token=$(csrf)" "$P/timecredit.php")"
    expect "front/timecredit.php : ne pas décompter une tâche" 403 "$(code -d "$exclude" "$P/timecredit.php")"
    ;;
  manager)
    # Droit UPDATE du plugin, mais ni le contrat de B ni le ticket ne lui sont lisibles.
    expect "front/timecredit.php : créer sur un contrat illisible" 403 "$(code -d "${new/id=$(id contract_A)/id=$(id contract_B)}" "$P/timecredit.php")"
    expect "front/timecredit.php : ne pas décompter la tâche d'un ticket illisible" 403 "$(code -d "$exclude" "$P/timecredit.php")"
    expect "front/timecredit.php : modifier le forfait de A" 302 \
      "$(code -d "update=1&id=$(id timecredit_A)&quantity=1&_glpi_csrf_token=$(csrf)" "$P/timecredit.php")"
    expect "front/timecredit.php : modifier le forfait de B" 403 \
      "$(code -d "update=1&id=$(id timecredit_B)&quantity=9&_glpi_csrf_token=$(csrf)" "$P/timecredit.php")"
    expect "front/timecredit.php : supprimer le forfait de B" 403 \
      "$(code -d "purge=1&id=$(id timecredit_B)&_glpi_csrf_token=$(csrf)" "$P/timecredit.php")"
    expect "front/timecredit.php : vérifier maintenant" 302 "$(code -d "check=1&_glpi_csrf_token=$(csrf)" "$P/timecredit.php")"
    ;;
  admin)
    expect "front/timecredit.php : créer un forfait sur le contrat de A" 302 "$(code -d "$new" "$P/timecredit.php")"
    contains "forfait créé visible" "Forfait cree admin" oui "$(page "$P/timecredit.php")"
    expect "front/timecredit.php : ne pas décompter une tâche" 302 "$(code -d "$exclude" "$P/timecredit.php")"
    contains "onglet du ticket : tâche non décomptée" "ti-arrow-back-up" oui \
      "$(tab Ticket 'GlpiPlugin%5CFinops%5CTimeCredit$1' "$(id timecredit_ticket)")"
    expect "front/timecredit.php : décompter de nouveau" 302 \
      "$(code -d "include_task=1&tickettasks_id=$(id timecredit_task)&_glpi_csrf_token=$(csrf)" "$P/timecredit.php")"
    contains "onglet du contrat : forfait de A" "Forfait securite A" oui \
      "$(tab Contract 'GlpiPlugin%5CFinops%5CTimeCredit$1' "$(id contract_A)")"
    ;;
esac
