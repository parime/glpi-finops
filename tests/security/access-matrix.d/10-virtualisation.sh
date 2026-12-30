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

# Issue #10 : plateformes de virtualisation. Aucune lecture réelle n'est lancée.
# Fragment de tests/security/access-matrix.sh.

# Inventaire : droit de lecture du plugin et entité de la plateforme.
readable "front/virtualization.php?id=$(id virt_A)"
[ "$ROLE" != none ] && expect "front/virtualization.php : inventaire de B" $DENY "$(code "$P/virtualization.php?id=$(id virt_B)")"
if [ "$ROLE" != none ]; then
  inv=$(page "$P/virtualization.php?id=$(id virt_A)")
  contains "inventaire : VM de A" "vm-virt-securite-a" oui "$inv"
  contains "inventaire : aucun secret en clair" "securiteVirtSecret" non "$inv"
fi

# Page d'import : plateformes des entités de la session seulement, aucun secret affiché.
if [ "$ROLE" = manager ] || [ "$ROLE" = admin ]; then
  imp=$(page "$P/import.php")
  contains "import : plateforme de virtualisation de A" "finops-virt-securite-a" oui "$imp"
  contains "import : plateforme de virtualisation de B" "finops-virt-securite-b" $SEE_B "$imp"
  contains "import : aucun identifiant en clair" "securiteVirtLogin" non "$imp"
fi
if [ "$ROLE" = admin ]; then
  conf=$(page "$P/config.php?tab=sources")
  contains "configuration : plateformes de virtualisation" "finops-virt-securite-a" oui "$conf"
  contains "configuration : aucun secret en clair" "securiteVirtSecret" non "$conf"
fi

# Import d'un inventaire CSV : mêmes droits que la lecture ; aucun fichier envoyé, rien n'est importé.
case $ROLE in none|reader)
  expect "front/virtualization.php : import sur la plateforme de A" 403 \
    "$(code -d "import=1&id=$(id virt_A)&_glpi_csrf_token=$(csrf)" "$P/virtualization.php")" ;;
esac
[ "$ROLE" != admin ] && expect "front/virtualization.php : import sur la plateforme de B" 403 \
  "$(code -d "import=1&id=$(id virt_B)&_glpi_csrf_token=$(csrf)" "$P/virtualization.php")"

# Lecture : droit d'import du plugin et entité de la plateforme.
case $ROLE in none|reader)
  expect "front/virtualization.php : lecture de la plateforme de A" 403 \
    "$(code -d "read=1&id=$(id virt_A)&_glpi_csrf_token=$(csrf)" "$P/virtualization.php")" ;;
esac
[ "$ROLE" != admin ] && expect "front/virtualization.php : lecture de la plateforme de B" 403 \
  "$(code -d "read=1&id=$(id virt_B)&_glpi_csrf_token=$(csrf)" "$P/virtualization.php")"
expect "front/virtualization.php : lecture sans jeton CSRF" 403 \
  "$(code -H 'Sec-Fetch-Site: cross-site' -d "read=1&id=$(id virt_A)" "$P/virtualization.php")"

# Rattachement : droit de modifier les ressources du plugin et entité.
case $ROLE in none|reader)
  expect "front/virtualization.php : rattacher une VM de A" 403 \
    "$(code -d "link=1&id=$(id virt_A)&vm=$(id virtvm_A)&items_id=1&_glpi_csrf_token=$(csrf)" "$P/virtualization.php")" ;;
esac
[ "$ROLE" != admin ] && expect "front/virtualization.php : rattacher une VM de B" 403 \
  "$(code -d "link=1&id=$(id virt_B)&vm=$(id virtvm_B)&items_id=1&_glpi_csrf_token=$(csrf)" "$P/virtualization.php")"

# Gestion des plateformes : droit de configuration de GLPI (aucun des profils de test sauf super-admin).
if [ "$ROLE" != admin ]; then
  expect "front/virtualization.php : ajout d'une plateforme" 403 \
    "$(code -d "add=1&name=x&entities_id=$(id a)&kind=proxmox&api_host=x.example.test&_glpi_csrf_token=$(csrf)" "$P/virtualization.php")"
  expect "front/virtualization.php : modification de la plateforme de A" 403 \
    "$(code -d "update=1&id=$(id virt_A)&name=x&_glpi_csrf_token=$(csrf)" "$P/virtualization.php")"
  expect "front/virtualization.php : suppression de la plateforme de A" 403 \
    "$(code -d "purge=1&id=$(id virt_A)&_glpi_csrf_token=$(csrf)" "$P/virtualization.php")"
  for action in test price_save price_delete; do
    expect "front/virtualization.php : $action sur la plateforme de A" 403 \
      "$(code -d "$action=1&id=$(id virt_A)&scope=host&name=x&price_vcpu=1&_glpi_csrf_token=$(csrf)" "$P/virtualization.php")"
  done
fi
