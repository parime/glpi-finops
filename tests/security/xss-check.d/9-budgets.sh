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
check "budgets : liste" "$P/budget.php"
check "budgets : filtre des dépassés" "$P/budget.php?status=exceeded"
check "budget piégé (fiche, formulaire et historique)" "$P/budget.php?id=$(xid budget)"
check "budgets : formulaire de création" "$P/budget.php?new=1"
