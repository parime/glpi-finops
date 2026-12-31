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

use Glpi\Application\View\TemplateRenderer;
use Glpi\Exception\Http\AccessDeniedHttpException;
use GlpiPlugin\Finops\Menu;
use GlpiPlugin\Finops\PageTitle;
use GlpiPlugin\Finops\SupportCost;
use GlpiPlugin\Finops\SupportMath;

// Coûts du support (issue #166), Gestion > FinOps > Coûts > Coûts du support. Lecture seule : droit
// READ du plugin, puis droits de GLPI sur les tickets, leurs coûts et leurs tâches (SupportAccess).
Session::checkRight(Menu::RIGHTNAME, READ);

$filters = SupportCost::filters($_GET, (int) Session::getActiveEntity());
$report = SupportCost::report($filters);
if ($report === null) {
    throw new AccessDeniedHttpException();
}

Html::header(PageTitle::of('supportcost'), '', 'management', Menu::class, Menu::TAB_SUPPORT);
TemplateRenderer::getInstance()->display('@finops/supportcost.html.twig', [
    'tabs'       => Menu::tabs(Menu::TAB_OVERVIEW),
    'page_url'   => Menu::url(Menu::TAB_SUPPORT),
    'costs_url'  => Menu::url(Menu::TAB_SUPPORT),
    'time_url'   => Menu::url(Menu::TAB_SUPPORT_TIME),
    'uncovered_url' => Menu::url(Menu::TAB_SUPPORT_UNCOVERED),
    'export_url' => Menu::url('supportcost.export'),
    'filters'    => $filters,
    'dimensions' => SupportCost::dimensions(),
    'report'     => $report,
    'max_rows'   => SupportCost::MAX_ROWS,
    'max_months' => SupportMath::MAX_MONTHS,
] + SupportCost::missing($report['levels']));
Html::footer();
