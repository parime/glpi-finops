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

# Issue #166 : coûts du support, avec les données piégées de setup-xss.d/166-support-costs.php.
support_current=$(date +%Y-%m)
for by in entity category group technician requester type; do
  check "coûts du support par $by" "$P/supportcost.php?entity=$(id a)&by=$by"
done
check "temps passé : ticket et catégorie piégés" "$P/supporttime.php?entity=$(id a)&month=$support_current"
check "temps passé : relevé clos piégé" "$P/supporttime.php?entity=$(id a)&month=$(xid support_month)"
check "répartition avec les coûts du support" "$P/allocation.php?support=1&dimension=entity"
check "configuration : onglet Support" "$P/config.php?tab=support"
