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

use Glpi\Exception\Http\NotFoundHttpException;
use GlpiPlugin\Finops\CostView;
use GlpiPlugin\Finops\CostViewAccess;
use GlpiPlugin\Finops\CostViewReport;
use GlpiPlugin\Finops\Menu;

// Export CSV d'une vue de coûts (issue #169) : mêmes droits et mêmes lignes que front/costview.php.
Session::checkRight(Menu::RIGHTNAME, READ);

$view = new CostView();
$id = (int) ($_GET['id'] ?? 0);
// Pour GLPI, l'identifiant 0 est un nouvel objet, que check() accepterait.
if ($id <= 0) {
    throw new NotFoundHttpException();
}
$view->check($id, READ);
$report = CostViewReport::build($view->fields, CostViewAccess::forSession($view->fields));
$filename = sprintf('finops-view-%d-%s-%s.csv', $view->getID(), $report['from'], $report['to']);
header('Content-Type: text/csv; charset=UTF-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');
echo CostViewReport::csv($report, (string) $view->fields['group_by']);
