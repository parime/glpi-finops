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

namespace GlpiPlugin\Finops;

use CommonGLPI;
use DbUtils;
use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Finops\Compat\Base\RecordBase;
use GlpiPlugin\Finops\Install\BudgetTables;
use Session;
use Ticket;

/**
 * Ticket proposé pour un budget en dépassement (issue #9). Le plugin ne crée jamais de ticket de
 * lui-même : l'utilisateur clique sur « Créer un ticket » depuis la fiche du budget ou une ligne de
 * son historique d'alertes, et le ticket est créé prérempli (montants, période, lien vers le budget)
 * dans l'entité du budget, avec lui comme demandeur et le responsable du budget en observateur. Une
 * ligne de cette table relie le budget et le ticket : la fiche du budget liste ses tickets, le ticket
 * reçoit un onglet FinOps. Un ticket encore ouvert pour la même période est réutilisé.
 */
class BudgetTicket extends RecordBase
{
    public const RIGHTNAME = Menu::RIGHTNAME;

    public static function getTypeName($nb = 0)
    {
        return _n('Budget ticket', 'Budget tickets', $nb, 'finops');
    }

    /**
     * @return string
     */
    public static function getIcon()
    {
        return 'ti ti-ticket';
    }

    /**
     * @param bool $full
     *
     * @return string
     */
    public static function getFormURL($full = true)
    {
        return Menu::url(Menu::TAB_BUDGETS, [], (bool) $full);
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canUpdate(): bool
    {
        return false;
    }

    public static function canPurge(): bool
    {
        return false;
    }

    /**
     * L'utilisateur peut-il proposer un ticket : droit de créer des tickets dans GLPI.
     */
    public static function canPropose(): bool
    {
        return (bool) Session::haveRight(Ticket::$rightname, CREATE);
    }

    /**
     * Crée le ticket proposé pour un budget, à la demande de l'utilisateur. Sans alerte, le niveau et
     * les montants viennent de l'évaluation de la période en cours (refusé si le budget est dans les
     * clous) ; avec une alerte de l'historique, de cette alerte.
     *
     * @return array{id: int, created: bool, error: string} id du ticket (0 si refusé), créé ou
     *     ticket ouvert déjà relié pour la même période, message d'erreur
     */
    public static function propose(CostBudget $budget, int $alertId = 0, ?string $today = null): array
    {
        global $CFG_GLPI;

        $refused = static fn (string $error): array => ['id' => 0, 'created' => false, 'error' => $error];
        if ($budget->isNewItem() || !$budget->can($budget->getID(), READ) || !self::canPropose()) {
            return $refused(__('You are not allowed to create a ticket for this budget.', 'finops'));
        }
        $fields = $budget->fields;
        $evaluation = BudgetMonitor::evaluate($fields, $today);
        if ($alertId > 0) {
            $alert = new BudgetAlert();
            if (
                !$alert->getFromDB($alertId)
                || (int) $alert->fields['plugin_finops_costbudgets_id'] !== $budget->getID()
            ) {
                return $refused(__('This alert does not belong to the budget.', 'finops'));
            }
            $figures = [
                'level'      => (string) $alert->fields['level'],
                'period_key' => (string) $alert->fields['period_key'],
                'amount'     => (float) $alert->fields['amount'],
                'consumed'   => (float) $alert->fields['consumed'],
                'projected'  => (float) $alert->fields['projected'],
                'ratio'      => (int) $alert->fields['ratio'],
                'currency'   => (string) $alert->fields['currency'],
            ];
        } else {
            $level = BudgetMath::ticketLevel((string) $evaluation['status']);
            if ($level === null) {
                return $refused(__('The budget is not exceeded nor at risk: no ticket to propose.', 'finops'));
            }
            $figures = [
                'level'      => $level,
                'period_key' => (string) $evaluation['period_key'],
                'amount'     => (float) $fields['amount'],
                'consumed'   => (float) $evaluation['consumed'],
                'projected'  => (float) ($evaluation['projected'] ?? 0.0),
                'ratio'      => (int) $evaluation['ratio'],
                'currency'   => (string) $fields['currency'],
            ];
        }

        // Un ticket encore ouvert pour ce budget et cette période : pas de doublon.
        foreach (self::forBudget($budget->getID()) as $linked) {
            if ($linked['is_open'] && $linked['period_key'] === $figures['period_key']) {
                return ['id' => $linked['tickets_id'], 'created' => false, 'error' => ''];
            }
        }

        $entity = (int) $fields['entities_id'];
        if (!Session::haveAccessToEntity($entity)) {
            $entity = (int) Session::getActiveEntity();
        }
        $titles = [
            BudgetMath::LEVEL_EXCEEDED   => __('Budget exceeded: %s', 'finops'),
            BudgetMath::LEVEL_WARNING    => __('Budget warning threshold reached: %s', 'finops'),
            BudgetMath::LEVEL_PROJECTION => __('Budget at risk, projection above the budget: %s', 'finops'),
        ];
        $present = CostBudget::present($fields, $today);
        $title = $titles[$figures['level']] ?? $titles[BudgetMath::LEVEL_EXCEEDED];
        $input = [
            'name'        => sprintf($title, $fields['name']),
            'content'     => TemplateRenderer::getInstance()->render('@finops/ticket_budget.html.twig', [
                'budget'  => $present,
                'figures' => $figures,
                'level'   => CostBudget::levels()[$figures['level']] ?? $figures['level'],
                'url'     => (string) $CFG_GLPI['url_base']
                    . Menu::url(Menu::TAB_BUDGETS, ['id' => $budget->getID()], false),
            ]),
            'type'        => Ticket::DEMAND_TYPE,
            'entities_id' => $entity,
            '_users_id_requester' => (int) Session::getLoginUserID(),
        ];
        $owner = (int) $fields['users_id'];
        if ($owner > 0 && $owner !== (int) Session::getLoginUserID()) {
            $input['_users_id_observer'] = $owner;
        }
        $ticketsId = (int) (new Ticket())->add($input);
        if ($ticketsId <= 0) {
            return $refused(__('The ticket could not be created.', 'finops'));
        }
        (new self())->add([
            'plugin_finops_costbudgets_id'  => $budget->getID(),
            'plugin_finops_budgetalerts_id' => $alertId,
            'tickets_id'                    => $ticketsId,
            'entities_id'                   => (int) $fields['entities_id'],
            'period_key'                    => $figures['period_key'],
            'level'                         => $figures['level'],
            'users_id'                      => (int) Session::getLoginUserID(),
        ]);

        return ['id' => $ticketsId, 'created' => true, 'error' => ''];
    }

    public function prepareInputForAdd($input)
    {
        $input['date_creation'] = $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s');

        return $input;
    }

    /**
     * Tickets reliés à un budget, les plus récents d'abord ; un ticket supprimé de GLPI est ignoré.
     *
     * @return list<array{id: int, tickets_id: int, alerts_id: int, period_key: string, level: string,
     *     date: string, name: string, status: string, is_open: bool, url: string}>
     */
    public static function forBudget(int $budgetId): array
    {
        global $DB;

        $rows = [];
        $iterator = $DB->request([
            'FROM'  => BudgetTables::TICKETS,
            'WHERE' => ['plugin_finops_costbudgets_id' => $budgetId],
            'ORDER' => ['date_creation DESC', 'id DESC'],
        ]);
        foreach ($iterator as $row) {
            $ticket = new Ticket();
            if (!$ticket->getFromDB((int) $row['tickets_id'])) {
                continue;
            }
            $status = (int) $ticket->fields['status'];
            $rows[] = [
                'id'         => (int) $row['id'],
                'tickets_id' => (int) $row['tickets_id'],
                'alerts_id'  => (int) $row['plugin_finops_budgetalerts_id'],
                'period_key' => (string) $row['period_key'],
                'level'      => (string) $row['level'],
                'date'       => (string) $row['date_creation'],
                'name'       => (string) $ticket->fields['name'],
                'status'     => (string) Ticket::getStatus($status),
                'is_open'    => empty($ticket->fields['is_deleted']) && !in_array(
                    $status,
                    array_merge(Ticket::getSolvedStatusArray(), Ticket::getClosedStatusArray()),
                    true
                ),
                'url'        => $ticket->canViewItem() ? Ticket::getFormURLWithID((int) $row['tickets_id']) : '',
            ];
        }

        return $rows;
    }

    /**
     * Nombre de tickets ouverts reliés à un budget (liste des budgets).
     */
    public static function openCount(int $budgetId): int
    {
        return count(array_filter(self::forBudget($budgetId), static fn (array $r): bool => $r['is_open']));
    }

    /**
     * Budgets reliés à un ticket, dans les entités de la session.
     *
     * @return list<array<string, mixed>>
     */
    public static function forTicket(int $ticketsId): array
    {
        global $DB;

        $rows = [];
        $iterator = $DB->request([
            'SELECT'     => ['b.*'],
            'FROM'       => BudgetTables::TICKETS . ' AS l',
            'INNER JOIN' => [
                BudgetTables::BUDGETS . ' AS b' => ['ON' => ['l' => 'plugin_finops_costbudgets_id', 'b' => 'id']],
            ],
            'WHERE'      => ['l.tickets_id' => $ticketsId]
                + (new DbUtils())->getEntitiesRestrictCriteria('b', '', '', true),
            'ORDER'      => ['b.name', 'b.id'],
        ]);
        $seen = [];
        foreach ($iterator as $row) {
            if (isset($seen[(int) $row['id']])) {
                continue;
            }
            $seen[(int) $row['id']] = true;
            $rows[] = CostBudget::present($row);
        }

        return $rows;
    }

    /**
     * Onglet FinOps d'un ticket relié à au moins un budget.
     */
    public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0)
    {
        if (!$item instanceof Ticket || $item->isNewItem() || !Menu::canView()) {
            return '';
        }
        $count = countElementsInTable(BudgetTables::TICKETS, ['tickets_id' => $item->getID()]);
        if ($count === 0) {
            return '';
        }

        return self::createTabEntry(Menu::getTypeName(), $count, static::class, Menu::getIcon());
    }

    public static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0)
    {
        // ajax/common.tabs.php sert le contenu sans passer par getTabNameForItem() : droit du
        // plugin et droit de lire le ticket vérifiés ici.
        if (!$item instanceof Ticket || !Menu::canView() || !$item->can($item->getID(), READ)) {
            return false;
        }
        TemplateRenderer::getInstance()->display('@finops/budget_ticket_tab.html.twig', [
            'rows'        => self::forTicket($item->getID()),
            'statuses'    => CostBudget::statuses(),
            'budgets_url' => Menu::url(Menu::TAB_BUDGETS),
        ]);

        return true;
    }
}
