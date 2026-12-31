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
use GlpiPlugin\Finops\Config;
use GlpiPlugin\Finops\ConfigPage;
use GlpiPlugin\Finops\ExchangeRate;
use GlpiPlugin\Finops\Menu;
use GlpiPlugin\Finops\NativeCost;
use GlpiPlugin\Finops\NativeCostMath;
use GlpiPlugin\Finops\NativeCostMonths;
use GlpiPlugin\Finops\NativeCostReport;
use GlpiPlugin\Finops\PageTitle;

// Contrats et licences de GLPI (issue #15), Gestion > FinOps > Coûts > Contrats et licences. Droit de
// lecture du plugin, puis droits de GLPI sur les contrats, les licences et les informations financières.
// Choisir ce qui est compté : droit de modifier du plugin. Contrats et licences ne sont jamais modifiés.
// CSRF contrôlé par GLPI sur chaque POST (jeton sous GLPI 11, en-têtes Origin et Sec-Fetch-Site sous GLPI 12).
Session::checkRight(Menu::RIGHTNAME, READ);

$filters = NativeCostReport::filters($_GET);
if (isset($_POST['decide'])) {
    Session::checkRight(Menu::RIGHTNAME, UPDATE);
    $keys = array_values(array_filter((array) ($_POST['items'] ?? []), 'is_string'));
    $saved = NativeCost::decide($keys, is_string($_POST['decision'] ?? null) ? $_POST['decision'] : '');
    Session::addMessageAfterRedirect(htmlescape($saved > 0
        ? sprintf(_n('%d decision saved.', '%d decisions saved.', $saved, 'finops'), $saved)
        : __('Nothing saved: tick at least one contract or license you may read.', 'finops')), false, $saved > 0
        ? INFO : ERROR);
    Html::redirect(Menu::url(Menu::TAB_NATIVE, $filters));
}

$today = date('Y-m-d');
$enabled = NativeCost::enabledTypes();
$items = NativeCost::items($today);
$rows = NativeCostReport::rows($items, $filters, $today);
$tables = $enabled === [] ? [] : NativeCostMonths::tables($items, $today);

Html::header(PageTitle::of('nativecost'), '', 'management', Menu::class, Menu::TAB_OVERVIEW);
TemplateRenderer::getInstance()->display('@finops/nativecosts.html.twig', [
    'tabs'       => Menu::tabs(Menu::TAB_OVERVIEW),
    'page_url'   => Menu::url(Menu::TAB_NATIVE),
    'export_url' => Menu::url('nativecost.export', $filters),
    'config_url' => Session::haveRight('config', UPDATE) ? ConfigPage::url(ConfigPage::TAB_NATIVE) : '',
    'enabled'    => $enabled,
    'hidden'     => array_values(array_diff($enabled, NativeCost::types())),
    'tables'     => $tables,
    // Total dans la devise de référence (issue #25).
    'converted'  => ExchangeRate::convertTables($tables),
    'rates_url'  => ExchangeRate::canManage() ? Menu::url(Menu::TAB_IMPORT) . '#finops-rates' : '',
    'rows'       => array_slice($rows, 0, NativeCostReport::MAX_ROWS),
    'count'      => count($rows),
    'filters'    => $filters,
    'max_days'   => NativeCostReport::MAX_DAYS,
    'views'      => NativeCostReport::views(),
    'decisions'  => NativeCostReport::decisions(),
    'rules'      => NativeCostReport::rules(),
    'tacit'      => NativeCostMath::TACIT,
    'currency'   => Config::nativeCurrency(),
    'can_decide' => (bool) Session::haveRight(Menu::RIGHTNAME, UPDATE),
]);
Html::footer();
