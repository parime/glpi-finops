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
use Glpi\Exception\Http\NotFoundHttpException;
use GlpiPlugin\Finops\Menu;
use GlpiPlugin\Finops\PageTitle;
use GlpiPlugin\Finops\TimeCredit;
use GlpiPlugin\Finops\TimeCreditCosts;
use GlpiPlugin\Finops\TimeCreditMath;
use GlpiPlugin\Finops\TimeCreditMonitor;
use GlpiPlugin\Finops\TimeCreditRates;

// Forfaits de temps (issue #138), Gestion > FinOps > Budgets > Forfaits de temps, et onglets des
// contrats et des tickets. Lecture : droit READ du plugin et entité du forfait ; créer, modifier,
// vérifier, marquer une tâche « non décomptée » : droit UPDATE ; supprimer : droit PURGE. Le contrat
// (création) et le ticket (tâche) doivent être lisibles. Jeton CSRF vérifié par GLPI sur chaque POST.
Session::checkRight(Menu::RIGHTNAME, READ);

$pageUrl = Menu::url(TimeCredit::PAGE);
$credit = new TimeCredit();
$id = (int) ($_POST['id'] ?? 0);
$input = array_intersect_key($_POST, array_flip([
    'contracts_id', 'name', 'begin_date', 'end_date', 'unit', 'quantity', 'hours_per_day', 'rounding',
    'carry_over', 'hourly_rate', 'currency', 'warning_threshold', 'critical_threshold', 'notify', 'users_id',
    'is_active', 'comment',
]));

/**
 * Le contrat choisi doit être lisible et dans une entité de la session (sinon : page refusée).
 */
$checkContract = static function (int $contractId): void {
    $contract = new Contract();
    $contract->check($contractId, READ);
    if (!Session::haveAccessToEntity((int) $contract->fields['entities_id'])) {
        throw new AccessDeniedHttpException();
    }
};

if (isset($_POST['add'])) {
    Session::checkRight(Menu::RIGHTNAME, UPDATE);
    $checkContract((int) ($input['contracts_id'] ?? 0));
    $newId = $credit->add($input);
    if ($newId !== false) {
        Session::addMessageAfterRedirect(htmlescape(__('Time credit saved.', 'finops')), false, INFO);
        Html::redirect($pageUrl . '?' . http_build_query(['id' => $newId]));
    }
    Html::back();
} elseif (isset($_POST['update'])) {
    Session::checkRight(Menu::RIGHTNAME, UPDATE);
    $credit->check($id, UPDATE);
    // Contrat changé seulement : le nouveau contrat doit être lisible.
    if (isset($input['contracts_id']) && (int) $input['contracts_id'] !== (int) $credit->fields['contracts_id']) {
        $checkContract((int) $input['contracts_id']);
    } else {
        unset($input['contracts_id']);
    }
    if ($credit->update(['id' => $id] + $input)) {
        Session::addMessageAfterRedirect(htmlescape(__('Time credit saved.', 'finops')), false, INFO);
    }
    Html::redirect($pageUrl . '?' . http_build_query(['id' => $id]));
} elseif (isset($_POST['add_rate']) || isset($_POST['delete_rate'])) {
    // Tarifs du forfait par catégorie de tâche, à partir d'une date (issue #156).
    Session::checkRight(Menu::RIGHTNAME, UPDATE);
    $credit->check($id, UPDATE);
    if (isset($_POST['delete_rate'])) {
        TimeCreditRates::delete($id, (int) $_POST['delete_rate']);
        Session::addMessageAfterRedirect(htmlescape(__('Rate deleted.', 'finops')), false, INFO);
    } else {
        $saved = TimeCreditRates::save(
            $id,
            (int) ($_POST['taskcategories_id'] ?? 0),
            $_POST['category_rate'] ?? '',
            $_POST['rate_begin'] ?? ''
        );
        Session::addMessageAfterRedirect(htmlescape($saved
            ? __('Rate saved.', 'finops')
            : __('Give an hourly rate of zero or more and its first day.', 'finops')), false, $saved ? INFO : ERROR);
    }
    Html::redirect($pageUrl . '?' . http_build_query(['id' => $id]));
} elseif (isset($_POST['write_costs']) || isset($_POST['withdraw_costs'])) {
    // Coûts de ticket de GLPI (issue #156) : droits de GLPI vérifiés ligne par ligne par TimeCreditCosts.
    Session::checkRight(Menu::RIGHTNAME, UPDATE);
    $credit->check($id, UPDATE);
    if (isset($_POST['write_costs']) && !TimeCreditCosts::isEnabled()) {
        throw new AccessDeniedHttpException();
    }
    $done = isset($_POST['write_costs'])
        ? TimeCreditCosts::apply($credit->fields)
        : TimeCreditCosts::withdraw($credit->fields);
    if ($done === null) {
        $refusal = TimeCreditCosts::refusal($credit->fields);
        $message = $refusal !== '' ? $refusal : __('Another writing is in progress: try again.', 'finops');
    } else {
        $message = sprintf(
            __('Ticket costs added: %1$d, updated: %2$d, removed: %3$d.', 'finops'),
            $done['created'] ?? 0,
            $done['updated'] ?? 0,
            $done['removed']
        );
    }
    Session::addMessageAfterRedirect(htmlescape($message), false, $done === null ? ERROR : INFO);
    if (($done['denied'] ?? 0) > 0) {
        Session::addMessageAfterRedirect(htmlescape(sprintf(
            __('Costs left out because your GLPI rights on the ticket or its costs do not allow it: %d.', 'finops'),
            $done['denied']
        )), false, WARNING);
    }
    Html::redirect($pageUrl . '?' . http_build_query(['id' => $id]));
} elseif (isset($_POST['purge'])) {
    Session::checkRight(Menu::RIGHTNAME, PURGE);
    $credit->check($id, PURGE);
    $credit->delete(['id' => $id], true);
    $message = __('Time credit deleted. The contract, tickets and tasks are kept.', 'finops');
    Session::addMessageAfterRedirect(htmlescape($message), false, INFO);
    Html::redirect($pageUrl);
} elseif (isset($_POST['check'])) {
    // Mêmes alertes et notifications que la tâche automatique, jamais deux fois pour un niveau.
    Session::checkRight(Menu::RIGHTNAME, UPDATE);
    $result = TimeCreditMonitor::check(TimeCreditMonitor::sessionWhere());
    Session::addMessageAfterRedirect(htmlescape(sprintf(
        __('%1$d time credits checked, %2$d new alerts', 'finops'),
        $result['checked'],
        $result['alerts']
    )), false, INFO);
    Html::redirect($pageUrl);
} elseif (isset($_POST['exclude_task']) || isset($_POST['include_task'])) {
    // Tâche marquée « non décomptée » (geste commercial, garantie) ou remise dans le décompte : la
    // tâche elle-même n'est pas modifiée. Ticket de la tâche lisible par l'utilisateur.
    Session::checkRight(Menu::RIGHTNAME, UPDATE);
    $task = new TicketTask();
    if (!$task->getFromDB((int) ($_POST['tickettasks_id'] ?? 0))) {
        throw new NotFoundHttpException();
    }
    (new Ticket())->check((int) $task->fields['tickets_id'], READ);
    TimeCreditMonitor::setExcluded($task->getID(), isset($_POST['exclude_task']), (string) ($_POST['reason'] ?? ''));
    Session::addMessageAfterRedirect(htmlescape(isset($_POST['exclude_task'])
        ? __('The task is no longer counted in the time credits.', 'finops')
        : __('The task is counted again in the time credits.', 'finops')), false, INFO);
    Html::back();
}

$selected = null;
$costs = null;
$tasks = [];
$history = [];
$months = [];
$month = '';
if (isset($_GET['id'])) {
    // Forfait d'une autre entité : refusé.
    $credit->check((int) $_GET['id'], READ);
    $selected = TimeCredit::present($credit->fields);
    $all = TimeCreditMonitor::tasks($credit->fields);
    // Relevé mensuel : mois de la période, choisi dans la liste (aucun par défaut : toute la période).
    for ($cursor = substr($selected['begin_date'], 0, 7); $cursor <= substr($selected['end_date'], 0, 7);) {
        $months[] = $cursor;
        $cursor = date('Y-m', (int) strtotime($cursor . '-01 +1 month'));
        if (count($months) >= 120) {
            break;
        }
    }
    $month = is_string($_GET['month'] ?? null) && in_array($_GET['month'], $months, true) ? $_GET['month'] : '';
    if ($month !== '') {
        $all = array_values(array_filter($all, static fn (array $t): bool => str_starts_with($t['date'], $month)));
    }
    $tasks = TimeCredit::presentTasks($all);
    if (($_GET['export'] ?? '') === 'csv') {
        $filename = sprintf('finops-forfait-%d-%s.csv', $selected['id'], $month !== '' ? $month : 'periode');
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('X-Content-Type-Options: nosniff');
        echo TimeCredit::csv($selected, $tasks);

        return;
    }
    $history = TimeCreditMonitor::history((int) $_GET['id']);
    $written = TimeCredit::canCreate() ? TimeCreditCosts::count($selected['id']) : 0;
    if (TimeCredit::canCreate() && (TimeCreditCosts::isEnabled() || $written > 0)) {
        $refusal = TimeCreditCosts::isEnabled()
            ? TimeCreditCosts::refusal($credit->fields)
            : __('Writing the ticket costs is turned off in the configuration of the plugin.', 'finops');
        $costs = [
            'written' => $written,
            'refusal' => $refusal,
            'plan'    => $refusal === '' ? TimeCreditCosts::plan($credit->fields) : null,
        ];
    }
}
$status = (string) ($_GET['status'] ?? '');
if (!in_array($status, array_merge([''], ['alert'], TimeCreditMath::STATUSES), true)) {
    $status = '';
}

Html::header(PageTitle::of('timecredit'), '', 'management', Menu::class, Menu::TAB_BUDGETS);
TemplateRenderer::getInstance()->display('@finops/timecredits.html.twig', [
    'tabs'          => Menu::tabs(Menu::TAB_BUDGETS),
    'page_url'      => $pageUrl,
    'budgets_url'   => Menu::url(Menu::TAB_BUDGETS),
    'rows'          => TimeCredit::listing($status),
    'status'        => $status,
    'selected'      => $selected,
    'tasks'         => $tasks,
    'history'       => $history,
    'months'        => $months,
    'month'         => $month,
    'creating'      => $selected === null && !empty($_GET['new']) && TimeCredit::canCreate(),
    'can_manage'    => TimeCredit::canCreate(),
    'can_purge'     => TimeCredit::canPurge(),
    'statuses'      => TimeCredit::statuses(),
    'period_states' => TimeCredit::periodStates(),
    'levels'        => TimeCredit::levels(),
    'costs'         => $costs,
    'rates'         => $selected === null ? [] : TimeCreditRates::listing((int) $selected['id']),
    'units'         => TimeCredit::units(),
    'roundings'     => TimeCredit::roundings(),
    'defaults'      => TimeCredit::defaults(),
]);
Html::footer();
