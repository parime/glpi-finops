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
# Issue #140 : commande piégée de setup-xss.d/140-commandes.php.
check "commandes : liste" "$P/purchaseorder.php"
check "commandes : recherche" "$P/purchaseorder.php?search=canary"
check "commandes : formulaire de création" "$P/purchaseorder.form.php"
check "commande piégée : brouillon" \
  "$(tab 'GlpiPlugin%5CFinops%5CPurchaseOrder' 'GlpiPlugin%5CFinops%5CPurchaseOrder$main' "$(xid purchase_draft)")"
for n in main 1 2; do
  check "commande piégée : onglet $n" \
    "$(tab 'GlpiPlugin%5CFinops%5CPurchaseOrder' "GlpiPlugin%5CFinops%5CPurchaseOrder\$$n" "$(xid purchase)")"
done
check "commandes du fournisseur piégé" \
  "$(tab Supplier 'GlpiPlugin%5CFinops%5CPurchaseOrder$1' "$(xid purchase_supplier)")"
check "commandes du budget GLPI piégé" "$(tab Budget 'GlpiPlugin%5CFinops%5CCostBudget$1' "$(xid purchase_budget)")"
check "configuration : commandes" "$P/config.php?tab=purchases"
