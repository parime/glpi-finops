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

# Issue #261 : machines facturées absentes du parc (setup.d/261-machines-absentes.php). Fragment de
# tests/security/access-matrix.sh. Créer exige aussi le droit de créer un ordinateur : parmi les profils
# de test, seul le super-admin l'a.

readable front/missingmachine.php

if [ "$ROLE" != none ]; then
  list=$(page "$P/missingmachine.php")
  contains "machines absentes : celle de A" "securite-absente-a" oui "$list"
  contains "machines absentes : celle de B" "securite-absente-b" $SEE_B "$list"
fi
expect "front/missingmachine.php : créer sans jeton CSRF" 403 \
  "$(code -H 'Sec-Fetch-Site: cross-site' -d "create=1&machines%5B%5D=$(id missing_A)" "$P/missingmachine.php")"
create="create=1&machines%5B%5D=$(id missing_A)"
case $ROLE in
  none|reader|manager)
    expect "front/missingmachine.php : créer sans droit" 403 \
      "$(code -d "$create&_glpi_csrf_token=$(csrf)" "$P/missingmachine.php")"
    ;;
  admin)
    expect "front/missingmachine.php : créer l'ordinateur de A" 302 \
      "$(code -d "$create&_glpi_csrf_token=$(csrf)" "$P/missingmachine.php")"
    contains "machine de A rattachée après la création" "securite-absente-a" oui \
      "$(page "$P/resource.php?id=$(id missing_A)")"
    ;;
esac
