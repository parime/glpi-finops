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

# Issue #15 : contrat et licence de GLPI au nom piégé (setup-xss.d/15-licences-contrats.php).
check "contrats et licences" "$P/nativecost.php"
check "coûts : contrats et licences" "$P/overview.php"
check "configuration : contrats et licences" "$P/config.php?tab=native"
