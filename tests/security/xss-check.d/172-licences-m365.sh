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

# Issue #172 : locataire et produit Microsoft 365 piégés (setup-xss.d/172-licences-m365.php).
check "licences Microsoft 365" "$P/m365.php"
check "optimisation : licences Microsoft 365" "$P/optimization.php"
