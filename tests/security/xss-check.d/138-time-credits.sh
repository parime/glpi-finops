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

# Issue #138 : forfait de temps piégé et ticket piégé lié à son contrat (setup-xss.d/138-time-credits.php).
check "forfaits : liste" "$P/timecredit.php"
check "forfaits : filtre à surveiller" "$P/timecredit.php?status=alert"
check "forfait piégé (fiche, relevé, alertes, formulaire)" "$P/timecredit.php?id=$(xid timecredit)"
check "forfaits : formulaire de création" "$P/timecredit.php?new=1"
check "onglet Forfaits de temps du ticket piégé" "$(tab Ticket 'GlpiPlugin%5CFinops%5CTimeCredit$1' "$(xid timecredit_ticket)")"
check "onglet Forfaits de temps du contrat de A" "$(tab Contract 'GlpiPlugin%5CFinops%5CTimeCredit$1' "$(id contract_A)")"
