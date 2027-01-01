<?php

/**
 * -------------------------------------------------------------------------
 * FinOps plugin for GLPI
 * Copyright (C) 2026 Vincent GUILLOTTE
 * https://github.com/parime/glpi-finops
 * -------------------------------------------------------------------------
 * LICENSE
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version. See LICENSE for the full text.
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Finops\Compat\Base;

use GlpiPlugin\Finops\Compat\GlpiVersion;
use GlpiPlugin\Finops\Menu;
use GlpiPlugin\Finops\SecuredRecord;

/*
 * Parent des objets du plugin enregistrés en base (CostLine, CostImport, Resource) : redéclare
 * $rightname sans type en GLPI 11, typé en GLPI 12 (voir GlpiVersion). Un seul droit pour le plugin,
 * plugin_finops, repris par la constante RIGHTNAME de chaque classe enfant. Les colonnes chiffrées
 * (constante SECURED_FIELDS) restent hors de l'API et de la saisie reprise après un refus.
 */
if (GlpiVersion::isAtLeast12()) {
    abstract class RecordBase extends SecuredRecord
    {
        public static string $rightname = Menu::RIGHTNAME;
    }
} else {
    abstract class RecordBase extends SecuredRecord
    {
        public static $rightname = Menu::RIGHTNAME;
    }
}
