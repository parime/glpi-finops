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
use GlpiPlugin\Finops\Install\AccountingExportTables;
use GlpiPlugin\Finops\Install\NativeCostTables;
use SoftwareLicense;

/**
 * Totaux par mois des contrats et des licences de GLPI (issue #15), à côté des coûts importés. Un mois
 * clos garde les montants de sa clôture ; clos avant l'activation, il n'en a aucun. Une table par
 * monnaie, sans conversion.
 *
 * @phpstan-import-type Item from NativeCost
 */
final class NativeCostMonths
{
    /**
     * Les 12 derniers mois, une table par monnaie. Une colonne que la session ne peut pas lire est null.
     *
     * @param list<Item> $items
     * @return list<array{currency: string, contracts: bool, licenses: bool, rows: list<array{month: string,
     *     closed: bool, imported: float, contracts: float, licenses: float, total: float}>, total: float}>
     */
    public static function tables(array $items, ?string $today = null): array
    {
        $months = NativeCostMath::months($today ?? date('Y-m-d'));
        $closed = self::closed($months);
        $native = self::frozen($months);
        $currency = Config::nativeCurrency();
        foreach (array_filter($items, NativeCost::isCounted(...)) as $item) {
            foreach ($months as $month) {
                if (!isset($closed[$month][$item['entities_id']])) {
                    $native[$currency][$month][$item['itemtype']] =
                        ($native[$currency][$month][$item['itemtype']] ?? 0.0) + self::share($item, $month);
                }
            }
        }
        $imported = CostReport::byMonth($months);
        $currencies = array_keys($native + $imported);
        sort($currencies);
        $types = NativeCost::types();
        $tables = [];
        foreach ($currencies as $code) {
            $rows = [];
            foreach ($months as $month) {
                $row = [
                    'imported'  => $imported[$code][$month] ?? 0.0,
                    'contracts' => round($native[$code][$month][Contract::class] ?? 0.0, 2),
                    'licenses'  => round($native[$code][$month][SoftwareLicense::class] ?? 0.0, 2),
                ];
                $rows[] = $row + [
                    'month' => $month, 'closed' => isset($closed[$month]), 'total' => round(array_sum($row), 2),
                ];
            }
            $tables[] = [
                'currency'  => (string) $code,
                'contracts' => in_array(Contract::class, $types, true),
                'licenses'  => in_array(SoftwareLicense::class, $types, true),
                'rows'      => $rows,
                'total'     => round(array_sum(array_column($rows, 'total')), 2),
            ];
        }

        return $tables;
    }

    /**
     * Part d'un objet dans un mois, toutes ses lignes de coût comprises.
     *
     * @param Item $item
     */
    public static function share(array $item, string $month): float
    {
        return round(array_sum(array_map(
            static fn (array $part): float => NativeCostMath::share($part['cost'], $part, $month),
            $item['parts']
        )), 2);
    }

    /**
     * Garde les totaux d'un mois que l'on clôt, avant sa clôture, quels que soient les droits de l'auteur.
     *
     * @param list<int> $entities
     */
    public static function freeze(array $entities, string $month, string $now): void
    {
        global $DB;

        self::release($entities, $month);
        $totals = [];
        foreach (NativeCost::itemsOfEntities($entities, substr($now, 0, 10)) as $item) {
            if (NativeCost::isCounted($item)) {
                $totals[$item['entities_id']][$item['itemtype']] =
                    ($totals[$item['entities_id']][$item['itemtype']] ?? 0.0) + self::share($item, $month);
            }
        }
        foreach ($totals as $entity => $costs) {
            foreach (array_filter($costs) as $itemtype => $cost) {
                $DB->insert(NativeCostTables::FROZEN, [
                    'entities_id'   => $entity,
                    'usage_month'   => $month,
                    'itemtype'      => $itemtype,
                    'currency'      => Config::nativeCurrency(),
                    'cost'          => round($cost, 2),
                    'date_creation' => $now,
                ]);
            }
        }
    }

    /**
     * @param list<int> $entities
     */
    public static function release(array $entities, string $month): void
    {
        global $DB;

        if ($entities !== []) {
            $DB->delete(NativeCostTables::FROZEN, ['entities_id' => $entities, 'usage_month' => $month]);
        }
    }

    /**
     * @param list<string> $months
     * @return array<string, array<int, true>> Mois => entités closes de la session.
     */
    private static function closed(array $months): array
    {
        global $DB;

        $table = AccountingExportTables::CLOSED_MONTHS;
        $closed = [];
        $iterator = $DB->request([
            'SELECT' => ['entities_id', 'usage_month'],
            'FROM'   => $table,
            'WHERE'  => ['usage_month' => $months] + getEntitiesRestrictCriteria($table),
        ]);
        foreach ($iterator as $row) {
            $closed[(string) $row['usage_month']][(int) $row['entities_id']] = true;
        }

        return $closed;
    }

    /**
     * @param list<string> $months
     * @return array<string, array<string, array<string, float>>> Monnaie => mois => type => montant.
     */
    private static function frozen(array $months): array
    {
        global $DB;

        $types = NativeCost::types();
        if ($types === []) {
            return [];
        }
        $table = NativeCostTables::FROZEN;
        $costs = [];
        $iterator = $DB->request([
            'SELECT'  => ['currency', 'usage_month', 'itemtype', 'SUM' => 'cost AS total'],
            'FROM'    => $table,
            'WHERE'   => ['usage_month' => $months, 'itemtype' => $types] + getEntitiesRestrictCriteria($table),
            'GROUPBY' => ['currency', 'usage_month', 'itemtype'],
        ]);
        foreach ($iterator as $row) {
            $costs[(string) $row['currency']][(string) $row['usage_month']][(string) $row['itemtype']]
                = (float) $row['total'];
        }

        return $costs;
    }
}
