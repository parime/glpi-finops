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
use GlpiPlugin\Finops\BudgetMonitor;
use GlpiPlugin\Finops\BusinessMetric;
use GlpiPlugin\Finops\Carbon\FactorSets;
use GlpiPlugin\Finops\ConfigPage;
use GlpiPlugin\Finops\CostReport;
use GlpiPlugin\Finops\DockerBridge;
use GlpiPlugin\Finops\ExchangeRate;
use GlpiPlugin\Finops\Menu;
use GlpiPlugin\Finops\NativeCost;
use GlpiPlugin\Finops\NativeCostMonths;
use GlpiPlugin\Finops\PageTitle;

// Page d'accueil du plugin, seule entrée de menu (Gestion > FinOps) : droit de lecture du plugin.
Session::checkRight(Menu::RIGHTNAME, READ);

$tables = CostReport::byProviderAndMonth();
$nativeTables = NativeCost::types() === [] ? [] : NativeCostMonths::tables(NativeCost::items(date('Y-m-d')));

Html::header(PageTitle::of('overview'), '', 'management', Menu::class, Menu::TAB_OVERVIEW);
TemplateRenderer::getInstance()->display('@finops/overview.html.twig', [
    'tabs'       => Menu::tabs(Menu::TAB_OVERVIEW),
    'tables'     => $tables,
    'month'      => date('Y-m'),
    // Totaux dans la devise de référence (issue #25), null sans devise de référence.
    'converted'        => ExchangeRate::convertTables($tables),
    'native_converted' => ExchangeRate::convertTables($nativeTables),
    'rates_url'        => ExchangeRate::canManage() ? Menu::url(Menu::TAB_IMPORT) . '#finops-rates' : '',
    'summary'    => CostReport::summary(),
    'import_url' => Session::haveRight(Menu::RIGHTNAME, CREATE) ? Menu::url(Menu::TAB_IMPORT) : '',
    'resources_url' => Menu::url(Menu::TAB_RESOURCES),
    // Budgets (issue #9) : dépassés et en risque, sur la période en cours.
    'budgets'    => BudgetMonitor::summary(),
    'budgets_url' => Menu::url(Menu::TAB_BUDGETS),
    // Coûts unitaires (issue #167) : dernier mois terminé de chaque métrique active.
    'unit_costs' => array_values(array_filter(
        BusinessMetric::listing(),
        static fn (array $m): bool => $m['is_active']
    )),
    'unitcost_url' => Menu::url(Menu::TAB_UNITCOSTS),
    // Contrats et licences de GLPI (issue #15) : à côté des coûts importés, s'ils sont activés.
    'native_url'    => Menu::url(Menu::TAB_NATIVE),
    'native_tables' => $nativeTables,
    // Dépendance aux fournisseurs (issue #14).
    'dependency_url' => Menu::url(Menu::TAB_DEPENDENCY),
    // Coût des applications (issue #16).
    'services_url' => Menu::url(Menu::TAB_SERVICES),
    // Services conteneurisés (issue #13) : seulement avec l'Inventaire Docker, pour qui peut le lire.
    'containers_url' => (new DockerBridge())->canRead() ? Menu::url(Menu::TAB_CONTAINERS) : '',
    // Empreinte carbone (issue #21), si elle est activée.
    'carbon_url' => FactorSets::isEnabled() ? Menu::url(Menu::TAB_CARBON) : '',
    // Vues enregistrées (issue #169).
    'views_url' => Menu::url(Menu::TAB_VIEWS),
    // Coûts du support et relevé du temps passé (issue #166).
    'support_url' => Menu::url(Menu::TAB_SUPPORT),
    // Prévisions et tendances (issue #17).
    'forecast_url' => Menu::url(Menu::TAB_FORECAST),
    'config_url' => Session::haveRight('config', UPDATE) ? ConfigPage::url(ConfigPage::TAB_SOURCES) : '',
]);
Html::footer();
