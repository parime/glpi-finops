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

use DbUtils;
use GlpiPlugin\Finops\Install\TimeCreditTables;
use NotificationEvent;
use Ticket;
use Ticket_Contract;
use TicketTask;

/**
 * Décompte des forfaits de temps (issue #138). Le temps consommé est lu, jamais recopié : durée
 * (actiontime) des tâches des tickets liés au contrat du forfait (liaison native contrat - ticket),
 * datées dans la période, tickets non supprimés, hors tâches marquées « non décomptées », chaque
 * tâche arrondie selon la règle du forfait. La vérification (tâche automatique ou bouton) enregistre
 * chaque niveau atteint une seule fois et déclenche la notification GLPI si le forfait la demande.
 */
final class TimeCreditMonitor
{
    public const CRON_NAME = 'timecreditalerts';

    public const EVENT_WARNING = 'timecredit_warning';
    public const EVENT_EXHAUSTED = 'timecredit_exhausted';
    public const EVENTS = [self::EVENT_WARNING, self::EVENT_EXHAUSTED];

    /** Profondeur maximale du report de reliquat (forfaits précédents du même contrat). */
    private const MAX_CARRY_DEPTH = 24;

    public static function eventName(string $event): string
    {
        return match ($event) {
            self::EVENT_WARNING   => __('Time credit warning threshold reached', 'finops'),
            self::EVENT_EXHAUSTED => __('Time credit used up', 'finops'),
            default               => $event,
        };
    }

    /**
     * Tâches décomptées d'un forfait : une ligne par tâche datée dans la période, avec sa durée
     * réelle et sa durée décomptée (arrondie, ou 0 si la tâche est marquée « non décomptée »).
     * $ticketId restreint à un ou plusieurs tickets, $until aux tâches datées de ce jour au plus tard.
     *
     * @param array<string, mixed> $credit Ligne de la table des forfaits.
     * @param int|list<int> $ticketId
     * @return list<array{id: int, tickets_id: int, ticket: string, date: string, users_id_tech: int,
     *     taskcategories_id: int, seconds: int, counted: int, excluded: bool, reason: string}>
     */
    public static function tasks(array $credit, int|array $ticketId = 0, ?string $until = null): array
    {
        global $DB;

        if ($ticketId === []) {
            return [];
        }
        $tasks = TicketTask::getTable();
        $tickets = Ticket::getTable();
        $links = Ticket_Contract::getTable();
        $last = (string) $credit['end_date'];
        $last = $until === null ? $last : min($last, $until);
        $where = [
            "$links.contracts_id" => (int) $credit['contracts_id'],
            "$tickets.is_deleted" => 0,
            ["$tasks.actiontime" => ['>', 0]],
            ["$tasks.date" => ['>=', $credit['begin_date'] . ' 00:00:00']],
            ["$tasks.date" => ['<=', $last . ' 23:59:59']],
        ];
        if ($ticketId !== 0) {
            $where["$tasks.tickets_id"] = $ticketId;
        }
        $iterator = $DB->request([
            'SELECT'     => [
                "$tasks.id", "$tasks.tickets_id", "$tasks.date", "$tasks.actiontime", "$tasks.users_id_tech",
                "$tasks.taskcategories_id", "$tickets.name AS ticket",
                TimeCreditTables::EXCLUSIONS . '.id AS exclusion', TimeCreditTables::EXCLUSIONS . '.reason',
            ],
            'FROM'       => $tasks,
            'INNER JOIN' => [
                $links   => ['ON' => [$links => 'tickets_id', $tasks => 'tickets_id']],
                $tickets => ['ON' => [$tickets => 'id', $tasks => 'tickets_id']],
            ],
            'LEFT JOIN'  => [
                TimeCreditTables::EXCLUSIONS => ['ON' => [
                    TimeCreditTables::EXCLUSIONS => 'tickettasks_id',
                    $tasks                       => 'id',
                ]],
            ],
            'WHERE'      => $where,
            'ORDER'      => ["$tasks.date", "$tasks.id"],
        ]);
        $rounding = (int) $credit['rounding'];
        $rows = [];
        foreach ($iterator as $row) {
            $excluded = !empty($row['exclusion']);
            $seconds = (int) $row['actiontime'];
            $rows[] = [
                'id'                => (int) $row['id'],
                'tickets_id'        => (int) $row['tickets_id'],
                'ticket'            => (string) ($row['ticket'] ?? ''),
                'date'              => (string) $row['date'],
                'users_id_tech'     => (int) $row['users_id_tech'],
                'taskcategories_id' => (int) $row['taskcategories_id'],
                'seconds'           => $seconds,
                'counted'           => $excluded ? 0 : TimeCreditMath::roundSeconds($seconds, $rounding),
                'excluded'          => $excluded,
                'reason'            => (string) ($row['reason'] ?? ''),
            ];
        }

        return $rows;
    }

    /**
     * Heures décomptées d'un forfait (toutes les tâches, ou celles d'un ticket).
     *
     * @param array<string, mixed> $credit
     */
    public static function consumedHours(array $credit, int $ticketId = 0): float
    {
        $seconds = array_sum(array_column(self::tasks($credit, $ticketId), 'counted'));

        return round($seconds / 3600, 4);
    }

    /**
     * Reliquat reporté du forfait précédent du même contrat (fin avant le début de celui-ci), en
     * heures, si le forfait le demande ; le précédent peut lui-même avoir reçu un report.
     *
     * @param array<string, mixed> $credit
     */
    public static function carriedHours(array $credit, int $depth = 0): float
    {
        global $DB;

        if ((int) $credit['carry_over'] !== 1 || $depth >= self::MAX_CARRY_DEPTH) {
            return 0.0;
        }
        $previous = $DB->request([
            'FROM'  => TimeCreditTables::CREDITS,
            'WHERE' => [
                'contracts_id' => (int) $credit['contracts_id'],
                'is_active'    => 1,
                ['end_date' => ['<', $credit['begin_date']]],
                ['NOT' => ['id' => (int) ($credit['id'] ?? 0)]],
            ],
            'ORDER' => ['end_date DESC', 'id DESC'],
            'LIMIT' => 1,
        ])->current();
        if ($previous === null) {
            return 0.0;
        }
        $available = self::quantityHours($previous) + self::carriedHours($previous, $depth + 1);

        return max(0.0, round($available - self::consumedHours($previous), 4));
    }

    /**
     * @param array<string, mixed> $credit
     */
    public static function quantityHours(array $credit): float
    {
        return TimeCreditMath::toHours(
            (float) $credit['quantity'],
            (string) $credit['unit'],
            (float) $credit['hours_per_day']
        );
    }

    /**
     * Évaluation d'un forfait : crédit disponible (quantité et report), consommé, solde, part
     * consommée, niveaux atteints, statut, situation de la période et valorisation facultative
     * (TimeCreditRates).
     * Les quantités « *_hours » sont en heures, les autres dans l'unité du forfait.
     *
     * @param array<string, mixed> $credit
     * @return array<string, mixed>
     */
    public static function evaluate(array $credit, ?string $today = null): array
    {
        $today ??= date('Y-m-d');
        $unit = (string) $credit['unit'];
        $perDay = (float) $credit['hours_per_day'];
        $carried = self::carriedHours($credit);
        $available = self::quantityHours($credit) + $carried;
        $tasks = self::tasks($credit);
        $consumed = round(array_sum(array_column($tasks, 'counted')) / 3600, 4);
        $levels = TimeCreditMath::levels(
            $available,
            $consumed,
            (int) $credit['warning_threshold'],
            (int) $credit['critical_threshold']
        );
        $value = TimeCreditRates::value($credit, $tasks, $available);

        return [
            'available_hours' => round($available, 4),
            'consumed_hours'  => $consumed,
            'remaining_hours' => round($available - $consumed, 4),
            'carried'         => TimeCreditMath::fromHours($carried, $unit, $perDay),
            'available'       => TimeCreditMath::fromHours($available, $unit, $perDay),
            'consumed'        => TimeCreditMath::fromHours($consumed, $unit, $perDay),
            'remaining'       => TimeCreditMath::fromHours($available - $consumed, $unit, $perDay),
            'ratio'           => TimeCreditMath::ratio($available, $consumed),
            'levels'          => $levels,
            'status'          => TimeCreditMath::status($levels, $available, $consumed),
            'period_state'    => TimeCreditMath::periodState(
                (string) $credit['begin_date'],
                (string) $credit['end_date'],
                $today
            ),
            'consumed_value'  => $value['total'] ?? null,
            'overrun_value'   => $value['overrun'] ?? null,
            'value_by_rate'   => $value['rates'] ?? [],
            'unrated_hours'   => $value['unrated'] ?? 0.0,
        ];
    }

    /**
     * Vérifie les forfaits actifs ($where en plus : par exemple ceux des entités de la session).
     * Un niveau atteint pour la première fois est enregistré et notifié ; un niveau qui ne l'est
     * plus (quantité augmentée, tâche retirée du décompte) est effacé, pour alerter de nouveau.
     *
     * @param array<mixed> $where
     * @return array{checked: int, alerts: int}
     */
    public static function check(array $where = [], ?string $today = null, bool $notify = true): array
    {
        global $DB;

        $now = $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s');
        $checked = 0;
        $alerts = 0;
        $iterator = $DB->request(['FROM' => TimeCreditTables::CREDITS, 'WHERE' => ['is_active' => 1] + $where]);
        foreach ($iterator as $credit) {
            $checked++;
            $id = (int) $credit['id'];
            $evaluation = self::evaluate($credit, $today);
            $DB->delete(TimeCreditTables::ALERTS, [
                'plugin_finops_timecredits_id' => $id,
            ] + ($evaluation['levels'] === [] ? [] : ['NOT' => ['level' => $evaluation['levels']]]));
            foreach ($evaluation['levels'] as $level) {
                $known = countElementsInTable(TimeCreditTables::ALERTS, [
                    'plugin_finops_timecredits_id' => $id,
                    'level'                        => $level,
                ]);
                if ($known > 0) {
                    continue;
                }
                $DB->insert(TimeCreditTables::ALERTS, [
                    'plugin_finops_timecredits_id' => $id,
                    'entities_id'                  => (int) $credit['entities_id'],
                    'level'                        => $level,
                    'available'                    => $evaluation['available'],
                    'consumed'                     => $evaluation['consumed'],
                    'ratio'                        => $evaluation['ratio'],
                    'date_creation'                => $now,
                ]);
                $alerts++;
                if ($notify && (int) $credit['notify'] === 1) {
                    $item = new TimeCredit();
                    if ($item->getFromDB($id)) {
                        NotificationEvent::raiseEvent(
                            $level === TimeCreditMath::LEVEL_EXHAUSTED ? self::EVENT_EXHAUSTED : self::EVENT_WARNING,
                            $item,
                            ['entities_id' => (int) $credit['entities_id'], 'evaluation' => $evaluation]
                        );
                    }
                }
            }
            $DB->update(TimeCreditTables::CREDITS, [
                'last_status' => $evaluation['status'],
                'last_check'  => $now,
            ], ['id' => $id]);
        }

        return ['checked' => $checked, 'alerts' => $alerts];
    }

    /**
     * Alertes enregistrées pour un forfait, les plus récentes d'abord.
     *
     * @return list<array{level: string, available: float, consumed: float, ratio: int, date: string}>
     */
    public static function history(int $creditId): array
    {
        global $DB;

        $rows = [];
        $iterator = $DB->request([
            'FROM'  => TimeCreditTables::ALERTS,
            'WHERE' => ['plugin_finops_timecredits_id' => $creditId],
            'ORDER' => ['date_creation DESC', 'id DESC'],
        ]);
        foreach ($iterator as $row) {
            $rows[] = [
                'level'     => (string) $row['level'],
                'available' => (float) $row['available'],
                'consumed'  => (float) $row['consumed'],
                'ratio'     => (int) $row['ratio'],
                'date'      => (string) $row['date_creation'],
            ];
        }

        return $rows;
    }

    /**
     * Marque une tâche « non décomptée » (avec un motif) ou la remet dans le décompte. Le droit
     * de modifier les forfaits et la lecture du ticket sont vérifiés par l'appelant.
     */
    public static function setExcluded(int $taskId, bool $excluded, string $reason = ''): bool
    {
        global $DB;

        $task = new TicketTask();
        if (!$task->getFromDB($taskId)) {
            return false;
        }
        if (!$excluded) {
            return (bool) $DB->delete(TimeCreditTables::EXCLUSIONS, ['tickettasks_id' => $taskId]);
        }
        if (countElementsInTable(TimeCreditTables::EXCLUSIONS, ['tickettasks_id' => $taskId]) > 0) {
            return true;
        }

        return (bool) $DB->insert(TimeCreditTables::EXCLUSIONS, [
            'tickettasks_id' => $taskId,
            'tickets_id'     => (int) $task->fields['tickets_id'],
            'users_id'       => (int) \Session::getLoginUserID(),
            'reason'         => mb_substr(trim($reason), 0, 255),
            'date_creation'  => $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s'),
        ]);
    }

    /**
     * Restriction aux forfaits des entités de la session.
     *
     * @return array<mixed>
     */
    public static function sessionWhere(): array
    {
        return (new DbUtils())->getEntitiesRestrictCriteria(TimeCreditTables::CREDITS, '', '', true);
    }
}
