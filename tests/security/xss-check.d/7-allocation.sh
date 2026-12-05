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

# Issue #7 : showback et chargeback, avec les données piégées de setup-xss.d/7-allocation.php.

check "répartition : showback par centre de coût" "$P/allocation.php?from=2026-08&to=2026-08&dimension=cost_center"
check "répartition : showback par service" "$P/allocation.php?from=2026-08&to=2026-08&dimension=service"
check "répartition : règle piégée (relevé et formulaire)" "$P/allocation.php?from=2026-08&to=2026-08&rule=$(xid rule)"
check "répartition : formulaire de création" "$P/allocation.php?new=1"
