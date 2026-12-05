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

# Issue #8 : ressources sous-utilisées piégées (setup-xss.d/8-underused.php).
check "optimisation : constats à traiter" "$P/optimization.php"
check "optimisation : constats justifiés" "$P/optimization.php?view=justified"
check "optimisation : filtre VM arrêtées" "$P/optimization.php?detection=stopped"
check "onglet Optimisation FinOps du ticket relié" "$(tab Ticket 'GlpiPlugin%5CFinops%5CUnderusedTicket$1' "$(xid underused_ticket)")"
