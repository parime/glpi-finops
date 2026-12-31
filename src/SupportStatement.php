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

use Glpi\DBAL\QueryExpression;
use Glpi\DBAL\QuerySubQuery;
use GlpiPlugin\Finops\Install\SupportTables;
use GlpiPlugin\Finops\Install\TimeCreditTables;
use Session;
use Ticket;
use Ticket_Contract;
use TicketTask;

/**
 * Relevé mensuel du temps passé par client (issue #166) : une ligne par tâche de ticket du mois, dans
 * l'entité du client, avec son technicien, sa durée, son état de facturation et son montant. Lu dans
 * GLPI avec les droits de l'utilisateur (SupportAccess::tasks()), ou dans les lignes figées si le mois
 * est clos pour cette entité.
 *
 * Une tâche compte en entier dans le mois de sa date. Elle n'est facturée qu'une fois : couverte par
 * un forfait de temps (issue #138) ou déjà figée dans un autre relevé clos, elle est signalée et ne
 * compte pas dans le montant. Les frais forfaitaires du mois (issue #156, SupportFees) s'ajoutent aux
 * montants, sous leur propre total.
 */
final class SupportStatement
{
    /** Lignes affichées au plus ; les totaux et l'export portent sur toutes. */
    public const MAX_LINES = 500;

    /**
     * États d'une tâche : libellé et couleur du badge (_badge.html.twig).
     *
     * @return array<string, array{label: string, kind: string}>
     */
    public static function statuses(): array
    {
        return [
            SupportMath::BILLABLE       => ['label' => __('To bill', 'finops'), 'kind' => 'ok'],
            SupportMath::CREDIT         => ['label' => __('Covered by a time credit', 'finops'), 'kind' => 'info'],
            SupportMath::NOT_BILLABLE   => ['label' => __('Category not billed', 'finops'), 'kind' => 'neutral'],
            SupportMath::EXCLUDED       => [
                'label' => __('Not counted (warranty, goodwill...)', 'finops'), 'kind' => 'neutral',
            ],
            SupportMath::ALREADY_BILLED => [
                'label' => __('Already in a closed statement', 'finops'), 'kind' => 'warning',
            ],
        ];
    }

    /**
     * Client et mois choisis ; par défaut l'entité active, ses sous-entités et le mois précédent.
     *
     * @param array<string, mixed> $input
     * @return array{entity: int, recursive: bool, month: string}
     */
    public static function filters(array $input, int $activeEntity, ?string $today = null): array
    {
        $entity = $input['entity'] ?? $activeEntity;

        return [
            'entity'    => is_scalar($entity) ? max(0, (int) $entity) : $activeEntity,
            'recursive' => !isset($input['recursive']) || !empty($input['recursive']),
            'month'     => AllocationMath::month(
                $input['month'] ?? null,
                SupportMath::shift(substr($today ?? date('Y-m-d'), 0, 7), -1)
            ),
        ];
    }

    /**
     * Relevé : lignes, frais, totaux et une ligne par client ; null si l'entité n'est pas accessible.
     *
     * @return array{level: string, lines: list<array<string, mixed>>, fees: list<array<string, mixed>>,
     *     clients: list<array<string, mixed>>, total: array<string, mixed>, open: list<int>,
     *     closed: list<int>, undated: int}|null
     */
    public static function build(int $entity, bool $recursive, string $month): ?array
    {
        $scope = SupportAccess::scope($entity, $recursive);
        if ($scope === null) {
            return null;
        }
        $level = SupportAccess::level(Ticket::class, 'task');
        if ($level === SupportAccess::NONE) {
            return [
                'level' => $level, 'lines' => [], 'fees' => [], 'clients' => [], 'total' => self::totals([], []),
                'open'  => $scope, 'closed' => [], 'undated' => 0,
            ];
        }
        $closed = self::closed($scope, $month);
        $lines = [];
        $late = [];
        foreach (self::live($scope, $month) as $line) {
            if (!isset($closed[$line['entities_id']])) {
                $lines[] = $line;
            } elseif ($line['status'] !== SupportMath::ALREADY_BILLED) {
                // Tâche ajoutée, datée ou déplacée dans ce mois après la clôture : signalée.
                $late[$line['entities_id']] = ($late[$line['entities_id']] ?? 0) + 1;
            }
        }
        $lines = array_merge($lines, self::frozen($closed, $level));
        $names = SupportNames::tree('glpi_entities', $scope);
        // Un relevé clos garde le nom que le client avait à la clôture.
        foreach ($closed as $id => $kept) {
            $names[$id] = $kept['entity'] !== '' ? $kept['entity'] : $names[$id];
        }
        foreach ($lines as &$line) {
            $line['entity'] = $names[$line['entities_id']];
        }
        unset($line);
        usort($lines, static fn (array $a, array $b): int => [
            mb_strtolower($a['entity']), $a['entities_id'], $a['date'], $a['id'],
        ] <=> [
            mb_strtolower($b['entity']), $b['entities_id'], $b['date'], $b['id'],
        ]);

        $open = array_values(array_diff($scope, array_keys($closed)));
        $fees = SupportFees::rows(
            $open,
            array_map(static fn (array $statement): int => $statement['id'], $closed),
            $month,
            $names,
            $level === SupportAccess::FULL
        );

        return [
            'level'   => $level,
            'lines'   => $lines,
            'fees'    => $fees,
            'clients' => self::clients($lines, $fees, $names, $closed, $late),
            'total'   => self::totals($lines, $fees),
            'open'    => $open,
            'closed'  => array_keys($closed),
            'undated' => self::undated($scope),
        ];
    }

    /**
     * Nom de chaque entité du relevé. Un relevé clos garde son nom, qui passe donc avant le nom actuel.
     *
     * @param array<string, mixed> $statement Résultat de build().
     * @return array<int, string>
     */
    public static function names(array $statement): array
    {
        return array_column($statement['clients'], 'entity', 'id')
            + SupportNames::tree('glpi_entities', $statement['open']);
    }

    /**
     * Tâches du mois, telles qu'elles sont dans GLPI aujourd'hui.
     *
     * @param list<int> $scope
     * @return list<array<string, mixed>>
     */
    private static function live(array $scope, string $month): array
    {
        global $DB;

        $tasks = TicketTask::getTable();
        $tickets = Ticket::getTable();
        $where = SupportAccess::tasks(Ticket::class) ?? [new QueryExpression('false')];
        $where[] = [$tickets . '.entities_id' => $scope];
        $where[] = SupportCost::between($tasks, 'task', $month . '-01', SupportMath::lastDay($month));
        $join = [$tickets => ['ON' => [$tickets => 'id', $tasks => 'tickets_id']]];
        // Mêmes tâches, pour les requêtes qui les qualifient.
        $selected = new QuerySubQuery([
            'SELECT' => $tasks . '.id', 'FROM' => $tasks, 'INNER JOIN' => $join, 'WHERE' => $where,
        ]);
        $credits = self::covered($selected);
        $billed = self::alreadyBilled($selected);
        $rows = iterator_to_array($DB->request([
            'SELECT'     => [
                $tasks . '.id', $tasks . '.tickets_id', $tasks . '.date', $tasks . '.actiontime',
                $tasks . '.users_id_tech', $tasks . '.taskcategories_id', $tickets . '.name AS ticket',
                $tickets . '.entities_id', TimeCreditTables::EXCLUSIONS . '.id AS exclusion',
            ],
            'FROM'       => $tasks,
            'INNER JOIN' => $join,
            'LEFT JOIN'  => [TimeCreditTables::EXCLUSIONS => ['ON' => [
                TimeCreditTables::EXCLUSIONS => 'tickettasks_id', $tasks => 'id',
            ]]],
            'WHERE'      => $where,
            'ORDER'      => [$tasks . '.date', $tasks . '.id'],
        ]), false);
        $column = static fn (string $key): array => array_values(array_unique(
            array_map('intval', array_column($rows, $key))
        ));
        $technicians = SupportNames::users(array_diff($column('users_id_tech'), [0]));
        $categories = SupportNames::tree('glpi_taskcategories', array_diff($column('taskcategories_id'), [0]));
        $centers = SupportCost::ticketCostCenters($column('tickets_id'));
        $free = SupportRates::freeCategoryTree();
        $rates = SupportRates::byTechnician();
        $default = ['rate' => SupportRates::defaultRate(), 'currency' => Config::defaultCurrency()];
        $lines = [];
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $technician = (int) $row['users_id_tech'];
            $category = (int) $row['taskcategories_id'];
            $seconds = max(0, (int) $row['actiontime']);
            $rate = $rates[$technician] ?? $default;
            $status = SupportMath::status(
                isset($billed[$id]),
                !empty($row['exclusion']),
                isset($free[$category]),
                isset($credits[$id])
            );
            $billable = $status === SupportMath::BILLABLE;
            $lines[] = [
                'id'                => $id,
                'tickets_id'        => (int) $row['tickets_id'],
                'ticket'            => (string) ($row['ticket'] ?? ''),
                'entities_id'       => (int) $row['entities_id'],
                'date'              => (string) $row['date'],
                'users_id_tech'     => $technician,
                'technician'        => $technicians[$technician] ?? '',
                'taskcategories_id' => $category,
                'category'          => $categories[$category] ?? '',
                'seconds'           => $seconds,
                'status'            => $status,
                'cost_center'       => $centers[(int) $row['tickets_id']] ?? '',
                'rate'              => $billable ? $rate['rate'] : null,
                'currency'          => $billable && $rate['rate'] !== null ? $rate['currency'] : '',
                'amount'            => $billable ? SupportMath::amount($seconds, $rate['rate']) : null,
                'frozen'            => false,
            ];
        }

        return $lines;
    }

    /**
     * Tâches couvertes par un forfait de temps actif, une seule fois même si plusieurs contrats
     * conviennent (mêmes conditions que TimeCreditMonitor::tasks()).
     *
     * @return array<int, true>
     */
    public static function covered(QuerySubQuery $selected): array
    {
        global $DB;

        $tasks = TicketTask::getTable();
        $links = Ticket_Contract::getTable();
        $credits = TimeCreditTables::CREDITS;
        $rows = $DB->request([
            'SELECT'     => [$tasks . '.id', $tasks . '.date', $credits . '.begin_date', $credits . '.end_date'],
            'DISTINCT'   => true,
            'FROM'       => $tasks,
            'INNER JOIN' => [
                $links   => ['ON' => [$links => 'tickets_id', $tasks => 'tickets_id']],
                $credits => ['ON' => [
                    $credits => 'contracts_id', $links => 'contracts_id', ['AND' => [$credits . '.is_active' => 1]],
                ]],
            ],
            'WHERE'      => [$tasks . '.id' => $selected],
        ]);
        $covered = [];
        foreach ($rows as $row) {
            $day = substr((string) $row['date'], 0, 10);
            if ($day >= $row['begin_date'] && $day <= $row['end_date']) {
                $covered[(int) $row['id']] = true;
            }
        }

        return $covered;
    }

    /**
     * Tâches déjà figées dans un relevé clos (d'une autre entité ou d'un autre mois si le ticket ou la
     * date a changé depuis).
     *
     * @return array<int, true>
     */
    public static function alreadyBilled(QuerySubQuery $selected): array
    {
        global $DB;

        $rows = $DB->request([
            'SELECT' => 'tickettasks_id',
            'FROM'   => SupportTables::LINES,
            'WHERE'  => [
                'tickettasks_id' => $selected,
                ['NOT' => ['status' => SupportMath::ALREADY_BILLED]],
            ],
        ]);
        $billed = [];
        foreach ($rows as $row) {
            $billed[(int) $row['tickettasks_id']] = true;
        }

        return $billed;
    }

    /**
     * Tâches sans date des tickets du client : dans aucun mois, donc signalées.
     *
     * @param list<int> $scope
     */
    private static function undated(array $scope): int
    {
        global $DB;

        $tasks = TicketTask::getTable();
        $tickets = Ticket::getTable();
        $where = SupportAccess::tasks(Ticket::class) ?? [new QueryExpression('false')];
        $where[] = [$tickets . '.entities_id' => $scope];
        $where[] = [$tasks . '.date' => null];

        return (int) $DB->request([
            'COUNT'      => 'nb',
            'FROM'       => $tasks,
            'INNER JOIN' => [$tickets => ['ON' => [$tickets => 'id', $tasks => 'tickets_id']]],
            'WHERE'      => $where,
        ])->current()['nb'];
    }

    /**
     * Relevés clos des entités pour ce mois.
     *
     * @param list<int> $scope
     * @return array<int, array{id: int, user: string, date: string, entity: string}> Par entité ; entity
     *     est vide pour un mois clos avant la version qui garde aussi les soldes des forfaits (#156).
     */
    private static function closed(array $scope, string $month): array
    {
        global $DB;

        if ($scope === []) {
            return [];
        }
        $closed = [];
        $rows = $DB->request([
            'FROM' => SupportTables::STATEMENTS, 'WHERE' => ['entities_id' => $scope, 'month' => $month],
        ]);
        foreach ($rows as $row) {
            $closed[(int) $row['entities_id']] = [
                'id'     => (int) $row['id'],
                'user'   => (string) getUserName((int) $row['users_id']),
                'date'   => (string) $row['date_creation'],
                'entity' => (string) ($row['entity'] ?? ''),
            ];
        }

        return $closed;
    }

    /**
     * Lignes figées. Elles nomment des techniciens et peuvent venir de tâches privées : un
     * utilisateur qui ne lit pas toutes les tâches ne voit que celles qu'il peut lire dans GLPI ;
     * seul celui qui les lit toutes voit aussi les lignes d'une tâche supprimée depuis.
     *
     * @param array<int, array{id: int, user: string, date: string, entity: string}> $closed
     * @return list<array<string, mixed>>
     */
    private static function frozen(array $closed, string $level): array
    {
        global $DB;

        if ($closed === []) {
            return [];
        }
        $where = ['plugin_finops_supportstatements_id' => array_column($closed, 'id')];
        if ($level !== SupportAccess::FULL) {
            $tasks = TicketTask::getTable();
            $tickets = Ticket::getTable();
            $where['tickettasks_id'] = new QuerySubQuery([
                'SELECT'     => $tasks . '.id',
                'FROM'       => $tasks,
                'INNER JOIN' => [$tickets => ['ON' => [$tickets => 'id', $tasks => 'tickets_id']]],
                'WHERE'      => SupportAccess::tasks(Ticket::class) ?? [new QueryExpression('false')],
            ]);
        }
        $entities = [];
        foreach ($closed as $entity => $statement) {
            $entities[$statement['id']] = $entity;
        }
        $lines = [];
        foreach ($DB->request(['FROM' => SupportTables::LINES, 'WHERE' => $where]) as $row) {
            $lines[] = [
                'id'                => (int) $row['tickettasks_id'],
                'tickets_id'        => (int) $row['tickets_id'],
                'ticket'            => (string) $row['ticket'],
                'entities_id'       => $entities[(int) $row['plugin_finops_supportstatements_id']],
                'date'              => (string) $row['task_date'],
                'users_id_tech'     => (int) $row['users_id_tech'],
                'technician'        => (string) $row['technician'],
                'taskcategories_id' => (int) $row['taskcategories_id'],
                'category'          => (string) $row['category'],
                'seconds'           => (int) $row['seconds'],
                'status'            => (string) $row['status'],
                'cost_center'       => (string) $row['cost_center'],
                'rate'              => $row['hourly_rate'] === null ? null : (float) $row['hourly_rate'],
                'currency'          => (string) $row['currency'],
                'amount'            => $row['amount'] === null ? null : (float) $row['amount'],
                'frozen'            => true,
            ];
        }

        return $lines;
    }

    /**
     * Totaux : heures par état, montants à facturer par devise (jamais additionnés entre elles), frais
     * compris, part des frais, et ce qui manque au montant (tâches sans durée ou sans tarif).
     *
     * @param list<array<string, mixed>> $lines
     * @param list<array<string, mixed>> $fees
     * @return array{tasks: int, hours: array<string, float>, amounts: array<string, float>,
     *     fees: array<string, float>, untimed: int, unrated: int}
     */
    private static function totals(array $lines, array $fees): array
    {
        $seconds = array_fill_keys(SupportMath::STATUSES, 0);
        $feeTotals = SupportFees::totals($fees);
        $amounts = $feeTotals;
        $untimed = 0;
        $unrated = 0;
        foreach ($lines as $line) {
            $seconds[$line['status']] = ($seconds[$line['status']] ?? 0) + $line['seconds'];
            $untimed += $line['seconds'] === 0 ? 1 : 0;
            if ($line['status'] !== SupportMath::BILLABLE) {
                continue;
            }
            $unrated += $line['rate'] === null ? 1 : 0;
            if ($line['amount'] !== null) {
                $amounts[$line['currency']] = round(($amounts[$line['currency']] ?? 0.0) + $line['amount'], 2);
            }
        }
        ksort($amounts);

        return [
            'tasks'   => count($lines),
            'hours'   => array_map(SupportMath::hours(...), $seconds),
            'amounts' => $amounts,
            'fees'    => $feeTotals,
            'untimed' => $untimed,
            'unrated' => $unrated,
        ];
    }

    /**
     * Une ligne par client qui a des tâches ou des frais ce mois, ou un relevé clos.
     *
     * @param list<array<string, mixed>> $lines
     * @param list<array<string, mixed>> $fees
     * @param array<int, string> $names
     * @param array<int, array{id: int, user: string, date: string, entity: string}> $closed
     * @param array<int, int> $late
     * @return list<array<string, mixed>>
     */
    private static function clients(array $lines, array $fees, array $names, array $closed, array $late): array
    {
        $byEntity = array_fill_keys(array_keys($closed), []);
        foreach ($lines as $line) {
            $byEntity[$line['entities_id']][] = $line;
        }
        $feesByEntity = [];
        foreach ($fees as $fee) {
            $feesByEntity[$fee['entities_id']][] = $fee;
            $byEntity[$fee['entities_id']] ??= [];
        }
        $clients = [];
        foreach ($byEntity as $entity => $own) {
            $clients[] = [
                'id'     => $entity,
                'entity' => $names[$entity],
                'closed' => $closed[$entity] ?? null,
                'late'   => $late[$entity] ?? 0,
            ] + self::totals($own, $feesByEntity[$entity] ?? []);
        }
        usort($clients, static fn (array $a, array $b): int => strnatcasecmp($a['entity'], $b['entity']));

        return $clients;
    }

    /**
     * Raison qui empêche de clore ce mois, vide s'il peut l'être : un relevé clos est complet, donc
     * fait par quelqu'un qui lit tous les tickets et toutes les tâches, une fois le mois terminé.
     */
    public static function closeRefusal(string $month, ?string $today = null): string
    {
        if ($month >= substr($today ?? date('Y-m-d'), 0, 7)) {
            return __('This month is not over yet: it can be closed from the first day of the next month.', 'finops');
        }

        return SupportAccess::level(Ticket::class, 'task') === SupportAccess::FULL
            ? ''
            : __('Closing needs the right to see all tickets and private tasks, so that no task is missing.', 'finops');
    }

    /**
     * Clôt le mois pour le client : les lignes de chaque entité encore ouverte et les soldes de ses
     * forfaits sont copiés tels quels, ses frais forfaitaires rattachés au relevé. L'appelant a vérifié le
     * droit UPDATE et closeRefusal().
     *
     * @return int Nombre d'entités closes.
     */
    public static function close(int $entity, bool $recursive, string $month): int
    {
        global $DB;

        $statement = self::build($entity, $recursive, $month);
        if ($statement === null || $statement['open'] === []) {
            return 0;
        }
        $now = (string) ($_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s'));
        $credits = SupportCredits::rows($statement['open'], [], $month);
        $names = SupportNames::tree('glpi_entities', $statement['open']);
        $DB->beginTransaction();
        try {
            $ids = [];
            foreach ($statement['open'] as $open) {
                $DB->insert(SupportTables::STATEMENTS, [
                    'entities_id' => $open, 'month' => $month, 'users_id' => (int) Session::getLoginUserID(),
                    'date_creation' => $now, 'entity' => $names[$open],
                ]);
                $ids[$open] = (int) $DB->insertId();
                SupportCredits::freeze($ids[$open], $credits[$open] ?? []);
            }
            $rows = 0;
            foreach ($statement['lines'] as $line) {
                if ($line['frozen']) {
                    continue;
                }
                $DB->insert(SupportTables::LINES, [
                    'plugin_finops_supportstatements_id' => $ids[$line['entities_id']],
                    'tickettasks_id'    => $line['id'],
                    'tickets_id'        => $line['tickets_id'],
                    'ticket'            => mb_substr($line['ticket'], 0, 255),
                    'task_date'         => $line['date'],
                    'users_id_tech'     => $line['users_id_tech'],
                    'technician'        => mb_substr($line['technician'], 0, 255),
                    'taskcategories_id' => $line['taskcategories_id'],
                    'category'          => $line['category'],
                    'seconds'           => $line['seconds'],
                    'status'            => $line['status'],
                    'cost_center'       => mb_substr($line['cost_center'], 0, 255),
                    'hourly_rate'       => $line['rate'],
                    'currency'          => $line['currency'],
                    'amount'            => $line['amount'],
                ]);
                $rows++;
            }
            SupportFees::freeze($statement['fees'], $ids);
            AccountingExport::record(AccountingExport::ACTION_SUPPORT_CLOSE, $entity, $recursive, $month, $rows);
            $DB->commit();
        } catch (\Throwable $error) {
            $DB->rollBack();
            throw $error;
        }

        return count($ids);
    }

    /**
     * Rouvre le mois pour le client : les lignes figées sont supprimées, le relevé se lit de nouveau
     * dans GLPI. L'appelant a vérifié le droit PURGE.
     *
     * @return int Nombre d'entités rouvertes.
     */
    public static function reopen(int $entity, bool $recursive, string $month): int
    {
        global $DB;

        $closed = self::closed(SupportAccess::scope($entity, $recursive) ?? [], $month);
        if ($closed === []) {
            return 0;
        }
        $ids = array_column($closed, 'id');
        foreach ([SupportTables::LINES, SupportTables::CREDITS] as $table) {
            $DB->delete($table, ['plugin_finops_supportstatements_id' => $ids]);
        }
        SupportFees::release($ids);
        $DB->delete(SupportTables::STATEMENTS, ['id' => $ids]);
        AccountingExport::record(
            AccountingExport::ACTION_SUPPORT_REOPEN,
            $entity,
            $recursive,
            $month,
            count($closed)
        );

        return count($closed);
    }

    /**
     * Relevé CSV pour facturer : une ligne par tâche et par frais, puis un total par devise. Durée en minutes et
     * en heures ; cellule vide pour une durée ou un montant inconnu.
     *
     * @param array<string, mixed> $statement Résultat de build().
     */
    public static function csv(array $statement): string
    {
        $statuses = self::statuses();
        $rows = [];
        foreach ($statement['lines'] as $line) {
            $timed = $line['seconds'] > 0;
            $rows[] = [
                $line['entity'], $line['date'], $line['tickets_id'], $line['ticket'], $line['technician'],
                $line['category'], $timed ? (int) round($line['seconds'] / 60) : '',
                $timed ? SupportMath::hours($line['seconds']) : '', $statuses[$line['status']]['label'] ?? '',
                $line['rate'] ?? '', $line['amount'] ?? '', $line['currency'], $line['cost_center'],
            ];
        }
        foreach ($statement['fees'] as $fee) {
            $rows[] = [
                $fee['entity'], $fee['date'], $fee['tickets_id'] ?: '', $fee['ticket'], '', SupportFees::label($fee),
                '', '', __('Flat fee', 'finops'), '', $fee['amount'], $fee['currency'], $fee['cost_center'],
            ];
        }
        foreach ($statement['total']['amounts'] as $currency => $amount) {
            $rows[] = [__('Total', 'finops'), '', '', '', '', '', '', '', '', '', $amount, (string) $currency, ''];
        }

        return AccountingCsv::build([
            __('Entity', 'finops'), __('Date'), __('Ticket ID', 'finops'), _n('Ticket', 'Tickets', 1),
            __('Technician'), __('Task category', 'finops'), __('Duration (minutes)', 'finops'),
            __('Duration (hours)', 'finops'), __('Billing', 'finops'), __('Hourly rate', 'finops'),
            __('Amount', 'finops'), __('Currency', 'finops'), __('Cost center', 'finops'),
        ], $rows, AccountingCsv::DEFAULTS);
    }

    /**
     * Montants à facturer, frais compris, par entité, centre de coût et devise, au format de l'export comptable
     * (AccountingExport::csv()).
     *
     * @param array<string, mixed> $statement Résultat de build().
     * @return list<array{entity_id: int, entity: string, cost_center: string, currency: string,
     *     amount: float, lines: int}>
     */
    public static function accountingRows(array $statement): array
    {
        $rows = [];
        foreach ([...$statement['lines'], ...$statement['fees']] as $line) {
            if ($line['amount'] === null) {
                continue;
            }
            $key = implode("\x1F", [
                $line['entities_id'], AllocationMath::groupKey($line['cost_center']), $line['currency'],
            ]);
            $rows[$key] ??= [
                'entity_id' => $line['entities_id'], 'entity' => $line['entity'],
                'cost_center' => $line['cost_center'], 'currency' => $line['currency'], 'amount' => 0.0, 'lines' => 0,
            ];
            $rows[$key]['amount'] = round($rows[$key]['amount'] + $line['amount'], 2);
            $rows[$key]['lines']++;
        }

        return array_values($rows);
    }

    /**
     * Page du relevé avec son client et son mois.
     *
     * @param array{entity: int, recursive: bool, month: string} $filters
     */
    public static function url(array $filters): string
    {
        return Menu::url(Menu::TAB_SUPPORT_TIME, [
            'entity' => $filters['entity'], 'recursive' => $filters['recursive'] ? 1 : 0, 'month' => $filters['month'],
        ]);
    }

    /**
     * Fichier du relevé détaillé.
     *
     * @param array<string, mixed> $statement Résultat de build().
     * @param array{entity: int, recursive: bool, month: string} $filters
     * @return array{filename: string, charset: string, content: string}
     */
    public static function file(array $statement, array $filters): array
    {
        return [
            'filename' => sprintf('finops-time-%d-%s.csv', $filters['entity'], $filters['month']),
            'charset'  => 'UTF-8',
            'content'  => self::csv($statement),
        ];
    }

    /**
     * Fichier comptable, écrit au journal ; null si le montant serait incomplet (droits partiels ou
     * tâche à facturer sans tarif).
     *
     * @param array<string, mixed> $statement Résultat de build().
     * @param array{entity: int, recursive: bool, month: string} $filters
     * @return array{filename: string, charset: string, content: string}|null
     */
    public static function accountingFile(array $statement, array $filters): ?array
    {
        if ($statement['level'] !== SupportAccess::FULL || $statement['total']['unrated'] > 0) {
            return null;
        }
        $settings = Config::csvSettings();
        $rows = self::accountingRows($statement);
        AccountingExport::record(
            AccountingExport::ACTION_SUPPORT_EXPORT,
            $filters['entity'],
            $filters['recursive'],
            $filters['month'],
            count($rows),
            implode('|', $settings)
        );

        return [
            'filename' => sprintf('finops-time-accounting-%d-%s.csv', $filters['entity'], $filters['month']),
            'charset'  => AccountingCsv::ENCODINGS[$settings['encoding']],
            'content'  => AccountingExport::csv($filters['month'], $rows, $settings),
        ];
    }

    /**
     * Clôture demandée à l'écran, avec le message à afficher.
     *
     * @param array{entity: int, recursive: bool, month: string} $filters
     * @return array{done: bool, message: string}
     */
    public static function requestClose(array $filters): array
    {
        $month = $filters['month'];
        $refusal = self::closeRefusal($month);
        if ($refusal !== '') {
            return ['done' => false, 'message' => $refusal];
        }
        $done = self::close($filters['entity'], $filters['recursive'], $month) > 0;

        return ['done' => $done, 'message' => sprintf($done
            ? __('Month %s closed for this customer.', 'finops')
            : __('Month %s is already closed for this customer.', 'finops'), Display::month($month))];
    }

    /**
     * Réouverture demandée à l'écran, avec le message à afficher.
     *
     * @param array{entity: int, recursive: bool, month: string} $filters
     * @return array{done: bool, message: string}
     */
    public static function requestReopen(array $filters): array
    {
        $done = self::reopen($filters['entity'], $filters['recursive'], $filters['month']) > 0;

        return ['done' => $done, 'message' => sprintf($done
            ? __('Month %s reopened for this customer.', 'finops')
            : __('Month %s is not closed for this customer.', 'finops'), Display::month($filters['month']))];
    }
}
