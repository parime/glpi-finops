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

declare(strict_types=1);

use Glpi\Application\View\TemplateRenderer;
use Glpi\Exception\Http\AccessDeniedHttpException;
use GlpiPlugin\Finops\Menu;
use GlpiPlugin\Finops\PageTitle;
use GlpiPlugin\Finops\PurchaseBudget;
use GlpiPlugin\Finops\PurchaseMath;
use GlpiPlugin\Finops\PurchaseOrder;
use GlpiPlugin\Finops\PurchaseReport;

// Commandes imputées aux budgets (issue #140), Gestion > FinOps > Budgets > Commandes. Lecture : droit READ du
// plugin, entités de la session, et réglage activé (désactivé par défaut).
Session::checkRight(Menu::RIGHTNAME, READ);
if (!PurchaseOrder::enabled()) {
    throw new AccessDeniedHttpException();
}

$filters = PurchaseReport::filters($_GET);
$all = PurchaseReport::rows();
$rows = array_filter($filters) === [] ? $all : PurchaseReport::rows($filters);
$count = static fn (callable $test): int => count(array_filter($all, $test));

Html::header(PageTitle::of('purchaseorder'), '', 'management', Menu::class, Menu::TAB_BUDGETS);
TemplateRenderer::getInstance()->display('@finops/purchase_orders.html.twig', [
    'tabs'        => Menu::tabs(Menu::TAB_BUDGETS),
    'page_url'    => Menu::url(Menu::TAB_PURCHASES),
    'form_url'    => Menu::url('purchaseorder.form'),
    'budgets_url' => Menu::url(Menu::TAB_BUDGETS),
    'exports'     => [
        __('Purchase orders', 'finops') => PurchaseReport::exportUrl(PurchaseReport::EXPORT_ORDERS, $filters),
        __('Order lines', 'finops')     => PurchaseReport::exportUrl(PurchaseReport::EXPORT_LINES, $filters),
        __('Invoices', 'finops')        => PurchaseReport::exportUrl(PurchaseReport::EXPORT_INVOICES, $filters),
    ],
    'rows'        => array_slice($rows, 0, PurchaseReport::MAX_ROWS),
    'count'       => count($rows),
    'filters'     => $filters,
    'filtered'    => array_filter($filters) !== [],
    'counts'      => [
        'draft' => $count(static fn (array $row): bool => $row['state'] === PurchaseMath::DRAFT),
        'open'  => $count(static fn (array $row): bool => in_array($row['state'], PurchaseMath::OPEN, true)),
        'late'  => $count(static fn (array $row): bool => $row['late']),
    ],
    'budgets'     => PurchaseBudget::overview($all),
    'statuses'    => PurchaseOrder::statuses(),
    'billings'    => PurchaseOrder::billings(),
    'gross'       => PurchaseReport::basis() === PurchaseMath::BASIS_GROSS,
    'can_create'  => PurchaseOrder::canCreate(),
]);
Html::footer();
