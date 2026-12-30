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

# Issue #156 : tarif d'une catégorie piégée, soldes figés piégés et vue client (setup-xss.d/156-forfaits-suite.php).
# Issue #156 : frais forfaitaire et ticket hors contrat piégés (setup-xss.d/156-forfaits-fin.php et 166).
fee_current=$(date +%Y-%m)
check "temps passé : frais forfaitaire piégé" "$P/supporttime.php?entity=$(id a)&recursive=0&month=$fee_current"
check "tickets hors contrat : ticket piégé" "$P/supportuncovered.php?entity=$(id a)&from=$fee_current&to=$fee_current"
check "forfait : coûts de ticket" "$P/timecredit.php?id=$(xid customer_credit)"
