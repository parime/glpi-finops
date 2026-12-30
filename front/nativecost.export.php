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

use GlpiPlugin\Finops\AccountingCsv;
use GlpiPlugin\Finops\Config;
use GlpiPlugin\Finops\Menu;
use GlpiPlugin\Finops\NativeCost;
use GlpiPlugin\Finops\NativeCostReport;

// Export CSV des contrats et des licences (issue #15) : mêmes filtres, mêmes droits et mêmes lignes que
// front/nativecost.php.
Session::checkRight(Menu::RIGHTNAME, READ);

$today = date('Y-m-d');
$rows = NativeCostReport::rows(NativeCost::items($today), NativeCostReport::filters($_GET), $today);
header('Content-Type: text/csv; charset=' . AccountingCsv::ENCODINGS[Config::csvSettings()['encoding']]);
header('Content-Disposition: attachment; filename="finops-contracts-licenses-' . $today . '.csv"');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');
echo NativeCostReport::csv($rows, substr($today, 0, 7));
