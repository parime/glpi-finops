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

# Issue #22 : export comptable, avec les données de setup.d/22-accounting-export.php (mars 2026 dans
# A et B, février 2026 clos dans B). Fragment de tests/security/access-matrix.sh (ROLE, P, id, code,
# page, csrf, expect, contains, SEE_B, DENY).

# La page n'accepte que des POST : sans action, retour à la Répartition (droit READ).
case $ROLE in
  none) expect "front/accountingexport.php : sans droit" 403 "$(code "$P/accountingexport.php")" ;;
  *)    expect "front/accountingexport.php : $ROLE (retour à la Répartition)" 302 "$(code "$P/accountingexport.php")" ;;
esac

export_q="export=1&month=2026-03"
expect "export comptable sans jeton CSRF" 403 \
  "$(code -H 'Sec-Fetch-Site: cross-site' -d "$export_q&close=1" "$P/accountingexport.php")"
expect "rouvrir un mois sans jeton CSRF" 403 \
  "$(code -H 'Sec-Fetch-Site: cross-site' -d "reopen=1&month=2026-02" "$P/accountingexport.php")"

case $ROLE in
  none|reader)
    # Exporter écrit au journal (et peut clore le mois) : droit UPDATE ; rouvrir : droit PURGE.
    expect "export comptable" 403 "$(code -d "$export_q&_glpi_csrf_token=$(csrf)" "$P/accountingexport.php")"
    expect "export comptable avec clôture" 403 \
      "$(code -d "$export_q&close=1&_glpi_csrf_token=$(csrf)" "$P/accountingexport.php")"
    expect "rouvrir un mois" 403 "$(code -d "reopen=1&month=2026-02&_glpi_csrf_token=$(csrf)" "$P/accountingexport.php")"
    if [ "$ROLE" = reader ]; then
      alloc=$(page "$P/allocation.php")
      contains "répartition : formulaire d'export comptable masqué au lecteur" 'name="export"' non "$alloc"
      contains "répartition : mois clos de B invisible" "2026-02" non "$alloc"
    fi
    ;;
  manager|admin)
    csv=$(page -d "$export_q&_glpi_csrf_token=$(csrf)" "$P/accountingexport.php")
    contains "export comptable : centre de coût de A" "CC-COMPTA-A" oui "$csv"
    contains "export comptable : centre de coût de B" "CC-COMPTA-B" $SEE_B "$csv"
    contains "export comptable : formule neutralisée" "'@SUM(1)" oui "$csv"
    contains "export comptable : aucune formule brute" ";@SUM(1)" non "$csv"
    contains "export comptable : pas de page HTML" "<html" non "$csv"

    # Clôture de mars dans les entités de la session : la suppression d'un import de mars est refusée.
    page -d "$export_q&close=1&_glpi_csrf_token=$(csrf)" "$P/accountingexport.php" > /dev/null
    code -d "purge=1&id=$(id accounting_import_A)&_glpi_csrf_token=$(csrf)" "$P/import.php" > /dev/null
    contains "import d'un mois clos conservé" "comptabilite-securite-a.csv" oui "$(page "$P/import.php")"
    contains "répartition : mois clos rouvrable" 'name="reopen"' oui "$(page "$P/allocation.php")"
    expect "rouvrir mars" 302 "$(code -d "reopen=1&month=2026-03&_glpi_csrf_token=$(csrf)" "$P/accountingexport.php")"
    ;;
esac

if [ "$ROLE" = manager ]; then
  # Février 2026 est clos dans B seulement : invisible et impossible à rouvrir depuis A.
  contains "répartition : mois clos de B invisible" "2026-02" non "$(page "$P/allocation.php")"
  code -d "reopen=1&month=2026-02&_glpi_csrf_token=$(csrf)" "$P/accountingexport.php" > /dev/null
fi
if [ "$ROLE" = admin ]; then
  contains "février 2026 toujours clos dans B (non rouvert par le gestionnaire de A)" "2026-02" oui \
    "$(page "$P/allocation.php")"
fi
