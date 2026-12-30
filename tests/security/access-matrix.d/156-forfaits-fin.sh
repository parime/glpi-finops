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
# Issue #156 : tickets hors contrat, frais forfaitaires et coûts de ticket, avec les données de setup.d/138,
# 156 et 166. Fragment de tests/security/access-matrix.sh (ROLE, P, id, code, page, csrf, expect, contains,
# readable, DENY). Les profils de test n'ont aucun droit sur les tickets : la page s'ouvre, sans donnée.

readable front/supportuncovered.php

fee_month=$(date -d "$(date +%Y-%m-15) -1 month" +%Y-%m)
uncovered="from=$fee_month&to=$fee_month&recursive=0"
expect "front/supportuncovered.php : entité B" "$DENY" "$(code "$P/supportuncovered.php?$uncovered&entity=$(id b)")"
if [ "$ROLE" = admin ]; then
  uncovered_page=$(page "$P/supportuncovered.php?$uncovered&entity=$(id a)")
  contains "tickets hors contrat : ticket de A" "Ticket support securite A" oui "$uncovered_page"
  contains "tickets hors contrat : ticket de B absent de A" "Ticket support securite B" non "$uncovered_page"
  expect "front/supportuncovered.php : fichier" 200 "$(code "$P/supportuncovered.php?$uncovered&export=csv&entity=$(id a)")"
else
  contains "tickets hors contrat : ticket de A illisible" "Ticket support securite A" non \
    "$(page "$P/supportuncovered.php?$uncovered&entity=$(id a)")"
  expect "front/supportuncovered.php : fichier" 403 "$(code "$P/supportuncovered.php?$uncovered&export=csv&entity=$(id a)")"
fi

period="entity=$(id a)&recursive=0&month=$fee_month"
fee="add_fee=1&fee_date=$fee_month-12&fee_type=other&fee_amount=5&fee_currency=EUR&$period"
own="fee_entity=$(id a)&fee_name=Frais+saisi+par+$ROLE"
expect "front/supporttime.form.php : frais sans jeton CSRF" 403 \
  "$(code -H 'Sec-Fetch-Site: cross-site' -d "$fee&$own" "$P/supporttime.form.php")"
case $ROLE in
  none|reader)
    expect "front/supporttime.form.php : ajouter un frais" 403 \
      "$(code -d "$fee&$own&_glpi_csrf_token=$(csrf)" "$P/supporttime.form.php")"
    expect "front/supporttime.form.php : supprimer un frais" 403 \
      "$(code -d "delete_fee=$(id fee_A)&$period&_glpi_csrf_token=$(csrf)" "$P/supporttime.form.php")"
    ;;
  manager)
    expect "front/supporttime.form.php : ajouter un frais à A" 302 \
      "$(code -d "$fee&$own&_glpi_csrf_token=$(csrf)" "$P/supporttime.form.php")"
    # Refus annoncé par un message : l'absence du frais est vérifiée ensuite avec le super-admin.
    expect "front/supporttime.form.php : frais demandé pour B" 302 \
      "$(code -d "$fee&fee_entity=$(id b)&fee_name=Frais+interdit&_glpi_csrf_token=$(csrf)" "$P/supporttime.form.php")"
    expect "front/supporttime.form.php : supprimer le frais de B" 403 \
      "$(code -d "delete_fee=$(id fee_B)&$period&_glpi_csrf_token=$(csrf)" "$P/supporttime.form.php")"
    ;;
  admin)
    fees_b=$(page "$P/supporttime.php?entity=$(id b)&recursive=0&month=$fee_month")
    contains "temps passé : frais de B" "Frais securite B" oui "$fees_b"
    contains "temps passé : frais refusé absent de B" "Frais interdit" non "$fees_b"
    ;;
esac

expect "front/timecredit.php : coûts de ticket sans jeton CSRF" 403 \
  "$(code -H 'Sec-Fetch-Site: cross-site' -d "write_costs=1&id=$(id timecredit_A)" "$P/timecredit.php")"
if [ "$ROLE" != admin ]; then
  # Sans le droit, et désactivé par défaut : refusé aussi au gestionnaire.
  expect "front/timecredit.php : écrire les coûts de ticket" 403 \
    "$(code -d "write_costs=1&id=$(id timecredit_A)&_glpi_csrf_token=$(csrf)" "$P/timecredit.php")"
  expect "front/timecredit.php : retirer les coûts du forfait de B" 403 \
    "$(code -d "withdraw_costs=1&id=$(id timecredit_B)&_glpi_csrf_token=$(csrf)" "$P/timecredit.php")"
fi
