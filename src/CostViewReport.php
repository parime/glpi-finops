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

use DateTimeImmutable;
use Dropdown;
use GlpiPlugin\Finops\Install\CostTables;

/**
 * Calcul d'une vue de coûts (issue #169) : coûts importés d'une période relative, filtrés et regroupés,
 * une somme par devise. Les entités lisibles sont toujours données par l'appelant (CostViewAccess).
 */
final class CostViewReport
{
    public const CURRENT_MONTH = 'current_month';
    public const PREVIOUS_MONTH = 'previous_month';
    public const LAST_12_MONTHS = 'last_12_months';
    public const PERIODS = [self::CURRENT_MONTH, self::PREVIOUS_MONTH, self::LAST_12_MONTHS];

    /** Regroupement => colonne des lignes de coût. */
    public const GROUPINGS = [
        'provider' => 'provider',
        'service'  => 'service',
        'account'  => 'account',
        'resource' => 'resource',
        'entity'   => 'entities_id',
        'month'    => 'usage_month',
    ];

    public const FILTERS = ['provider', 'account', 'service'];

    /** Valeurs proposées au plus dans les listes de filtres. */
    private const MAX_CHOICES = 500;

    /**
     * Mois couverts, du plus ancien au plus récent. Les douze derniers mois comprennent le mois en cours.
     *
     * @return non-empty-list<string>
     */
    public static function months(string $period, string $today): array
    {
        $first = new DateTimeImmutable(substr($today, 0, 7) . '-01');
        if ($period === self::CURRENT_MONTH) {
            return [$first->format('Y-m')];
        }
        if ($period === self::PREVIOUS_MONTH) {
            return [$first->modify('-1 month')->format('Y-m')];
        }
        $months = [];
        for ($i = 11; $i >= 0; $i--) {
            $months[] = $first->modify("-$i month")->format('Y-m');
        }

        return $months;
    }

    /**
     * @param array<string, mixed> $view     Ligne de la table des vues.
     * @param list<int>            $entities Entités lisibles par la personne qui reçoit le résultat.
     * @return array{from: string, to: string, rows: list<array{label: string, currency: string,
     *     amount: float}>, totals: array<string, float>}
     */
    public static function build(array $view, array $entities, ?string $today = null): array
    {
        global $DB;

        $months = self::months((string) $view['period'], $today ?? date('Y-m-d'));
        $report = ['from' => $months[0], 'to' => $months[count($months) - 1], 'rows' => [], 'totals' => []];
        if ($entities === []) {
            return $report;
        }
        $grouping = (string) $view['group_by'];
        $column = self::GROUPINGS[$grouping] ?? 'provider';
        $where = ['entities_id' => $entities, 'usage_month' => $months];
        foreach (self::FILTERS as $filter) {
            if ((string) $view[$filter] !== '') {
                $where[$filter] = (string) $view[$filter];
            }
        }
        $iterator = $DB->request([
            'SELECT'  => ['currency', $column, 'SUM' => 'cost AS total'],
            'FROM'    => CostTables::LINES,
            'WHERE'   => $where,
            'GROUPBY' => ['currency', $column],
        ]);
        foreach ($iterator as $row) {
            $currency = (string) $row['currency'];
            $value = (string) $row[$column];
            $report['rows'][] = [
                'label'    => $grouping === 'entity'
                    ? Dropdown::getDropdownName('glpi_entities', (int) $value)
                    : $value,
                'currency' => $currency,
                'amount'   => (float) $row['total'],
            ];
            $report['totals'][$currency] = ($report['totals'][$currency] ?? 0.0) + (float) $row['total'];
        }
        ksort($report['totals']);
        usort($report['rows'], static fn (array $a, array $b): int => $grouping === 'month'
            ? [$a['currency'], $b['label']] <=> [$b['currency'], $a['label']]
            : [$a['currency'], $b['amount'], $a['label']] <=> [$b['currency'], $a['amount'], $b['label']]);

        return $report;
    }

    /**
     * Montant suivi de sa devise, une somme par devise : « 1 200.00 EUR, 30.00 USD ».
     *
     * @param array<string, float> $totals
     */
    public static function totals(array $totals): string
    {
        $parts = [];
        foreach ($totals as $currency => $amount) {
            $parts[] = self::amount($amount) . ' ' . $currency;
        }

        return implode(', ', $parts);
    }

    public static function amount(float $amount): string
    {
        return number_format($amount, 2, '.', ' ');
    }

    /**
     * Fichier CSV du résultat, cellules protégées contre les formules (AccountingCsv).
     *
     * @param array{rows: list<array{label: string, currency: string, amount: float}>} $report
     */
    public static function csv(array $report, string $grouping): string
    {
        return AccountingCsv::build(
            [CostView::groupings()[$grouping] ?? $grouping, __('Cost', 'finops'), __('Currency', 'finops')],
            array_map(
                static fn (array $row): array => [$row['label'], $row['amount'], $row['currency']],
                $report['rows']
            ),
            Config::csvSettings()
        );
    }

    /**
     * Fournisseurs, comptes et services présents dans les entités de la session, pour les filtres.
     *
     * @return array<string, array<string, string>>
     */
    public static function choices(): array
    {
        global $DB;

        $choices = [];
        foreach (self::FILTERS as $column) {
            $choices[$column] = [];
            $iterator = $DB->request([
                'SELECT'   => $column,
                'DISTINCT' => true,
                'FROM'     => CostTables::LINES,
                'WHERE'    => getEntitiesRestrictCriteria(CostTables::LINES) + [['NOT' => [$column => '']]],
                'ORDER'    => $column,
                'LIMIT'    => self::MAX_CHOICES,
            ]);
            foreach ($iterator as $row) {
                $choices[$column][(string) $row[$column]] = (string) $row[$column];
            }
        }

        return $choices;
    }
}
