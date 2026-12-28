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

# Issue #132 : recommandations d'économies des fournisseurs, avec celles de
# setup.d/132-recommendations.php. Aucune lecture réelle chez AWS ou Azure n'est lancée : la case
# « lire les recommandations » des comptes de test n'est pas cochée. Fragment de
# tests/security/access-matrix.sh.

readable front/recommendation.php

if [ "$ROLE" != none ]; then
  list=$(page "$P/recommendation.php")
  contains "recommandations : celle de A" "securite-reco-a" oui "$list"
  contains "recommandations : celle de B" "securite-reco-b" $SEE_B "$list"
fi

# Statut : droit UPDATE du plugin et entité de la recommandation.
status="set_status=1&status=accepted&reason=Securite+$ROLE"
expect "front/recommendation.php : statut sans jeton CSRF" 403 \
  "$(code -H 'Sec-Fetch-Site: cross-site' -d "$status&id=$(id reco_A)" "$P/recommendation.php")"
case $ROLE in
  none|reader)
    expect "front/recommendation.php : statut de la recommandation de A" 403 \
      "$(code -d "$status&id=$(id reco_A)&_glpi_csrf_token=$(csrf)" "$P/recommendation.php")"
    ;;
  manager|admin)
    expect "front/recommendation.php : statut de la recommandation de A" 302 \
      "$(code -d "$status&id=$(id reco_A)&_glpi_csrf_token=$(csrf)" "$P/recommendation.php")"
    contains "motif de la recommandation de A visible" "Securite $ROLE" oui \
      "$(page "$P/recommendation.php?view=accepted")"
    expect "front/recommendation.php : remise à étudier de A" 302 \
      "$(code -d "set_status=1&status=review&reason=&id=$(id reco_A)&_glpi_csrf_token=$(csrf)" "$P/recommendation.php")"
    ;;
esac
[ "$ROLE" = manager ] && expect "front/recommendation.php : statut de la recommandation de B" 403 \
  "$(code -d "$status&id=$(id reco_B)&_glpi_csrf_token=$(csrf)" "$P/recommendation.php")"

# Ticket proposé : lecture de la recommandation et droit de créer un ticket (super-admin seulement).
expect "front/recommendation.php : ticket sans jeton CSRF" 403 \
  "$(code -H 'Sec-Fetch-Site: cross-site' -d "create_ticket=1&id=$(id reco_A)" "$P/recommendation.php")"
case $ROLE in
  none|reader|manager)
    expect "front/recommendation.php : ticket pour la recommandation de A" 403 \
      "$(code -d "create_ticket=1&id=$(id reco_A)&_glpi_csrf_token=$(csrf)" "$P/recommendation.php")"
    ;;
  admin)
    expect "front/recommendation.php : ticket pour la recommandation de A" 302 \
      "$(code -d "create_ticket=1&id=$(id reco_A)&_glpi_csrf_token=$(csrf)" "$P/recommendation.php")"
    ;;
esac

# Lecture chez le fournisseur : droit d'import du plugin et entité du compte. Le compte de test n'a
# pas la case cochée : aucune requête ne part, la page répond par un avertissement.
case $ROLE in
  none|reader)
    expect "front/recommendation.php : lecture du compte AWS de A" 403 \
      "$(code -d "read=1&source=aws_coh&id=$(id aws_A)&_glpi_csrf_token=$(csrf)" "$P/recommendation.php")" ;;
  manager|admin)
    expect "front/recommendation.php : lecture du compte AWS de A (case non cochée)" 302 \
      "$(code -d "read=1&source=aws_coh&id=$(id aws_A)&_glpi_csrf_token=$(csrf)" "$P/recommendation.php")" ;;
esac
[ "$ROLE" != admin ] && expect "front/recommendation.php : lecture du compte AWS de B" 403 \
  "$(code -d "read=1&source=aws_coh&id=$(id aws_B)&_glpi_csrf_token=$(csrf)" "$P/recommendation.php")"
expect "front/recommendation.php : lecture sans jeton CSRF" 403 \
  "$(code -H 'Sec-Fetch-Site: cross-site' -d "read=1&source=aws_coh&id=$(id aws_A)" "$P/recommendation.php")"
true
