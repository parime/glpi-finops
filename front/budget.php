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
use GlpiPlugin\Finops\BudgetTicket;
use GlpiPlugin\Finops\Config;
use GlpiPlugin\Finops\CostBudget;
use GlpiPlugin\Finops\Menu;
use GlpiPlugin\Finops\PageTitle;
use GlpiPlugin\Finops\PurchaseOrder;
use GlpiPlugin\Finops\ScopeValues;

// Budgets et alertes de surcoût (issue #9), Gestion > FinOps > Budgets. Lecture : droit READ du
// plugin ; créer et modifier un budget : droit UPDATE et entité du budget ; supprimer : droit PURGE ;
// créer le ticket proposé pour un budget en dépassement : lecture du budget et droit de créer un ticket.
// CSRF contrôlé par GLPI sur chaque POST (jeton sous GLPI 11, en-têtes Origin et Sec-Fetch-Site sous GLPI 12).
Session::checkRight(Menu::RIGHTNAME, READ);

$pageUrl = Menu::url(Menu::TAB_BUDGETS);
$budget = new CostBudget();
$id = (int) ($_POST['id'] ?? 0);
$input = array_diff_key($_POST, ['add' => true, 'update' => true, 'purge' => true, 'check' => true,
    'create_ticket' => true, 'alerts_id' => true]);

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
} elseif (isset($_POST['create_ticket'])) {
    // Ticket proposé (issue #9) : créé seulement sur ce clic, prérempli, puis ouvert pour être
    // complété ; un ticket encore ouvert pour la même période est réutilisé.
    $budget->check($id, READ);
    Session::checkRight(Ticket::$rightname, CREATE);
    $result = BudgetTicket::propose($budget, max(0, (int) ($_POST['alerts_id'] ?? 0)));
    if ($result['id'] > 0) {
        if (!$result['created']) {
            Session::addMessageAfterRedirect(
                htmlescape(__('An open ticket already exists for this budget and this period.', 'finops')),
                false,
                INFO
            );
        }
        Html::redirect(Ticket::getFormURLWithID($result['id']));
    }
    Session::addMessageAfterRedirect(htmlescape($result['error']), false, WARNING);
    Html::redirect($pageUrl . '?' . http_build_query(['id' => $id]));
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
$tickets = [];
if (isset($_GET['id'])) {
    // Budget d'une autre entité : refusé.
    $budget->check((int) $_GET['id'], READ);
    $selected = CostBudget::present($budget->fields);
    $history = BudgetAlert::history((int) $_GET['id']);
    $tickets = BudgetTicket::forBudget((int) $_GET['id']);
}
$status = (string) ($_GET['status'] ?? '');
if (!in_array($status, ['', 'risk', 'exceeded', 'over_committed', 'warning', 'at_risk', 'ok', 'no_data'], true)) {
    $status = '';
}
$config = Config::load();

Html::header(PageTitle::of('budget'), '', 'management', Menu::class, Menu::TAB_BUDGETS);
TemplateRenderer::getInstance()->display('@finops/budgets.html.twig', [
    'tabs'       => Menu::tabs(Menu::TAB_BUDGETS),
    'page_url'   => $pageUrl,
    'rows'       => CostBudget::listing($status),
    'summary'    => BudgetMonitor::summary(),
    'status'     => $status,
    'selected'   => $selected,
    'history'    => $history,
    'tickets'    => $tickets,
    'can_ticket' => BudgetTicket::canPropose(),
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
    // Valeurs proposées dans le formulaire, lu seulement par qui peut l'ouvrir.
    'known'      => CostBudget::canCreate() && ($selected !== null || !empty($_GET['new'])) ? ScopeValues::known() : [],
    'import_url' => Session::haveRight(Menu::RIGHTNAME, CREATE) ? Menu::url(Menu::TAB_IMPORT) : '',
    'purchases_url' => PurchaseOrder::canView() ? Menu::url(Menu::TAB_PURCHASES) : '',
    'timecredits_url' => Menu::url(\GlpiPlugin\Finops\TimeCredit::PAGE),
]);
Html::footer();
