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
use GlpiPlugin\Finops\ApplianceCost;
use GlpiPlugin\Finops\DependencyMath;
use GlpiPlugin\Finops\Menu;
use GlpiPlugin\Finops\PageTitle;

// Coût des applications de GLPI (issue #16), Gestion > FinOps > Coûts > Coût des applications. Droit de
// lecture du plugin, puis droits et entités de GLPI sur chaque application et chacun de ses éléments.
// Lecture seule.
Session::checkRight(Menu::RIGHTNAME, READ);

$months = DependencyMath::period($_GET['months'] ?? null);
$search = is_string($_GET['search'] ?? null) ? mb_substr(trim($_GET['search']), 0, 100) : '';

Html::header(PageTitle::of('servicecost'), '', 'management', Menu::class, Menu::TAB_OVERVIEW);
TemplateRenderer::getInstance()->display('@finops/servicecosts.html.twig', ApplianceCost::page(
    date('Y-m-d'),
    $months,
    $search
) + [
    'tabs'     => Menu::tabs(Menu::TAB_OVERVIEW),
    'page_url' => Menu::url(Menu::TAB_SERVICES),
    'periods'  => DependencyMath::PERIODS,
]);
Html::footer();
