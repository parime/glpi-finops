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

# Issue #263 : lecture des recommandations de Google Cloud, avec les connexions de setup.d/5-google-cloud.php.
# Aucune lecture réelle chez Google n'est lancée : la case « lire les recommandations » n'est pas cochée.
# Fragment de tests/security/access-matrix.sh.
gcp="read=1&source=gcp_recommender"
case $ROLE in
  none|reader)
    expect "front/recommendation.php : lecture de la connexion Google de A" 403 \
      "$(code -d "$gcp&id=$(id gcp_A)&_glpi_csrf_token=$(csrf)" "$P/recommendation.php")" ;;
  manager|admin)
    expect "front/recommendation.php : lecture de la connexion Google de A (case non cochée)" 302 \
      "$(code -d "$gcp&id=$(id gcp_A)&_glpi_csrf_token=$(csrf)" "$P/recommendation.php")" ;;
esac
[ "$ROLE" != admin ] && expect "front/recommendation.php : lecture de la connexion Google de B" 403 \
  "$(code -d "$gcp&id=$(id gcp_B)&_glpi_csrf_token=$(csrf)" "$P/recommendation.php")"
expect "front/recommendation.php : lecture Google sans jeton CSRF" 403 \
  "$(code -H 'Sec-Fetch-Site: cross-site' -d "$gcp&id=$(id gcp_A)" "$P/recommendation.php")"
true
