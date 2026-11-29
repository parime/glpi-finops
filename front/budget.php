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
use GlpiPlugin\Finops\BudgetAlert;
use GlpiPlugin\Finops\BudgetMonitor;
use GlpiPlugin\Finops\Config;
use GlpiPlugin\Finops\CostBudget;
use GlpiPlugin\Finops\Menu;

// Budgets et alertes de surcoût (issue #9), Gestion > FinOps > Budgets. Lecture : droit READ du
// plugin ; créer et modifier un budget : droit UPDATE et entité du budget ; supprimer : droit PURGE.
// Jeton CSRF vérifié par GLPI sur chaque POST (csrf_compliant).
Session::checkRight(Menu::RIGHTNAME, READ);

$pageUrl = Menu::url(Menu::TAB_BUDGETS);
$budget = new CostBudget();
$id = (int) ($_POST['id'] ?? 0);
$input = array_diff_key($_POST, ['add' => true, 'update' => true, 'purge' => true, 'check' => true]);

if (isset($_POST['add'])) {
    Session::checkRight(Menu::RIGHTNAME, UPDATE);
    // Entité du nouveau budget : une entité de la session seulement.
    if (!Session::haveAccessToEntity((int) ($input['entities_id'] ?? -1))) {
        $message = __('Choose an entity you have access to.', 'finops');
        Session::addMessageAfterRedirect(htmlescape($message), false, ERROR);
        Html::redirect($pageUrl . '?new=1');
    }
    $budget->check(-1, CREATE, $input);
    $newId = $budget->add($input);
    if ($newId !== false) {
        Session::addMessageAfterRedirect(htmlescape(__('Budget saved.', 'finops')), false, INFO);
        Html::redirect($pageUrl . '?' . http_build_query(['id' => $newId]));
    }
    Html::redirect($pageUrl . '?new=1');
} elseif (isset($_POST['update'])) {
    Session::checkRight(Menu::RIGHTNAME, UPDATE);
    $budget->check($id, UPDATE);
    $input = ['id' => $id] + $input;
    if (isset($input['entities_id']) && !Session::haveAccessToEntity((int) $input['entities_id'])) {
        unset($input['entities_id']);
    }
    if ($budget->update($input)) {
        Session::addMessageAfterRedirect(htmlescape(__('Budget saved.', 'finops')), false, INFO);
    }
    Html::redirect($pageUrl . '?' . http_build_query(['id' => $id]));
} elseif (isset($_POST['purge'])) {
    Session::checkRight(Menu::RIGHTNAME, PURGE);
    $budget->check($id, PURGE);
    $budget->delete(['id' => $id], true);
    Session::addMessageAfterRedirect(htmlescape(__('Budget deleted with its alert history.', 'finops')), false, INFO);
    Html::redirect($pageUrl);
} elseif (isset($_POST['check'])) {
    // Vérification immédiate des budgets des entités de la session : mêmes alertes et notifications
    // que la tâche automatique, jamais deux fois pour une même période.
    Session::checkRight(Menu::RIGHTNAME, UPDATE);
    $result = BudgetMonitor::check(BudgetMonitor::sessionWhere());
    Session::addMessageAfterRedirect(htmlescape(sprintf(
        __('%1$d budgets checked, %2$d new alerts', 'finops'),
        $result['checked'],
        $result['alerts']
    )), false, INFO);
    Html::redirect($pageUrl);
}

$selected = null;
$history = [];
if (isset($_GET['id'])) {
    // Budget d'une autre entité : refusé.
    $budget->check((int) $_GET['id'], READ);
    $selected = CostBudget::present($budget->fields);
    $history = BudgetAlert::history((int) $_GET['id']);
}
$status = (string) ($_GET['status'] ?? '');
if (!in_array($status, ['', 'risk', 'exceeded', 'warning', 'at_risk', 'ok', 'no_data'], true)) {
    $status = '';
}
$config = Config::load();

Html::header(Menu::getTypeName(), '', 'management', Menu::class, Menu::TAB_BUDGETS);
TemplateRenderer::getInstance()->display('@finops/budgets.html.twig', [
    'tabs'       => Menu::tabs(Menu::TAB_BUDGETS),
    'page_url'   => $pageUrl,
    'rows'       => CostBudget::listing($status),
    'summary'    => BudgetMonitor::summary(),
    'status'     => $status,
    'selected'   => $selected,
    'history'    => $history,
    'creating'   => $selected === null && !empty($_GET['new']) && CostBudget::canCreate(),
    'can_manage' => CostBudget::canCreate(),
    'can_purge'  => CostBudget::canPurge(),
    'scopes'     => CostBudget::scopes(),
    'periods'    => CostBudget::periods(),
    'statuses'   => CostBudget::statuses(),
    'levels'     => CostBudget::levels(),
    'defaults'   => [
        'currency' => $config['default_currency'],
        'warning'  => (int) $config['budget_warning'],
        'critical' => (int) $config['budget_critical'],
        'cost_center_tag' => $config['cost_center_tag'],
    ],
    'entity'     => (int) Session::getActiveEntity(),
    'import_url' => Session::haveRight(Menu::RIGHTNAME, CREATE) ? Menu::url(Menu::TAB_IMPORT) : '',
]);
Html::footer();
