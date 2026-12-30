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
#
# Issue #20 : engagements. Chacun voit ceux de ses entités ; un contrat se crée seulement avec le droit de
# créer un contrat dans l'entité. Fragment de access-matrix.sh.

readable front/commitment.php

if [ "$ROLE" != none ]; then
  commitments=$(page "$P/commitment.php")
  contains "engagements : A" "engagement-securite-A" oui "$commitments"
  contains "engagements : B" "engagement-securite-B" $SEE_B "$commitments"
fi
propose() { # suffixe, entité
  code -d "create_contract=1&entities_id=$(id "$2")&provider=aws&commitment=engagement-securite-$1&_glpi_csrf_token=$(csrf)" \
    "$P/commitment.php"
}
[ "$ROLE" != admin ] && expect "engagements : contrat dans B" 403 "$(propose B b)"
[ "$ROLE" = none ] && expect "engagements : contrat sans droit" 403 "$(propose A a)"
expect "engagements : contrat sans jeton CSRF" 403 \
  "$(code -H 'Sec-Fetch-Site: cross-site' -d "create_contract=1&entities_id=$(id a)&provider=aws&commitment=x" "$P/commitment.php")"
true
