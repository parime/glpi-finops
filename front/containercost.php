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
use GlpiPlugin\Finops\ContainerCost;
use GlpiPlugin\Finops\Menu;
use GlpiPlugin\Finops\PageTitle;

// Coût des services conteneurisés de l'Inventaire Docker (issue #13), Gestion > FinOps > Coûts > Services
// conteneurisés. Droit de lecture du plugin, puis droits et entités de GLPI et de l'Inventaire Docker sur chaque
// hôte et chaque service. Lecture seule.
Session::checkRight(Menu::RIGHTNAME, READ);

$search = is_string($_GET['search'] ?? null) ? mb_substr(trim($_GET['search']), 0, 100) : '';
$host = is_numeric($_GET['host'] ?? null) ? max(0, (int) $_GET['host']) : 0;

Html::header(PageTitle::of('containercost'), '', 'management', Menu::class, Menu::TAB_OVERVIEW);
TemplateRenderer::getInstance()->display('@finops/containercosts.html.twig', ContainerCost::page(
    date('Y-m-d'),
    $_GET['month'] ?? null,
    $search,
    $host
) + [
    'tabs'          => Menu::tabs(Menu::TAB_OVERVIEW),
    'page_url'      => Menu::url(Menu::TAB_CONTAINERS),
    'resources_url' => Menu::url(Menu::TAB_RESOURCES),
]);
Html::footer();
