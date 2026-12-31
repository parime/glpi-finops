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

# Issue #9 : budgets et alertes, avec le budget piégé de setup-xss.d/9-budgets.php.
# Issue #140 : commandes imputées aux budgets, avec les données de setup.d/140-commandes.php. Fragment de
# tests/security/access-matrix.sh (ROLE, P, id, code, page, csrf, expect, contains, tab, readable, SEE_B, DENY).

readable front/purchaseorder.php
readable front/purchaseorder.export.php

form=$P/purchaseorder.form.php
main() { tab 'GlpiPlugin%5CFinops%5CPurchaseOrder' "GlpiPlugin%5CFinops%5CPurchaseOrder%24$2" "$(id "$1")"; }
post() { code -d "$1&_glpi_csrf_token=$(csrf)" "$form"; }

# Commandes de B : jamais visibles hors super-admin, ni dans la liste, ni dans les exports, ni par leur fiche.
if [ "$ROLE" != none ]; then
  list=$(page "$P/purchaseorder.php")
  contains "commandes : commande de A" "Commande securite A" oui "$list"
  contains "commandes : commande de B" "Commande securite B" $SEE_B "$list"
  contains "commandes : budget de B" "Enveloppe commandes securite B" $SEE_B "$list"
  for kind in orders lines invoices; do
    export=$(page "$P/purchaseorder.export.php?kind=$kind")
    contains "export $kind : commande de A" "Commande securite A" oui "$export"
    contains "export $kind : commande de B" "Commande securite B" $SEE_B "$export"
  done
  expect "front/purchaseorder.form.php : commande de A" 200 "$(code "$form?id=$(id purchase_A)")"
  contains "facture de la commande de A" "F-SECURITE-A" oui "$(main purchase_A 2)"
  contains "facture de la commande de B" "F-SECURITE-B" $SEE_B "$(main purchase_B 2)"
fi
[ "$ROLE" = none ] && expect "front/purchaseorder.form.php : commande de A sans droit" 403 \
  "$(code "$form?id=$(id purchase_A)")"
expect "front/purchaseorder.form.php : commande de B" "$DENY" "$(code "$form?id=$(id purchase_B)")"

# Le budget GLPI de la commande : ses montants seulement avec le droit GLPI de le lire.
case $ROLE in none|reader) want=non ;; *) want=oui ;; esac
contains "budget GLPI de la commande de A" "Enveloppe commandes securite A" "$want" "$(main purchase_A main)"

# Créer, modifier, recevoir, facturer : droit UPDATE du plugin ; supprimer, retirer : droit PURGE.
expect "front/purchaseorder.form.php : créer sans jeton CSRF" 403 \
  "$(code -H 'Sec-Fetch-Site: cross-site' -d "add=1&name=x&currency=EUR&entities_id=$(id a)" "$form")"
new="add=1&name=Commande+creee+$ROLE&currency=EUR"
invoice="invoice=1&number=F-$ROLE&invoice_date=$(date +%F)&net=1&tax=0"
case $ROLE in
  none|reader)
    expect "front/purchaseorder.form.php : créer dans A" 403 "$(post "$new&entities_id=$(id a)")"
    for write in "update=1&name=x" "action=cancel" "$invoice" "receive=1" "save_line=1&name=x" "purge=1" "request=1" \
      "create_assets=1&receipt=1&count=1" "delete_invoice=1" "delete_receipt=1"; do
      expect "front/purchaseorder.form.php : ${write%%=*} sur la commande de A" 403 \
        "$(post "$write&id=$(id purchase_A)")"
    done
    ;;
  manager|admin)
    expect "front/purchaseorder.form.php : créer dans A" 302 "$(post "$new&entities_id=$(id a)")"
    contains "commande créée dans A visible" "Commande creee $ROLE" oui "$(page "$P/purchaseorder.php")"
    expect "front/purchaseorder.form.php : facturer la commande de A" 302 "$(post "$invoice&id=$(id purchase_A)")"
    contains "facture enregistrée sur la commande de A" "F-$ROLE" oui "$(main purchase_A 2)"
    ;;
esac
if [ "$ROLE" = manager ]; then
  expect "front/purchaseorder.form.php : créer dans B" 403 "$(post "$new&entities_id=$(id b)")"
  for write in "update=1&name=x" "action=cancel" "$invoice" "receive=1" "save_line=1&name=x" "purge=1"; do
    expect "front/purchaseorder.form.php : ${write%%=*} sur la commande de B" 403 "$(post "$write&id=$(id purchase_B)")"
  done
fi

# Réglages : droit de configuration de GLPI.
if [ "$ROLE" != admin ]; then
  expect "front/config.php : réglages des commandes" 403 \
    "$(code -d "update_purchases=1&purchase_orders=0&_glpi_csrf_token=$(csrf)" "$P/config.php")"
fi
true
