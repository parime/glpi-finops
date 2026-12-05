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

# Issue #8 : ressources sous-utilisées, avec les VM arrêtées de setup.d/8-underused.php.
# Fragment de tests/security/access-matrix.sh (ROLE, P, id, code, page, csrf, expect, contains,
# readable, SEE_B, DENY). Les profils de test du plugin n'ont pas le droit de créer un ticket : seul
# le super-admin y parvient.

readable front/optimization.php

if [ "$ROLE" != none ]; then
  list=$(page "$P/optimization.php")
  contains "optimisation : VM arrêtée de A" "securite-zombie-a" oui "$list"
  contains "optimisation : VM arrêtée de B" "securite-zombie-b" $SEE_B "$list"
fi

# Ticket proposé : lecture de la ressource et droit de créer un ticket.
expect "front/optimization.php : ticket sans jeton CSRF" 403 \
  "$(code -H 'Sec-Fetch-Site: cross-site' -d "create_ticket=1&id=$(id zombie_A)" "$P/optimization.php")"
case $ROLE in
  none|reader|manager)
    expect "front/optimization.php : ticket pour la VM de A sans droit sur les tickets" 403 \
      "$(code -d "create_ticket=1&_glpi_csrf_token=$(csrf)&id=$(id zombie_A)" "$P/optimization.php")"
    ;;
  admin)
    expect "front/optimization.php : ticket pour la VM de A" 302 \
      "$(code -d "create_ticket=1&_glpi_csrf_token=$(csrf)&id=$(id zombie_A)" "$P/optimization.php")"
    # Le ticket est relié à la ressource : la page propose de l'ouvrir au lieu d'en créer un autre.
    contains "ticket relié à la VM de A" 'btn-outline-warning"><i class="ti ti-ticket me-1"></i>' oui \
      "$(page "$P/optimization.php")"
    ;;
esac

# Marquage « justifiée » : droit UPDATE du plugin et entité de la ressource.
# Date de revue dans 30 jours (entre demain et trois ans).
justify="justify=1&detection=stopped&comment=Justif+securite+$ROLE&review_date=$(date -d '+30 days' +%F)"
expect "front/optimization.php : justifier sans jeton CSRF" 403 \
  "$(code -H 'Sec-Fetch-Site: cross-site' -d "justify=1&id=$(id zombie_A)&detection=stopped&comment=x" "$P/optimization.php")"
case $ROLE in
  none|reader)
    expect "front/optimization.php : justifier la VM de A" 403 \
      "$(code -d "$justify&_glpi_csrf_token=$(csrf)&id=$(id zombie_A)" "$P/optimization.php")"
    expect "front/optimization.php : rouvrir la VM de A" 403 \
      "$(code -d "reopen=1&detection=stopped&id=$(id zombie_A)&_glpi_csrf_token=$(csrf)" "$P/optimization.php")"
    ;;
  manager|admin)
    expect "front/optimization.php : justifier la VM de A" 302 \
      "$(code -d "$justify&_glpi_csrf_token=$(csrf)&id=$(id zombie_A)" "$P/optimization.php")"
    contains "justification de la VM de A visible" "Justif securite $ROLE" oui \
      "$(page "$P/optimization.php?view=justified")"
    expect "front/optimization.php : rouvrir la VM de A" 302 \
      "$(code -d "reopen=1&detection=stopped&id=$(id zombie_A)&_glpi_csrf_token=$(csrf)" "$P/optimization.php")"
    ;;
esac
if [ "$ROLE" = manager ]; then
  expect "front/optimization.php : justifier la VM de B" 403 \
    "$(code -d "$justify&_glpi_csrf_token=$(csrf)&id=$(id zombie_B)" "$P/optimization.php")"
  expect "front/optimization.php : ticket pour la VM de B" 403 \
    "$(code -d "create_ticket=1&_glpi_csrf_token=$(csrf)&id=$(id zombie_B)" "$P/optimization.php")"
fi
