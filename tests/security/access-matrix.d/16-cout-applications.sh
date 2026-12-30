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

# Issue #16 : coût des applications. Chacun voit les applications de ses entités ; un élément d'une autre
# entité n'est jamais nommé et rend le total partiel. Fragment de access-matrix.sh.

readable front/servicecost.php

if [ "$ROLE" != none ]; then
  case $ROLE in admin) all=oui; partial=non ;; *) all=non; partial=oui ;; esac
  services=$(page "$P/servicecost.php?months=1&search=cout+securite")
  contains "coût des applications : A" "Application cout securite A" oui "$services"
  contains "coût des applications : B" "Application cout securite B" "$all" "$services"
  contains "coût des applications : total partiel" "ti ti-lock" "$partial" "$services"
fi
cost_tab='GlpiPlugin%5CFinops%5CApplianceCost%241'
case $ROLE in none) want=non ;; *) want=oui ;; esac
contains "onglet Coût de l'application A" "321.45" "$want" "$(tab Appliance "$cost_tab" "$(id appliance_cost_A)")"
case $ROLE in admin) want=oui ;; *) want=non ;; esac
contains "onglet Coût de l'application B" "321.45" "$want" "$(tab Appliance "$cost_tab" "$(id appliance_cost_B)")"
contains "onglet Coût de A : ordinateur de B" "VM FinOps securite B" "$want" \
  "$(tab Appliance "$cost_tab" "$(id appliance_cost_A)")"
true
