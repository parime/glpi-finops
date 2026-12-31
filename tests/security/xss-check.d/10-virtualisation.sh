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

# Issue #10 : plateforme, prix et machine piégés (setup-xss.d/10-virtualisation.php).
check "plateformes de virtualisation de la configuration" "$P/config.php?tab=sources"
check "virtualisation de la page d'import" "$P/import.php"
check "inventaire de virtualisation" "$P/virtualization.php?id=$(xid virt)"
