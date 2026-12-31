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

# Issue #21 : empreinte carbone, avec les données de setup.d/21-empreinte-carbone.php.
# Fragment de tests/security/access-matrix.sh (ROLE, P, id, code, page, csrf, expect, contains, readable, SEE_B).

readable front/carbon.php
readable front/carbon.export.php
if [ "$ROLE" != none ]; then
  for target in "carbon.php?group=provider" "carbon.export.php?group=provider"; do
    contains "$target : émissions de A" "carbone-securite-a" oui "$(page "$P/$target")"
    contains "$target : émissions de B" "carbone-securite-b" $SEE_B "$(page "$P/$target")"
  done
fi

# Import : droit CREATE ; sans jeton CSRF, toujours refusé.
case $ROLE in none|reader) want=403 ;; *) want=200 ;; esac
expect "front/carbonimport.php : page d'import" $want "$(code "$P/carbonimport.php")"
if [ "$want" = 200 ]; then
  contains "imports carbone : import de A" "carbone-securite-a.csv" oui "$(page "$P/carbonimport.php")"
  contains "imports carbone : import de B" "carbone-securite-b.csv" $SEE_B "$(page "$P/carbonimport.php")"
else
  expect "front/carbonimport.php : envoi d'un fichier" 403 \
    "$(code -d "upload=1&entities_id=$(id a)&_glpi_csrf_token=$(csrf)" "$P/carbonimport.php")"
  expect "front/carbonimport.php : supprimer l'import de A" 403 \
    "$(code -d "purge=1&id=$(id carbonimport_A)&_glpi_csrf_token=$(csrf)" "$P/carbonimport.php")"
fi
[ "$ROLE" != admin ] && expect "front/carbonimport.php : supprimer l'import de B" 403 \
  "$(code -d "purge=1&id=$(id carbonimport_B)&_glpi_csrf_token=$(csrf)" "$P/carbonimport.php")"
expect "front/carbonimport.php : suppression sans jeton CSRF" 403 \
  "$(code -H 'Sec-Fetch-Site: cross-site' -d "purge=1&id=$(id carbonimport_A)" "$P/carbonimport.php")"

# Réglage et jeux de facteurs : droit de configuration de GLPI.
if [ "$ROLE" != admin ]; then
  for action in update import purge; do
    expect "front/carbonfactor.php : $action" 403 \
      "$(code -d "$action=1&set=epa-1.3&_glpi_csrf_token=$(csrf)" "$P/carbonfactor.php")"
  done
fi
expect "front/carbonfactor.php : sans jeton CSRF" 403 \
  "$(code -H 'Sec-Fetch-Site: cross-site' -d "update=1" "$P/carbonfactor.php")"
:
