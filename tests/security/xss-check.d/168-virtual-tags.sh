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

# Issue #168 : étiquettes virtuelles, avec l'étiquette piégée de setup-xss.d/168-virtual-tags.php.
check "étiquettes virtuelles : liste et création" "$P/virtualtag.php?new=1"
check "étiquette virtuelle piégée (effet et formulaire)" "$P/virtualtag.php?id=$(xid virtual)&from=2026-08&to=2026-08"
check "répartition par une étiquette virtuelle piégée" "$P/allocation.php?from=2026-08&to=2026-08&dimension=tag"
