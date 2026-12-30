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

# Issue #16 : application, élément et contrat au nom piégé (setup-xss.d/16-cout-applications.php).
check "coût des applications" "$P/servicecost.php"
check "onglet Coût d'une application" "$(tab Appliance 'GlpiPlugin%5CFinops%5CApplianceCost$1' "$(xid service_appliance)")"
