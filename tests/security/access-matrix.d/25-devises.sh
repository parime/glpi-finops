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
# Issue #25 : taux de change. Écriture réservée au droit d'import sur l'entité racine : le gestionnaire de
# l'entité A ne change pas les taux communs. Fragment de access-matrix.sh.

case $ROLE in none|reader) want=403 ;; *) want=200 ;; esac
expect "front/exchangerate.php : ouverture" $want "$(curl -sL -o /dev/null -w '%{http_code}' -c "$JAR" -b "$JAR" "$P/exchangerate.php")"
if [ "$ROLE" != none ]; then
  contains "coûts : total converti" "1 XTS = 2 EUR" oui "$(page "$P/overview.php")"
fi
case $ROLE in
  none|reader)
    expect "front/exchangerate.php : saisie d'un taux" 403 \
      "$(code -d "save=1&month=2020-01&currency=XTS&rate=3&_glpi_csrf_token=$(csrf)" "$P/exchangerate.php")" ;;
  manager)
    code -d "save=1&month=2020-01&currency=XTS&rate=3&_glpi_csrf_token=$(csrf)" "$P/exchangerate.php" > /dev/null
    code -d "purge=1&id=$(id exchange_rate)&_glpi_csrf_token=$(csrf)" "$P/exchangerate.php" > /dev/null
    rates=$(page "$P/import.php")
    contains "taux communs : lisibles" "1 XTS = 2 EUR" oui "$rates"
    contains "taux communs : aucun formulaire" "finops-rate-value" non "$rates"
    contains "taux communs : rien d'enregistré" "1 XTS = 3 EUR" non "$rates" ;;
  admin)
    contains "taux communs : formulaire" "finops-rate-value" oui "$(page "$P/import.php")" ;;
esac
expect "front/exchangerate.php : saisie sans jeton CSRF" 403 \
  "$(code -H 'Sec-Fetch-Site: cross-site' -d "save=1&month=2020-01&currency=XTS&rate=3" "$P/exchangerate.php")"
true
