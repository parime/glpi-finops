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

# Issue #15 : contrats et licences de GLPI. Le lecteur a le droit du plugin mais aucun droit de GLPI sur
# les contrats ni les licences : il ne voit ni leurs noms ni leurs montants. Fragment de
# tests/security/access-matrix.sh.

readable front/nativecost.php
readable front/nativecost.export.php

native_sees() { # <texte> <vu par le gestionnaire>
  case $ROLE in admin) want=oui ;; manager) want=$2 ;; *) want=non ;; esac
  contains "contrats et licences : $1" "$1" "$want" "$native"
  contains "export des contrats et licences : $1" "$1" "$want" "$export"
}
if [ "$ROLE" != none ]; then
  native=$(page "$P/nativecost.php")
  export=$(page "$P/nativecost.export.php")
  native_sees "Contrat cout securite A" oui
  native_sees "Contrat cout securite B" non
  native_sees "Licence cout securite A" oui
  native_sees "Licence cout securite B" non
fi

# Décision : droit de modifier du plugin ; remise à « compté », valeur du jeu de données.
decide="decide=1&decision=count&items%5B%5D=Contract%3A$(id native_contract_A)"
expect "front/nativecost.php : décision sans jeton CSRF" 403 \
  "$(code -H 'Sec-Fetch-Site: cross-site' -d "$decide" "$P/nativecost.php")"
case $ROLE in none|reader) want=403 ;; *) want=302 ;; esac
expect "front/nativecost.php : décision sur le contrat de A" "$want" \
  "$(code -d "$decide&_glpi_csrf_token=$(csrf)" "$P/nativecost.php")"

# Réglages : droit de configuration de GLPI.
if [ "$ROLE" != admin ]; then
  expect "front/config.php : réglages des contrats et licences" 403 \
    "$(code -d "update_native=1&native_currency=USD&_glpi_csrf_token=$(csrf)" "$P/config.php")"
fi
true
