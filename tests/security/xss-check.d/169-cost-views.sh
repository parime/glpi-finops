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

# Issue #169 : vues de coûts, avec les vues piégées de setup-xss.d/169-cost-views.php.
check "vues enregistrées : liste et création" "$P/costview.php?new=1"
check "vue piégée (résultat, journal et formulaire)" "$P/costview.php?id=$(xid view)"
check "vue piégée (filtres)" "$P/costview.php?id=$(xid view_filter)"
