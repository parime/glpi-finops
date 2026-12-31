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

# Issue #170 : projet piégé de setup-xss.d/170-projets.php, avec son ticket lié.
check "estimation piégée d'un projet" "$(tab Project 'GlpiPlugin%5CFinops%5CEstimate$1' "$(xid estimate_project)")"
