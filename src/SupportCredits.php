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

use GlpiPlugin\Finops\Install\SupportTables;
use GlpiPlugin\Finops\Install\TimeCreditTables;

/**
 * Soldes des forfaits de temps d'un client à la fin d'un mois, dans le relevé du temps passé (issue
 * #156) : lus dans les forfaits tant que le mois est ouvert, copiés à la clôture et relus tels quels
 * ensuite. Un forfait figure dans le relevé de l'entité de son contrat, jamais dans celui d'une
 * sous-entité : son solde montrerait à un client le temps consommé par les autres.
 */
final class SupportCredits
{
    /**
     * Soldes du relevé : lus dans GLPI pour les entités ouvertes, copiés pour les entités closes.
     *
     * @param list<int> $open   Entités dont le mois est ouvert (SupportStatement::build()).
     * @param list<int> $closed Entités dont le mois est clos.
     * @return array<int, list<array<string, mixed>>> Par entité.
     */
    public static function rows(array $open, array $closed, string $month): array
    {
        return self::live($open, $month) + self::frozen($closed, $month);
    }

    /**
     * @param list<int> $entities
     * @return array<int, list<array<string, mixed>>>
     */
    private static function live(array $entities, string $month): array
    {
        global $DB;

        if ($entities === []) {
            return [];
        }
        $first = $month . '-01';
        $last = SupportMath::lastDay($month);
        $rows = [];
        $credits = $DB->request([
            'FROM'  => TimeCreditTables::CREDITS,
            'WHERE' => [
                'entities_id' => $entities,
                'is_active'   => 1,
                ['begin_date' => ['<=', $last]],
                ['end_date' => ['>=', $first]],
            ],
            'ORDER' => ['begin_date', 'id'],
        ]);
        foreach ($credits as $credit) {
            $available = TimeCreditMonitor::quantityHours($credit) + TimeCreditMonitor::carriedHours($credit);
            $consumed = 0;
            $inMonth = 0;
            foreach (TimeCreditMonitor::tasks($credit, 0, $last) as $task) {
                $consumed += $task['counted'];
                $inMonth += $task['date'] >= $first ? $task['counted'] : 0;
            }
            $unit = (string) $credit['unit'];
            $quantity = static fn (float $hours): float => TimeCreditMath::fromHours(
                $hours,
                $unit,
                (float) $credit['hours_per_day']
            );
            $rows[(int) $credit['entities_id']][] = self::present([
                'plugin_finops_timecredits_id' => $credit['id'],
                'available'                    => $quantity($available),
                'month_consumed'               => $quantity($inMonth / 3600),
                'consumed'                     => $quantity($consumed / 3600),
                'remaining'                    => $quantity($available - $consumed / 3600),
            ] + $credit);
        }

        return $rows;
    }

    /**
     * @param list<int> $entities
     * @return array<int, list<array<string, mixed>>>
     */
    private static function frozen(array $entities, string $month): array
    {
        $rows = [];
        if ($entities !== []) {
            $where = [
                SupportTables::STATEMENTS . '.entities_id' => $entities,
                SupportTables::STATEMENTS . '.month'       => $month,
            ];
            foreach (self::read($where, 'id') as $row) {
                $rows[(int) $row['entities_id']][] = self::present($row);
            }
        }

        return $rows;
    }

    /**
     * Mois clos d'un forfait, les plus récents d'abord, pour l'entité du relevé.
     *
     * @return list<array<string, mixed>>
     */
    public static function closedMonths(int $creditId, int $entity): array
    {
        $rows = [];
        $where = [
            SupportTables::CREDITS . '.plugin_finops_timecredits_id' => $creditId,
            SupportTables::STATEMENTS . '.entities_id'               => $entity,
        ];
        foreach (self::read($where, 'month') as $row) {
            $rows[] = ['month' => (string) $row['month']] + self::present($row);
        }

        return array_reverse($rows);
    }

    /**
     * @param array<string, mixed> $where
     * @return iterable<array<string, mixed>>
     */
    private static function read(array $where, string $order): iterable
    {
        global $DB;

        $order = $order === 'month' ? SupportTables::STATEMENTS . '.month' : SupportTables::CREDITS . '.id';

        return $DB->request([
            'SELECT'     => [
                SupportTables::CREDITS . '.*', SupportTables::STATEMENTS . '.entities_id',
                SupportTables::STATEMENTS . '.month',
            ],
            'FROM'       => SupportTables::CREDITS,
            'INNER JOIN' => [SupportTables::STATEMENTS => ['ON' => [
                SupportTables::STATEMENTS => 'id',
                SupportTables::CREDITS    => 'plugin_finops_supportstatements_id',
            ]]],
            'WHERE'      => $where,
            'ORDER'      => [$order],
        ]);
    }

    /**
     * Copie les soldes d'une entité dans son relevé, à la clôture du mois.
     *
     * @param list<array<string, mixed>> $rows Soldes de rows() pour cette entité.
     */
    public static function freeze(int $statementId, array $rows): void
    {
        global $DB;

        foreach ($rows as $row) {
            $DB->insert(SupportTables::CREDITS, [
                'plugin_finops_supportstatements_id' => $statementId,
                'plugin_finops_timecredits_id'       => $row['credit_id'],
                'name'           => $row['name'],
                'begin_date'     => $row['begin_date'],
                'end_date'       => $row['end_date'],
                'unit'           => $row['unit'],
                'available'      => $row['available'],
                'month_consumed' => $row['month_consumed'],
                'consumed'       => $row['consumed'],
                'remaining'      => $row['remaining'],
            ]);
        }
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function present(array $row): array
    {
        return [
            'credit_id'      => (int) $row['plugin_finops_timecredits_id'],
            'name'           => (string) $row['name'],
            'begin_date'     => (string) $row['begin_date'],
            'end_date'       => (string) $row['end_date'],
            'unit'           => (string) $row['unit'],
            'unit_suffix'    => TimeCredit::unitSuffixes()[(string) $row['unit']] ?? '',
            'available'      => (float) $row['available'],
            'month_consumed' => (float) $row['month_consumed'],
            'consumed'       => (float) $row['consumed'],
            'remaining'      => (float) $row['remaining'],
        ];
    }
}
