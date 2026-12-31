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
use GlpiPlugin\Finops\AnomalyMath;
use GlpiPlugin\Finops\ConfigPage;
use GlpiPlugin\Finops\CostAnomaly;
use GlpiPlugin\Finops\Menu;
use GlpiPlugin\Finops\PageTitle;

// Anomalies de coût (issue #18), Gestion > FinOps > Anomalies. Lecture : droit READ du plugin,
// anomalies des entités de la session seulement ; « Détecter maintenant » : droit UPDATE du plugin,
// recalcul limité aux entités de la session. CSRF contrôlé par GLPI sur chaque POST.
Session::checkRight(Menu::RIGHTNAME, READ);

$pageUrl = Menu::url(Menu::TAB_ANOMALIES);

if (isset($_POST['detect'])) {
    Session::checkRight(Menu::RIGHTNAME, UPDATE);
    $result = CostAnomaly::detect();
    Session::addMessageAfterRedirect(htmlescape(sprintf(
        __('%1$d cost series checked: %2$d anomalies, %3$d new, %4$d no longer valid.', 'finops'),
        $result['series'],
        $result['found'],
        $result['added'],
        $result['removed']
    )), false, INFO);
    Html::redirect($pageUrl);
}

$severity = (string) ($_GET['severity'] ?? '');
if (!in_array($severity, [AnomalyMath::SEVERITY_MODERATE, AnomalyMath::SEVERITY_STRONG], true)) {
    $severity = '';
}
$listing = CostAnomaly::listing(null, $severity);

Html::header(PageTitle::of('anomaly'), '', 'management', Menu::class, Menu::TAB_ANOMALIES);
TemplateRenderer::getInstance()->display('@finops/anomalies.html.twig', [
    'tabs'        => Menu::tabs(Menu::TAB_ANOMALIES),
    'page_url'    => $pageUrl,
    'rows'        => $listing['rows'],
    'total_rows'  => $listing['total'],
    'max_rows'    => CostAnomaly::MAX_ROWS,
    'list_days'   => CostAnomaly::LIST_DAYS,
    'detect_days' => CostAnomaly::DETECT_DAYS,
    'min_history' => AnomalyMath::MIN_HISTORY,
    'severity'    => $severity,
    'settings'    => CostAnomaly::settings(),
    'can_detect'  => Session::haveRight(Menu::RIGHTNAME, UPDATE),
    'config_url'  => Session::haveRight('config', UPDATE) ? ConfigPage::url() : '',
    'import_url'  => Session::haveRight(Menu::RIGHTNAME, CREATE) ? Menu::url(Menu::TAB_IMPORT) : '',
]);
Html::footer();
