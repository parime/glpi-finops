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

declare(strict_types=1);

use GlpiPlugin\Finops\AccountingCsv;
use GlpiPlugin\Finops\Config;
use GlpiPlugin\Finops\Estimate;
use GlpiPlugin\Finops\EstimatePage;
use GlpiPlugin\Finops\Menu;

// Export CSV d'une estimation (issue #170) : mêmes droits que l'onglet (lecture de FinOps, lecture du ticket, du
// changement ou du projet), au format de l'export comptable.
Session::checkRight(Menu::RIGHTNAME, READ);
$item = Estimate::item($_GET['itemtype'] ?? '', $_GET['items_id'] ?? 0, READ);

$name = 'finops-estimate-' . strtolower($item::getType()) . '-' . (int) $item->getID();
header('Content-Type: text/csv; charset=' . AccountingCsv::ENCODINGS[Config::csvSettings()['encoding']]);
header('Content-Disposition: attachment; filename="' . $name . '.csv"');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');
echo EstimatePage::csv($item);
