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
use GlpiPlugin\Finops\Carbon\CarbonReport;
use GlpiPlugin\Finops\Carbon\FactorSets;
use GlpiPlugin\Finops\CarbonImport;
use GlpiPlugin\Finops\ConfigPage;
use GlpiPlugin\Finops\DependencyMath;
use GlpiPlugin\Finops\ExchangeRate;
use GlpiPlugin\Finops\Menu;

// Empreinte carbone (issue #21), Gestion > FinOps > Coûts > Carbone. Droit de lecture du plugin, entités de la
// session, et droits de GLPI sur chaque application nommée. Lecture seule ; désactivée par défaut.
Session::checkRight(Menu::RIGHTNAME, READ);

$enabled = FactorSets::isEnabled();
$filters = CarbonReport::filters($_GET);
$page = $enabled ? CarbonReport::page($filters, date('Y-m-d')) : [];

Html::header(Menu::getTypeName(), '', 'management', Menu::class, Menu::TAB_OVERVIEW);
TemplateRenderer::getInstance()->display('@finops/carbon.html.twig', $page + [
    'tabs'       => Menu::tabs(Menu::TAB_OVERVIEW),
    'enabled'    => $enabled,
    'filters'    => $filters,
    'periods'    => DependencyMath::PERIODS,
    'groups'     => CarbonReport::groups(),
    'methods'    => CarbonReport::methods(),
    'reasons'    => CarbonReport::reasons(),
    'max_rows'   => CarbonReport::MAX_ROWS,
    'page_url'   => Menu::url(Menu::TAB_CARBON),
    'export_url' => Menu::url('carbon.export', $filters),
    'import_url' => CarbonImport::canCreate() ? Menu::url(Menu::TAB_CARBON_IMPORT) : '',
    'rates_url'  => ExchangeRate::canManage() ? Menu::url(Menu::TAB_IMPORT) . '#finops-rates' : '',
    'config_url' => Session::haveRight('config', UPDATE) ? ConfigPage::url() . '#finops-carbon' : '',
]);
Html::footer();
