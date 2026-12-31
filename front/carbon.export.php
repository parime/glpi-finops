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
use GlpiPlugin\Finops\Carbon\CarbonReport;
use GlpiPlugin\Finops\Carbon\FactorSets;
use GlpiPlugin\Finops\Config;
use GlpiPlugin\Finops\Menu;

// Export CSV de l'empreinte carbone (issue #21) : mêmes filtres, mêmes droits et mêmes lignes que front/carbon.php.
Session::checkRight(Menu::RIGHTNAME, READ);

if (!FactorSets::isEnabled()) {
    Html::redirect(Menu::url(Menu::TAB_CARBON));
}
$filters = CarbonReport::filters($_GET);
$today = date('Y-m-d');
$csv = CarbonReport::csv(CarbonReport::page($filters, $today), $filters);
header('Content-Type: text/csv; charset=' . AccountingCsv::ENCODINGS[Config::csvSettings()['encoding']]);
header('Content-Disposition: attachment; filename="finops-carbon-' . $filters['group'] . '-' . $today . '.csv"');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');
echo $csv;
