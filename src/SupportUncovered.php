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

use Contract;
use DbUtils;
use Glpi\DBAL\QueryExpression;
use Glpi\DBAL\QuerySubQuery;
use GlpiPlugin\Finops\Install\TimeCreditTables;
use Ticket;
use Ticket_Contract;
use TicketTask;

/**
 * Tickets hors contrat (issue #156) : tickets d'un client dont du temps n'est couvert par aucun forfait
 * actif à la date des tâches, avec la raison (aucun contrat lié, ou contrat sans forfait à ces dates) et
 * les forfaits du client qui pourraient convenir. Lecture seule : lier le ticket, créer un forfait ou
 * facturer reste une décision. Droits de GLPI sur les tickets et les tâches (SupportAccess::tasks()).
 *
 * Mêmes règles que le relevé du temps passé. Les tâches dont le sort est déjà décidé (marquées « non
 * décomptées » ou d'une catégorie non facturée) ne comptent pas.
 */
final class SupportUncovered
{
    /** Lignes affichées au plus ; l'export les contient toutes. */
    public const MAX_ROWS = 500;

    public const NO_CONTRACT = 'no_contract';
    public const NO_CREDIT = 'no_credit';

    /**
     * Raisons : libellé et couleur du badge (_badge.html.twig).
     *
     * @return array<string, array{label: string, kind: string}>
     */
    public static function reasons(): array
    {
        return [
            self::NO_CONTRACT => ['label' => __('No contract linked to the ticket', 'finops'), 'kind' => 'warning'],
            self::NO_CREDIT   => [
                'label' => __('Contract without a time credit on these dates', 'finops'), 'kind' => 'info',
            ],
        ];
    }

    /**
     * Client et période choisis ; par défaut l'entité active, ses sous-entités et les deux derniers mois.
     *
     * @param array<string, mixed> $input
     * @return array{entity: int, recursive: bool, from: string, to: string}
     */
    public static function filters(array $input, int $activeEntity, ?string $today = null): array
    {
        $client = SupportStatement::filters($input, $activeEntity, $today);
        $to = AllocationMath::month($input['to'] ?? null, substr($today ?? date('Y-m-d'), 0, 7));
        $from = AllocationMath::month($input['from'] ?? null, SupportMath::shift($to, -1));
        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }

        return [
            'entity' => $client['entity'], 'recursive' => $client['recursive'],
            'from'   => SupportMath::months($from, $to)[0], 'to' => $to,
        ];
    }

    /**
     * Tickets hors contrat, du plus de temps au moins ; null si l'entité n'est pas accessible.
     *
     * @param array{entity: int, recursive: bool, from: string, to: string} $filters
     * @return array{level: string, rows: list<array<string, mixed>>, hours: float, tasks: int}|null
     */
    public static function report(array $filters): ?array
    {
        $scope = SupportAccess::scope($filters['entity'], $filters['recursive']);
        if ($scope === null) {
            return null;
        }
        $tickets = [];
        foreach (self::tasks($scope, $filters['from'], $filters['to']) as $task) {
            $id = (int) $task['tickets_id'];
            $tickets[$id] ??= [
                'id' => $id, 'name' => (string) $task['ticket'], 'entities_id' => (int) $task['entities_id'],
                'seconds' => 0, 'tasks' => 0, 'billed' => 0, 'first' => (string) $task['date'], 'last' => '',
            ];
            $tickets[$id]['seconds'] += (int) $task['actiontime'];
            $tickets[$id]['tasks']++;
            $tickets[$id]['billed'] += $task['billed'] ? 1 : 0;
            $tickets[$id]['last'] = (string) $task['date'];
        }
        $names = SupportNames::tree('glpi_entities', array_values(array_unique(
            array_column($tickets, 'entities_id')
        )));
        $contracts = self::contracts(array_keys($tickets));
        $credits = self::credits($filters['from'], $filters['to']);
        $suggestions = [];
        $rows = [];
        foreach ($tickets as $id => $ticket) {
            $entity = $ticket['entities_id'];
            $suggestions[$entity] ??= self::suggestions($entity, $credits);
            $rows[] = [
                'entity'      => $names[$entity],
                'hours'       => SupportMath::hours($ticket['seconds']),
                'first'       => substr($ticket['first'], 0, 10),
                'last'        => substr($ticket['last'], 0, 10),
                'url'         => Ticket::getFormURLWithID($id),
                'reason'      => isset($contracts[$id]) ? self::NO_CREDIT : self::NO_CONTRACT,
                'contracts'   => $contracts[$id] ?? [],
                'suggestions' => $suggestions[$entity],
            ] + $ticket;
        }
        usort($rows, static fn (array $a, array $b): int => [$b['seconds'], $a['id']] <=> [$a['seconds'], $b['id']]);

        return [
            'level' => SupportAccess::level(Ticket::class, 'task'),
            'rows'  => $rows,
            'hours' => SupportMath::hours((int) array_sum(array_column($rows, 'seconds'))),
            'tasks' => (int) array_sum(array_column($rows, 'tasks')),
        ];
    }

    /**
     * Tâches avec une durée, hors de tout forfait, dans l'ordre des dates.
     *
     * @param list<int> $scope
     * @return iterable<array<string, mixed>>
     */
    private static function tasks(array $scope, string $from, string $to): iterable
    {
        global $DB;

        $tasks = TicketTask::getTable();
        $tickets = Ticket::getTable();
        $where = SupportAccess::tasks(Ticket::class) ?? [new QueryExpression('false')];
        $where[] = [$tickets . '.entities_id' => $scope];
        $where[] = [$tasks . '.actiontime' => ['>', 0]];
        $where[] = SupportCost::between($tasks, 'task', $from . '-01', SupportMath::lastDay($to));
        $join = [$tickets => ['ON' => [$tickets => 'id', $tasks => 'tickets_id']]];
        $selected = new QuerySubQuery([
            'SELECT' => $tasks . '.id', 'FROM' => $tasks, 'INNER JOIN' => $join, 'WHERE' => $where,
        ]);
        $covered = SupportStatement::covered($selected);
        $billed = SupportStatement::alreadyBilled($selected);
        $free = SupportRates::freeCategoryTree();
        $rows = $DB->request([
            'SELECT'     => [
                $tasks . '.id', $tasks . '.tickets_id', $tasks . '.date', $tasks . '.actiontime',
                $tasks . '.taskcategories_id', $tickets . '.name AS ticket', $tickets . '.entities_id',
                TimeCreditTables::EXCLUSIONS . '.id AS exclusion',
            ],
            'FROM'       => $tasks,
            'INNER JOIN' => $join,
            'LEFT JOIN'  => [TimeCreditTables::EXCLUSIONS => ['ON' => [
                TimeCreditTables::EXCLUSIONS => 'tickettasks_id', $tasks => 'id',
            ]]],
            'WHERE'      => $where,
            'ORDER'      => [$tasks . '.date', $tasks . '.id'],
        ]);
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $decided = !empty($row['exclusion']) || isset($free[(int) $row['taskcategories_id']]);
            if (!$decided && !isset($covered[$id])) {
                yield ['billed' => isset($billed[$id])] + $row;
            }
        }
    }

    /**
     * Contrats liés à ces tickets, avec leur nom et leur lien s'ils sont lisibles.
     *
     * @param list<int> $tickets
     * @return array<int, list<array{name: string, url: string}>>
     */
    private static function contracts(array $tickets): array
    {
        global $DB;

        if ($tickets === []) {
            return [];
        }
        $contracts = [];
        $shown = [];
        $links = $DB->request(['FROM' => Ticket_Contract::getTable(), 'WHERE' => ['tickets_id' => $tickets]]);
        foreach ($links as $link) {
            $id = (int) $link['contracts_id'];
            if (!isset($shown[$id])) {
                $contract = new Contract();
                $shown[$id] = $contract->getFromDB($id) ? LinkedItem::present($contract) : false;
            }
            if ($shown[$id] !== false) {
                $contracts[(int) $link['tickets_id']][] = $shown[$id];
            }
        }

        return $contracts;
    }

    /**
     * Forfaits actifs que la session peut lire, dans la période.
     *
     * @return list<array{name: string, url: string, entity: int, recursive: bool}>
     */
    private static function credits(string $from, string $to): array
    {
        global $DB;

        $credits = [];
        $rows = $DB->request([
            'FROM'  => TimeCreditTables::CREDITS,
            'WHERE' => [
                'is_active' => 1,
                ['begin_date' => ['<=', SupportMath::lastDay($to)]],
                ['end_date' => ['>=', $from . '-01']],
            ] + TimeCreditMonitor::sessionWhere(),
            'ORDER' => ['name', 'id'],
        ]);
        foreach ($rows as $row) {
            $credits[] = [
                'name'      => (string) $row['name'],
                'url'       => Menu::url(TimeCredit::PAGE, ['id' => (int) $row['id']]),
                'entity'    => (int) $row['entities_id'],
                'recursive' => (int) $row['is_recursive'] === 1,
            ];
        }

        return $credits;
    }

    /**
     * Forfaits dont le contrat peut être lié aux tickets de cette entité : ceux de l'entité, et ceux d'une
     * entité parente si leur contrat est récursif.
     *
     * @param list<array{name: string, url: string, entity: int, recursive: bool}> $credits
     * @return list<array{name: string, url: string, parent: bool}>
     */
    private static function suggestions(int $entity, array $credits): array
    {
        $parents = array_map('intval', (new DbUtils())->getAncestorsOf('glpi_entities', $entity));
        $found = [];
        foreach ($credits as $credit) {
            $parent = $credit['recursive'] && in_array($credit['entity'], $parents, true);
            if ($credit['entity'] === $entity || $parent) {
                $found[] = ['name' => $credit['name'], 'url' => $credit['url'], 'parent' => $parent];
            }
        }

        return $found;
    }

    /**
     * Export CSV : une ligne par ticket.
     *
     * @param array{level: string, rows: list<array<string, mixed>>, hours: float, tasks: int} $report
     */
    public static function csv(array $report): string
    {
        $reasons = self::reasons();
        $names = static fn (array $items): string => implode(', ', array_column($items, 'name'));
        $rows = [];
        foreach ($report['rows'] as $row) {
            $rows[] = [
                $row['entity'], $row['id'], $row['name'], $row['first'], $row['last'], $row['tasks'], $row['hours'],
                $row['billed'], $reasons[$row['reason']]['label'], $names($row['contracts']),
                $names($row['suggestions']),
            ];
        }

        return AccountingCsv::build([
            __('Entity', 'finops'), __('Ticket ID', 'finops'), _n('Ticket', 'Tickets', 1),
            __('First task', 'finops'), __('Last task', 'finops'), __('Number of tasks', 'finops'),
            __('Duration (hours)', 'finops'), __('Tasks already in a closed statement', 'finops'),
            __('Reason', 'finops'), _n('Contract', 'Contracts', 2), __('Time credits that could apply', 'finops'),
        ], $rows, AccountingCsv::DEFAULTS);
    }
}
