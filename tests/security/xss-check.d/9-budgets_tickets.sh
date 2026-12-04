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

# Issue #9 : ticket proposé au nom piégé, relié au budget piégé (setup-xss.d/9-budgets_tickets.php).
check "budget piégé : tickets reliés" "$P/budget.php?id=$(xid budget)"
check "onglet FinOps du ticket relié" "$(tab Ticket 'GlpiPlugin%5CFinops%5CBudgetTicket$1' "$(xid budget_ticket)")"
