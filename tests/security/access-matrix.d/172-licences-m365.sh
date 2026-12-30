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

# Issue #172 : licences Microsoft 365. Aucune lecture ni aucun test de connexion réels ne sont lancés
# (ils appelleraient Microsoft). Fragment de tests/security/access-matrix.sh.

readable front/m365.php

if [ "$ROLE" != none ]; then
  m365=$(page "$P/m365.php")
  contains "licences M365 : produit de A" "PRODUIT_A" oui "$m365"
  contains "licences M365 : produit de B" "PRODUIT_B" $SEE_B "$m365"
  contains "licences M365 : aucun secret en clair" "securiteM365Secret" non "$m365"
fi
if [ "$ROLE" = admin ]; then
  conf=$(page "$P/config.php?tab=sources")
  contains "configuration : locataires M365" "finops-m365-securite-a" oui "$conf"
  contains "configuration : aucun secret M365 en clair" "securiteM365Secret" non "$conf"
fi

# Lecture : droit d'import du plugin et entité du locataire.
case $ROLE in none|reader)
  expect "front/m365.php : lecture du locataire de A" 403 \
    "$(code -d "read=1&id=$(id m365_A)&_glpi_csrf_token=$(csrf)" "$P/m365.php")" ;;
esac
[ "$ROLE" != admin ] && expect "front/m365.php : lecture du locataire de B" 403 \
  "$(code -d "read=1&id=$(id m365_B)&_glpi_csrf_token=$(csrf)" "$P/m365.php")"
expect "front/m365.php : lecture sans jeton CSRF" 403 \
  "$(code -H 'Sec-Fetch-Site: cross-site' -d "read=1&id=$(id m365_A)" "$P/m365.php")"

# Prix : droit UPDATE du plugin et entité du locataire.
price="save_price=1&price_mode=manual&unit_price=3&price_period=month&currency=EUR&contracts_id=0"
expect "front/m365.php : prix sans jeton CSRF" 403 \
  "$(code -H 'Sec-Fetch-Site: cross-site' -d "$price&id=$(id m365_license_A)" "$P/m365.php")"
case $ROLE in
  none|reader)
    expect "front/m365.php : formulaire du prix de A" 403 "$(code "$P/m365.php?price=$(id m365_license_A)")"
    expect "front/m365.php : prix de la licence de A" 403 \
      "$(code -d "$price&id=$(id m365_license_A)&_glpi_csrf_token=$(csrf)" "$P/m365.php")" ;;
  manager|admin)
    expect "front/m365.php : formulaire du prix de A" 200 "$(code "$P/m365.php?price=$(id m365_license_A)")"
    expect "front/m365.php : prix de la licence de A" 302 \
      "$(code -d "$price&id=$(id m365_license_A)&_glpi_csrf_token=$(csrf)" "$P/m365.php")" ;;
esac
if [ "$ROLE" = manager ]; then
  expect "front/m365.php : formulaire du prix de B" 403 "$(code "$P/m365.php?price=$(id m365_license_B)")"
  expect "front/m365.php : prix de la licence de B" 403 \
    "$(code -d "$price&id=$(id m365_license_B)&_glpi_csrf_token=$(csrf)" "$P/m365.php")"
fi

# Gestion des locataires et test de connexion : droit de configuration de GLPI.
if [ "$ROLE" != admin ]; then
  for action in "add=1&name=x&entities_id=$(id a)" "update=1&id=$(id m365_A)&name=x" "test=1&id=$(id m365_A)" "purge=1&id=$(id m365_A)"; do
    expect "front/m365.php : ${action%%=*} d'un locataire" 403 \
      "$(code -d "$action&_glpi_csrf_token=$(csrf)" "$P/m365.php")"
  done
fi
true
