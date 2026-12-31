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

# Issue #13 : services conteneurisés. Sans l'Inventaire Docker (cas de la CI), la page dit ce qui manque et la
# page des coûts n'y mène pas. Avec lui, seul un profil qui lit ses services les voit. Fragment de access-matrix.sh.

readable front/containercost.php

if [ "$ROLE" != none ]; then
  containers=$(page "$P/containercost.php")
  costs=$(page "$P/overview.php")
  case $containers in
    *finops-container-month*) contains "services conteneurisés : lien depuis les coûts" "containercost.php" oui "$costs" ;;
    *) contains "services conteneurisés : aucun lien sans l'inventaire" "containercost.php" non "$costs" ;;
  esac
  case $ROLE in admin) ;; *)
    contains "services conteneurisés : service de B" "Conteneur securite B" non "$containers" ;;
  esac
fi
true
