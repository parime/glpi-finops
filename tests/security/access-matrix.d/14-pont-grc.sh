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

# Issue #14 : dépendance aux fournisseurs. Chacun voit les coûts de ses entités ; le nom d'un fournisseur de
# GLPI demande le droit de GLPI de le lire, que le lecteur n'a pas. Fragment de access-matrix.sh.

readable front/dependency.php

dependency_sees() { # <texte> <vu par le lecteur> <vu par le gestionnaire>
  case $ROLE in admin) want=oui ;; manager) want=$3 ;; *) want=$2 ;; esac
  contains "dépendance aux fournisseurs : $1" "$1" "$want" "$dependency"
}
if [ "$ROLE" != none ]; then
  dependency=$(page "$P/dependency.php")
  dependency_sees "dependance-A" oui oui
  dependency_sees "dependance-B" non non
  dependency_sees "Fournisseur securite A" non oui
  dependency_sees "Fournisseur securite B" non non
fi

# Relier : droit de modifier du plugin. Le lien existe déjà dans le jeu de données : rien ne change.
link="link=1&provider=dependance-A&suppliers_id=$(id supplier_A)"
expect "front/dependency.php : lien sans jeton CSRF" 403 \
  "$(code -H 'Sec-Fetch-Site: cross-site' -d "$link" "$P/dependency.php")"
case $ROLE in none|reader) want=403 ;; *) want=302 ;; esac
expect "front/dependency.php : relier un fournisseur" "$want" \
  "$(code -d "$link&_glpi_csrf_token=$(csrf)" "$P/dependency.php")"
if [ "$ROLE" = manager ]; then
  code -d "unlink=1&provider=dependance-B&suppliers_id=$(id supplier_B)&_glpi_csrf_token=$(csrf)" \
    "$P/dependency.php" >/dev/null
fi
true
