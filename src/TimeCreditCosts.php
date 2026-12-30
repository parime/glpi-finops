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
use Glpi\DBAL\QuerySubQuery;
use GlpiPlugin\Finops\Install\NativeCostTables;
use GlpiPlugin\Finops\Install\TimeCreditTables;
use Ticket;
use Ticket_Contract;
use TicketCost;

/**
 * Coûts de ticket de GLPI (onglet Coûts du ticket) écrits à partir du temps décompté des forfaits (issue
 * #156). Désactivé par défaut (Config, credit_ticket_costs) et jamais automatique : quelqu'un le demande
 * depuis la fiche d'un forfait. Une ligne par ticket, forfait, mois et tarif : durée décomptée, coût
 * horaire, dates de la première et de la dernière tâche, sans budget.
 *
 * Jamais deux fois le même temps :
 * - GLPI ne calcule aucun coût à partir des tâches, mais propose la durée restante à qui saisit un coût :
 *   un ticket qui a déjà un coût avec une durée saisi à la main est laissé tel quel ;
 * - une tâche couverte par deux forfaits n'est écrite que pour le premier. Le calcul porte donc sur tous
 *   les forfaits actifs des tickets, et pas sur le seul forfait demandé ;
 * - la répartition n'ajoute pas ces lignes quand le prix du contrat est déjà dans les coûts (alreadyPaid()).
 *
 * Une ligne écrite ici est reconnue par son repère (TimeCreditTables::COSTS) et par l'empreinte de son
 * contenu. Modifiée à la main, elle devient une saisie humaine : ni changée, ni supprimée. Droits : ceux de
 * GLPI sur les coûts de chaque ticket, vérifiés ligne par ligne.
 *
 * @phpstan-type Line array{tickets_id: int, credit_id: int, contracts_id: int, name: string, month: string,
 *     rate: float, seconds: int, begin: string, end: string}
 * @phpstan-type Written array{id: int, ticketcosts_id: int, tickets_id: int, credit_id: int, key: string,
 *     seconds: int, begin: string, end: string, edited: bool}
 */
final class TimeCreditCosts
{
    /** Verrou de la base : deux clics simultanés n'écrivent pas deux fois. */
    private const LOCK = 'finops_timecredit_costs';

    /** Champs d'un coût comparés à ce que le plugin a écrit. */
    private const FIELDS = [
        'name', 'comment', 'begin_date', 'end_date', 'actiontime', 'cost_time', 'cost_fixed', 'cost_material',
        'budgets_id',
    ];

    public static function isEnabled(): bool
    {
        return Config::load()['credit_ticket_costs'] === '1';
    }

    /**
     * Raison qui empêche d'écrire les coûts de ce forfait, vide s'ils peuvent l'être.
     *
     * @param array<string, mixed> $credit Ligne de la table des forfaits.
     */
    public static function refusal(array $credit): string
    {
        if ((string) $credit['currency'] !== Config::defaultCurrency()) {
            return sprintf(
                __('GLPI costs have no currency, read as %1$s: a time credit in %2$s cannot be written.', 'finops'),
                Config::defaultCurrency(),
                (string) $credit['currency']
            );
        }

        return TimeCreditRates::ofTasks($credit, []) === null
            ? __('Give an hourly rate to this time credit first.', 'finops')
            : '';
    }

    /**
     * Ce que l'écriture ferait, sans rien écrire.
     *
     * @param array<string, mixed> $credit Ligne de la table des forfaits.
     * @return array{create: list<Line>, update: list<array{written: Written, line: Line}>,
     *     remove: list<Written>, kept: int, manual: list<int>}
     *     manual : tickets laissés tels quels, qui ont un coût avec une durée saisi ou modifié à la main.
     */
    public static function plan(array $credit): array
    {
        $plan = ['create' => [], 'update' => [], 'remove' => [], 'kept' => 0, 'manual' => []];
        $tickets = array_merge(
            array_column(TimeCreditMonitor::tasks($credit), 'tickets_id'),
            array_column(self::written(['plugin_finops_timecredits_id' => (int) $credit['id']]), 'tickets_id')
        );
        $tickets = array_values(array_unique($tickets));
        if ($tickets === []) {
            return $plan;
        }
        $written = self::written([TimeCreditTables::COSTS . '.tickets_id' => $tickets]);
        $manual = self::manual($tickets, $written);
        $plan['manual'] = array_keys($manual);
        $lines = self::lines($tickets);
        foreach ($written as $row) {
            if (isset($manual[$row['tickets_id']])) {
                continue;
            }
            $line = $lines[$row['key']] ?? null;
            unset($lines[$row['key']]);
            if ($line === null) {
                $plan['remove'][] = $row;
            } elseif (
                [$row['seconds'], $row['begin'], $row['end']] === [$line['seconds'], $line['begin'], $line['end']]
            ) {
                $plan['kept']++;
            } else {
                $plan['update'][] = ['written' => $row, 'line' => $line];
            }
        }
        foreach ($lines as $line) {
            if (!isset($manual[$line['tickets_id']])) {
                $plan['create'][] = $line;
            }
        }

        return $plan;
    }

    /**
     * Écrit, met à jour ou retire les lignes du plugin sur les tickets du forfait. Rejouable : sans
     * changement dans GLPI, une seconde demande n'écrit rien. L'appelant a vérifié le droit UPDATE du plugin
     * sur le forfait.
     *
     * @param array<string, mixed> $credit Ligne de la table des forfaits.
     * @return array{created: int, updated: int, removed: int, denied: int}|null null : désactivé, refusé
     *     (refusal()) ou une autre écriture est en cours.
     */
    public static function apply(array $credit): ?array
    {
        if (!self::isEnabled() || self::refusal($credit) !== '') {
            return null;
        }

        return self::locked(static function () use ($credit): array {
            $done = ['created' => 0, 'updated' => 0, 'removed' => 0, 'denied' => 0];
            $plan = self::plan($credit);
            // D'abord ce qui part : une ligne qui change de forfait libère la place de la nouvelle.
            foreach ($plan['remove'] as $row) {
                $done[self::remove($row) ? 'removed' : 'denied']++;
            }
            foreach ($plan['update'] as ['written' => $row, 'line' => $line]) {
                $done[self::write($line, $row) ? 'updated' : 'denied']++;
            }
            foreach ($plan['create'] as $line) {
                $done[self::write($line, null) ? 'created' : 'denied']++;
            }

            return $done;
        });
    }

    /**
     * Retire les lignes écrites pour ce forfait ; celles changées à la main restent. Possible même quand
     * l'écriture est désactivée.
     *
     * @param array<string, mixed> $credit Ligne de la table des forfaits.
     * @return array{removed: int, denied: int}|null null : une autre écriture est en cours.
     */
    public static function withdraw(array $credit): ?array
    {
        return self::locked(static function () use ($credit): array {
            $done = ['removed' => 0, 'denied' => 0];
            foreach (self::written(['plugin_finops_timecredits_id' => (int) $credit['id']]) as $row) {
                if (!$row['edited']) {
                    $done[self::remove($row) ? 'removed' : 'denied']++;
                }
            }

            return $done;
        });
    }

    /** Lignes de ce forfait encore dans GLPI telles que le plugin les a écrites. */
    public static function count(int $creditId): int
    {
        return count(array_filter(
            self::written(['plugin_finops_timecredits_id' => $creditId]),
            static fn (array $row): bool => !$row['edited']
        ));
    }

    /**
     * Coûts de ticket écrits ici dont le contrat est déjà dans les coûts du plugin (compté, ou facture
     * importée, issue #15) : la répartition ne les ajoute pas une seconde fois.
     */
    public static function alreadyPaid(): QuerySubQuery
    {
        $decisions = [NativeCost::IMPORTED];
        if (in_array(Contract::class, NativeCost::enabledTypes(), true)) {
            $decisions[] = NativeCost::COUNTED;
        }

        return new QuerySubQuery([
            'SELECT'     => TimeCreditTables::COSTS . '.ticketcosts_id',
            'FROM'       => TimeCreditTables::COSTS,
            'INNER JOIN' => [NativeCostTables::DECISIONS => ['ON' => [
                NativeCostTables::DECISIONS => 'items_id',
                TimeCreditTables::COSTS     => 'contracts_id',
                ['AND' => [NativeCostTables::DECISIONS . '.itemtype' => Contract::class]],
            ]]],
            'WHERE'      => [NativeCostTables::DECISIONS . '.decision' => $decisions],
        ]);
    }

    /**
     * @template T of array
     * @param callable(): T $work
     * @return T|null
     */
    private static function locked(callable $work): ?array
    {
        global $DB;

        if (!$DB->getLock(self::LOCK)) {
            return null;
        }
        $DB->beginTransaction();
        try {
            $done = $work();
            $DB->commit();
        } catch (\Throwable $error) {
            $DB->rollBack();
            throw $error;
        } finally {
            $DB->releaseLock(self::LOCK);
        }

        return $done;
    }

    /**
     * Lignes attendues sur ces tickets, pour tous leurs forfaits actifs, par clé.
     *
     * @param list<int> $tickets
     * @return array<string, Line>
     */
    private static function lines(array $tickets): array
    {
        global $DB;

        $credits = TimeCreditTables::CREDITS;
        $rows = $DB->request([
            'FROM'  => $credits,
            'WHERE' => [
                'is_active'    => 1,
                'contracts_id' => new QuerySubQuery([
                    'SELECT' => 'contracts_id', 'FROM' => Ticket_Contract::getTable(),
                    'WHERE'  => ['tickets_id' => $tickets],
                ]),
            ],
            'ORDER' => ['begin_date', 'id'],
        ]);
        $lines = [];
        $seen = [];
        foreach ($rows as $credit) {
            $tasks = TimeCreditMonitor::tasks($credit, $tickets);
            $rates = (string) $credit['currency'] === Config::defaultCurrency()
                ? TimeCreditRates::ofTasks($credit, $tasks)
                : null;
            foreach ($tasks as $index => $task) {
                $first = !isset($seen[$task['id']]);
                $seen[$task['id']] = true;
                $rate = $rates[$index] ?? null;
                if (!$first || $rate === null || $task['counted'] <= 0) {
                    continue;
                }
                $day = substr($task['date'], 0, 10);
                $month = substr($day, 0, 7);
                $key = self::key($task['tickets_id'], (int) $credit['id'], $month, $rate);
                $lines[$key] ??= [
                    'tickets_id' => $task['tickets_id'], 'credit_id' => (int) $credit['id'],
                    'contracts_id' => (int) $credit['contracts_id'], 'name' => (string) $credit['name'],
                    'month' => $month, 'rate' => $rate, 'seconds' => 0, 'begin' => $day, 'end' => $day,
                ];
                $lines[$key]['seconds'] += $task['counted'];
                $lines[$key]['end'] = $day;
            }
        }

        return $lines;
    }

    private static function key(int $ticketId, int $creditId, string $month, float $rate): string
    {
        return sprintf('%d|%d|%s|%.4F', $ticketId, $creditId, $month, $rate);
    }

    /**
     * Lignes écrites par le plugin et encore dans GLPI.
     *
     * @param array<string, mixed> $where
     * @return list<Written>
     */
    private static function written(array $where): array
    {
        global $DB;

        $marks = TimeCreditTables::COSTS;
        $costs = TicketCost::getTable();
        $rows = $DB->request([
            'SELECT'     => [
                $marks . '.id', $marks . '.ticketcosts_id', $marks . '.plugin_finops_timecredits_id',
                $marks . '.month', $marks . '.hourly_rate', $marks . '.fingerprint', $costs . '.tickets_id',
                ...array_map(static fn (string $field): string => $costs . '.' . $field, self::FIELDS),
            ],
            'FROM'       => $marks,
            'INNER JOIN' => [$costs => ['ON' => [$costs => 'id', $marks => 'ticketcosts_id']]],
            'WHERE'      => $where,
            'ORDER'      => [$marks . '.id'],
        ]);
        $written = [];
        foreach ($rows as $row) {
            $ticketId = (int) $row['tickets_id'];
            $creditId = (int) $row['plugin_finops_timecredits_id'];
            $written[] = [
                'id'             => (int) $row['id'],
                'ticketcosts_id' => (int) $row['ticketcosts_id'],
                'tickets_id'     => $ticketId,
                'credit_id'      => $creditId,
                'key'            => self::key(
                    $ticketId,
                    $creditId,
                    (string) $row['month'],
                    (float) $row['hourly_rate']
                ),
                'seconds'        => (int) $row['actiontime'],
                'begin'          => (string) $row['begin_date'],
                'end'            => (string) $row['end_date'],
                'edited'         => self::fingerprint($row) !== (string) $row['fingerprint'],
            ];
        }

        return $written;
    }

    /**
     * @param array<string, mixed> $cost Ligne de la table des coûts de ticket.
     */
    private static function fingerprint(array $cost): string
    {
        return hash('sha256', (string) json_encode(array_map(
            static fn (string $field): string => (string) ($cost[$field] ?? ''),
            self::FIELDS
        )));
    }

    /**
     * Tickets dont le temps est déjà valorisé à la main : un coût avec une durée que le plugin n'a pas
     * écrit, ou une de ses lignes modifiée depuis.
     *
     * @param list<int> $tickets
     * @param list<Written> $written
     * @return array<int, true>
     */
    private static function manual(array $tickets, array $written): array
    {
        global $DB;

        $manual = [];
        foreach ($written as $row) {
            if ($row['edited']) {
                $manual[$row['tickets_id']] = true;
            }
        }
        $known = array_flip(array_column($written, 'ticketcosts_id'));
        $costs = $DB->request([
            'SELECT' => ['id', 'tickets_id'],
            'FROM'   => TicketCost::getTable(),
            'WHERE'  => ['tickets_id' => $tickets, 'actiontime' => ['>', 0]],
        ]);
        foreach ($costs as $cost) {
            if (!isset($known[(int) $cost['id']])) {
                $manual[(int) $cost['tickets_id']] = true;
            }
        }

        return $manual;
    }

    /**
     * Crée ou met à jour un coût par l'objet de GLPI (droits, historique du ticket, coût total du matériel).
     *
     * @param Line $line
     * @param Written|null $row
     */
    private static function write(array $line, ?array $row): bool
    {
        global $DB;

        $input = [
            'tickets_id' => $line['tickets_id'], 'begin_date' => $line['begin'], 'end_date' => $line['end'],
            'actiontime' => $line['seconds'], 'cost_time' => $line['rate'],
        ];
        $cost = new TicketCost();
        $cost->auto_message_on_action = false;
        if (!(new Ticket())->can($line['tickets_id'], READ)) {
            return false;
        }
        if ($row === null) {
            $input += [
                'name'       => mb_substr(sprintf(__('Time credit: %s', 'finops'), $line['name']), 0, 255),
                'comment'    => __(
                    'Written by FinOps from the tasks of a time credit. Once changed by hand, FinOps leaves it as is.',
                    'finops'
                ),
                'cost_fixed' => 0, 'cost_material' => 0, 'budgets_id' => 0,
            ];
            if (!$cost->can(-1, CREATE, $input) || !$cost->add($input)) {
                return false;
            }
        } elseif (
            !$cost->can($row['ticketcosts_id'], UPDATE)
            || !$cost->update(['id' => $row['ticketcosts_id']] + $input)
        ) {
            return false;
        }
        $id = (int) $cost->getID();
        $cost->getFromDB($id);

        return (bool) $DB->updateOrInsert(TimeCreditTables::COSTS, [
            'ticketcosts_id' => $id,
            'contracts_id'   => $line['contracts_id'],
            'fingerprint'    => self::fingerprint($cost->fields),
            'date_mod'       => $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s'),
        ], [
            'tickets_id'                   => $line['tickets_id'],
            'plugin_finops_timecredits_id' => $line['credit_id'],
            'month'                        => $line['month'],
            'hourly_rate'                  => $line['rate'],
        ]);
    }

    /**
     * @param Written $row
     */
    private static function remove(array $row): bool
    {
        global $DB;

        $cost = new TicketCost();
        $cost->auto_message_on_action = false;
        if (
            !(new Ticket())->can($row['tickets_id'], READ)
            || !$cost->can($row['ticketcosts_id'], PURGE)
            || !$cost->delete(['id' => $row['ticketcosts_id']], true)
        ) {
            return false;
        }

        return (bool) $DB->delete(TimeCreditTables::COSTS, ['id' => $row['id']]);
    }
}
