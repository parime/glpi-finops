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
use GlpiPlugin\Finops\CustomerCredits;
use GlpiPlugin\Finops\Menu;
use GlpiPlugin\Finops\TimeCredit;

// Vue client des forfaits de temps (issue #156), interface simplifiée > Plugins > FinOps : lecture
// seule, droit à part (plugin_finops_customer), entité active seulement, tickets et tâches lisibles.
Session::checkRight(CustomerCredits::RIGHTNAME, READ);

$rows = CustomerCredits::listing();
$id = (int) ($_GET['id'] ?? ($rows[0]['id'] ?? 0));
$month = $_GET['month'] ?? '';
$detail = CustomerCredits::detail($id, is_string($month) ? $month : '');
if ($detail === null && isset($_GET['id'])) {
    // Forfait inconnu ou d'une autre entité : même réponse.
    throw new AccessDeniedHttpException();
}

$central = Session::getCurrentInterface() === 'central';
if ($central) {
    Html::header(CustomerCredits::getTypeName(2), '', 'management', Menu::class, Menu::TAB_BUDGETS);
} else {
    Html::helpHeader(CustomerCredits::getTypeName(2), 'plugins', 'finops');
}
TemplateRenderer::getInstance()->display('@finops/customercredits.html.twig', [
    'page_url'      => Menu::url(CustomerCredits::PAGE),
    'entity'        => Dropdown::getDropdownName('glpi_entities', (int) Session::getActiveEntity()),
    'rows'          => $rows,
    'selected'      => array_column($rows, null, 'id')[$id] ?? null,
    'detail'        => $detail,
    'statuses'      => TimeCredit::statuses(),
    'period_states' => TimeCredit::periodStates(),
]);
if ($central) {
    Html::footer();
} else {
    Html::helpFooter();
}
