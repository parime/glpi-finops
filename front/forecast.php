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
use GlpiPlugin\Finops\CostForecast;
use GlpiPlugin\Finops\ForecastMath;
use GlpiPlugin\Finops\Menu;
use GlpiPlugin\Finops\PageTitle;

// Prévisions et tendances des coûts (issue #17), Gestion > FinOps > Prévisions. Lecture seule :
// droit READ du plugin, coûts des entités de la session seulement, une prévision par devise.
// Sous-page de l'onglet Coûts (la barre d'onglets est limitée à 7 écrans).
Session::checkRight(Menu::RIGHTNAME, READ);

Html::header(PageTitle::of('forecast'), '', 'management', Menu::class, Menu::TAB_OVERVIEW);
TemplateRenderer::getInstance()->display('@finops/forecast.html.twig', [
    'tabs'       => Menu::tabs(Menu::TAB_OVERVIEW),
    'costs_url'  => Menu::url(Menu::TAB_OVERVIEW),
    'reports'    => CostForecast::report(),
    'history'    => ForecastMath::HISTORY_MONTHS,
    'min_months' => ForecastMath::MIN_MONTHS,
    'trend_months' => ForecastMath::TREND_MONTHS,
    'stable'     => ForecastMath::STABLE_PERCENT,
    'import_url' => Session::haveRight(Menu::RIGHTNAME, CREATE) ? Menu::url(Menu::TAB_IMPORT) : '',
    'budget_url' => Menu::url(Menu::TAB_BUDGETS),
]);
Html::footer();
