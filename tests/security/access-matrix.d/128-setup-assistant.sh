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

# Issue #128 : assistant de première configuration, onglet de la page de configuration (droit de
# configuration de GLPI). Il ne garde que son propre état ; ses actions passent en POST avec jeton.
# Fragment de tests/security/access-matrix.sh (ROLE, P, code, page, csrf, expect, contains).

if [ "$ROLE" = admin ]; then
  setup=$(page "$P/config.php?tab=setup")
  contains "assistant : étape des sources de coûts" 'finops-setup-step-sources' oui "$setup"
  contains "assistant : lien direct vers l'onglet des sources" 'config.php?tab=sources&amp;wizard=1' oui "$setup"
  contains "assistant : bouton Terminer" 'name="wizard_action" value="finish"' oui "$setup"
  expect "assistant : étape inconnue refusée (retour à l'assistant)" 302 \
    "$(code -d "wizard_action=skip&step=inconnue&_glpi_csrf_token=$(csrf)" "$P/config.php")"
  expect "assistant : passer une étape" 302 \
    "$(code -d "wizard_action=skip&step=budgets&_glpi_csrf_token=$(csrf)" "$P/config.php")"
  expect "assistant : ne plus passer l'étape" 302 \
    "$(code -d "wizard_action=unskip&step=budgets&_glpi_csrf_token=$(csrf)" "$P/config.php")"
  contains "configuration : encadré de l'assistant dans l'onglet Général" 'finops-setup-wizard-summary' oui \
    "$(page "$P/config.php?tab=general")"
else
  expect "assistant de configuration : sans droit de configuration" 403 "$(code "$P/config.php?tab=setup")"
  expect "assistant de configuration : terminer sans droit de configuration" 403 \
    "$(code -d "wizard_action=finish&_glpi_csrf_token=$(csrf)" "$P/config.php")"
fi
expect "assistant de configuration : terminer sans jeton CSRF" 403 \
  "$(code -H 'Sec-Fetch-Site: cross-site' -d "wizard_action=finish" "$P/config.php")"
