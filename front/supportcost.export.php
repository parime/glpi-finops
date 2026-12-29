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

use Glpi\Exception\Http\AccessDeniedHttpException;
use GlpiPlugin\Finops\Menu;
use GlpiPlugin\Finops\SupportCost;

// Export CSV des coûts du support (issue #166) : mêmes filtres, mêmes droits et mêmes lignes que
// front/supportcost.php.
Session::checkRight(Menu::RIGHTNAME, READ);

$filters = SupportCost::filters($_GET, (int) Session::getActiveEntity());
$report = SupportCost::report($filters);
if ($report === null) {
    throw new AccessDeniedHttpException();
}
$filename = sprintf('finops-support-%s-%s-%s.csv', $filters['by'], $filters['from'], $filters['to']);
header('Content-Type: text/csv; charset=UTF-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');
echo SupportCost::csv($report, $filters['by']);
