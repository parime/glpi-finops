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
check "forfait : tarif d'une catégorie piégée" "$P/timecredit.php?id=$(xid customer_credit)"
check "temps passé : soldes piégés d'un mois clos" "$P/supporttime.php?entity=0&recursive=0&month=$(xid customer_month)"
check "vue client : forfait et mois clos piégés" "$P/customercredit.php?id=$(xid customer_credit)"
