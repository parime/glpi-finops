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

# Issue #17 : prévisions et tendances, page en lecture seule. Les coûts du jour de
# setup.d/8-underused.php (VM arrêtées de A et de B) apparaissent dans les tendances par
# fournisseur. Fragment de tests/security/access-matrix.sh (ROLE, P, page, contains, readable, SEE_B).

readable front/forecast.php

if [ "$ROLE" != none ]; then
  list=$(page "$P/forecast.php")
  contains "prévisions : fournisseur de A" "finops-zombie-a" oui "$list"
  contains "prévisions : fournisseur de B" "finops-zombie-b" $SEE_B "$list"
fi
