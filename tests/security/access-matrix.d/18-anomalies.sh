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

# Issue #18 : anomalies de coût, avec celles de setup.d/18-anomalies.php. Fragment de
# tests/security/access-matrix.sh (ROLE, P, code, page, csrf, expect, contains, readable, SEE_B).

readable front/anomaly.php

if [ "$ROLE" != none ]; then
  list=$(page "$P/anomaly.php")
  contains "anomalies : anomalie de A" "securite-anomalie-a" oui "$list"
  contains "anomalies : anomalie de B" "securite-anomalie-b" $SEE_B "$list"
fi

# « Détecter maintenant » : droit UPDATE du plugin, jeton CSRF.
expect "front/anomaly.php : détection sans jeton CSRF" 403 \
  "$(code -H 'Sec-Fetch-Site: cross-site' -d "detect=1" "$P/anomaly.php")"
case $ROLE in
  none|reader)
    expect "front/anomaly.php : détection" 403 "$(code -d "detect=1&_glpi_csrf_token=$(csrf)" "$P/anomaly.php")"
    ;;
  manager|admin)
    expect "front/anomaly.php : détection" 302 "$(code -d "detect=1&_glpi_csrf_token=$(csrf)" "$P/anomaly.php")"
    # Anomalies plus anciennes que les jours recalculés : toujours là.
    contains "anomalie de A gardée après la détection" "securite-anomalie-a" oui "$(page "$P/anomaly.php")"
    ;;
esac
