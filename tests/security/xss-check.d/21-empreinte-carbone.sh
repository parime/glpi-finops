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

# Issue #21 : empreinte carbone, avec les données piégées de setup-xss.d/21-empreinte-carbone.php.
for group in month provider service region application; do
  check "empreinte carbone par $group" "$P/carbon.php?group=$group"
done
check "imports des émissions" "$P/carbonimport.php"
check "jeux de facteurs d'émission" "$P/config.php?tab=general"
