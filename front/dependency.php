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
use GlpiPlugin\Finops\DependencyMath;
use GlpiPlugin\Finops\DependencyReport;
use GlpiPlugin\Finops\Menu;
use GlpiPlugin\Finops\PageTitle;
use GlpiPlugin\Finops\ProviderSupplier;

// Dépendance aux fournisseurs (issue #14), Gestion > FinOps > Coûts > Dépendance aux fournisseurs. Droit
// de lecture du plugin ; relier un fournisseur de GLPI : droit de modifier du plugin, lecture du
// fournisseur et accès à son entité. GRC Manager, s'il est actif, est lu avec ses propres droits.
// CSRF contrôlé par GLPI sur chaque POST (jeton sous GLPI 11, en-têtes Origin et Sec-Fetch-Site sous GLPI 12).
Session::checkRight(Menu::RIGHTNAME, READ);

$months = DependencyMath::period($_GET['months'] ?? null);
if (isset($_POST['link']) || isset($_POST['unlink'])) {
    Session::checkRight(Menu::RIGHTNAME, UPDATE);
    $provider = is_string($_POST['provider'] ?? null) ? $_POST['provider'] : '';
    $supplier = is_numeric($_POST['suppliers_id'] ?? null) ? (int) $_POST['suppliers_id'] : 0;
    $saved = isset($_POST['link'])
        ? ProviderSupplier::add($provider, $supplier) : ProviderSupplier::remove($provider, $supplier);
    Session::addMessageAfterRedirect(htmlescape($saved
        ? __('Suppliers updated.', 'finops')
        : __('Nothing saved: choose a provider and a GLPI supplier of your entities.', 'finops')), false, $saved
        ? INFO : ERROR);
    Html::redirect(Menu::url(Menu::TAB_DEPENDENCY, ['months' => $months]));
}

Html::header(PageTitle::of('dependency'), '', 'management', Menu::class, Menu::TAB_OVERVIEW);
TemplateRenderer::getInstance()->display('@finops/dependency.html.twig', DependencyReport::page(
    date('Y-m-d'),
    $months
) + [
    'tabs'     => Menu::tabs(Menu::TAB_OVERVIEW),
    'page_url' => Menu::url(Menu::TAB_DEPENDENCY),
    'periods'  => DependencyMath::PERIODS,
    'can_link' => (bool) Session::haveRight(Menu::RIGHTNAME, UPDATE) && (bool) Supplier::canView(),
    'entities' => array_values($_SESSION['glpiactiveentities'] ?? []),
]);
Html::footer();
