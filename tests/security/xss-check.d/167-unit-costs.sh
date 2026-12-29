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

# Issue #167 : coûts unitaires, avec la métrique piégée de setup-xss.d/167-unit-costs.php.
check "coûts unitaires : liste" "$P/unitcost.php"
check "métrique piégée (fiche, formulaire et historique)" "$P/unitcost.php?id=$(xid metric)"
check "coûts : encadré des coûts unitaires" "$P/overview.php"
