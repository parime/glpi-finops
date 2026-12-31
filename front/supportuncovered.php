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
use GlpiPlugin\Finops\SupportAccess;
use GlpiPlugin\Finops\SupportUncovered;

// Tickets hors contrat (issue #156), Gestion > FinOps > Coûts > Coûts du support > Tickets hors contrat.
// Lecture seule : droit READ du plugin, entité de la session, puis droits de GLPI sur les tickets et leurs
// tâches (SupportAccess). export=csv : la même liste en fichier.
Session::checkRight(Menu::RIGHTNAME, READ);

$filters = SupportUncovered::filters($_GET, (int) Session::getActiveEntity());
$report = SupportUncovered::report($filters);
$export = ($_GET['export'] ?? '') === 'csv';
if ($report === null || ($export && $report['level'] === SupportAccess::NONE)) {
    throw new AccessDeniedHttpException();
}
if ($export) {
    $filename = sprintf('finops-uncovered-%d-%s-%s.csv', $filters['entity'], $filters['from'], $filters['to']);
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
    echo SupportUncovered::csv($report);

    return;
}

Html::header(PageTitle::of('supportuncovered'), '', 'management', Menu::class, Menu::TAB_SUPPORT_UNCOVERED);
TemplateRenderer::getInstance()->display('@finops/supportuncovered.html.twig', [
    'tabs'          => Menu::tabs(Menu::TAB_OVERVIEW),
    'page_url'      => Menu::url(Menu::TAB_SUPPORT_UNCOVERED),
    'costs_url'     => Menu::url(Menu::TAB_SUPPORT),
    'time_url'      => Menu::url(Menu::TAB_SUPPORT_TIME),
    'uncovered_url' => Menu::url(Menu::TAB_SUPPORT_UNCOVERED),
    'filters'       => $filters,
    'report'        => $report,
    'reasons'       => SupportUncovered::reasons(),
    'max_rows'      => SupportUncovered::MAX_ROWS,
]);
Html::footer();
