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
use DbUtils;
use GlpiPlugin\Finops\Install\CostTables;

/**
 * Prévisions et tendances des coûts (issue #17), page Gestion > FinOps > Prévisions et cartes du
 * tableau de bord. Coûts des entités de la session seulement, une prévision par devise (jamais
 * d'addition entre devises). Pour chaque devise, le dernier jour connu fixe le mois de référence :
 * projeté s'il n'est pas complet, puis les mois suivants prolongent la droite des mois complets
 * (ForecastMath).
 */
final class CostForecast
{
    /** Fournisseurs et services affichés au plus, par devise (les plus coûteux du dernier mois). */
    public const MAX_TRENDS = 15;

    /**
     * @param string|null $today Jour de référence (AAAA-MM-JJ) : les coûts datés après sont ignorés.
     * @return list<array<string, mixed>> Une entrée par devise, la plus coûteuse du dernier mois d'abord.
     */
    public static function report(?string $today = null): array
    {
        global $DB;

        $day = new DateTimeImmutable($today ?? date('Y-m-d'));
        $toMonth = $day->format('Y-m');
        $fromMonth = ForecastMath::addMonths($toMonth, -(ForecastMath::HISTORY_MONTHS + 1));
        $where = array_merge(self::entityWhere(), [
            ['usage_date' => ['>=', $fromMonth . '-01']],
            ['usage_date' => ['<=', $day->format('Y-m-d')]],
        ]);

        $daily = [];
        $iterator = $DB->request([
            'SELECT'  => ['currency', 'usage_date', 'SUM' => 'cost AS total'],
            'FROM'    => CostTables::LINES,
            'WHERE'   => $where,
            'GROUPBY' => ['currency', 'usage_date'],
        ]);
        foreach ($iterator as $row) {
            $daily[(string) $row['currency']][(string) $row['usage_date']] = (float) $row['total'];
        }
        $parts = ['provider' => [], 'service' => []];
        foreach (array_keys($parts) as $field) {
            $iterator = $DB->request([
                'SELECT'  => ['currency', 'usage_month', $field, 'SUM' => 'cost AS total'],
                'FROM'    => CostTables::LINES,
                'WHERE'   => $where,
                'GROUPBY' => ['currency', 'usage_month', $field],
            ]);
            foreach ($iterator as $row) {
                $parts[$field][(string) $row['currency']][(string) $row[$field]][(string) $row['usage_month']]
                    = (float) $row['total'];
            }
        }

        $reports = [];
        foreach ($daily as $currency => $days) {
            $reports[] = self::currencyReport(
                $currency,
                $days,
                $parts['provider'][$currency] ?? [],
                $parts['service'][$currency] ?? []
            );
        }
        usort(
            $reports,
            static fn (array $a, array $b): int
                => [-$a['last_total'], $a['currency']] <=> [-$b['last_total'], $b['currency']]
        );

        return $reports;
    }

    /**
     * @param array<string, float>                      $daily     jour => coût
     * @param array<string, array<string, float>>       $providers fournisseur => mois => coût
     * @param array<string, array<string, float>>       $services  service => mois => coût
     * @return array<string, mixed>
     */
    public static function currencyReport(string $currency, array $daily, array $providers, array $services): array
    {
        ksort($daily);
        $lastDate = (string) array_key_last($daily);
        $firstMonth = substr((string) array_key_first($daily), 0, 7);
        $lastMonth = substr($lastDate, 0, 7);
        $monthly = [];
        foreach ($daily as $date => $amount) {
            $month = substr((string) $date, 0, 7);
            $monthly[$month] = ($monthly[$month] ?? 0.0) + $amount;
        }
        $monthEnd = ForecastMath::monthEnd($daily, $lastMonth);
        $inProgress = $monthEnd !== null && !$monthEnd['complete'];
        $lastComplete = $inProgress ? ForecastMath::addMonths($lastMonth, -1) : $lastMonth;
        $from = max($firstMonth, ForecastMath::addMonths($lastComplete, -(ForecastMath::HISTORY_MONTHS - 1)));
        $history = $from <= $lastComplete ? ForecastMath::fillMonths($monthly, $from, $lastComplete) : [];
        $trendFrom = max($firstMonth, ForecastMath::addMonths($lastComplete, -(ForecastMath::TREND_MONTHS - 1)));

        return [
            'currency'    => $currency,
            'last_date'   => $lastDate,
            'last_month'  => $lastMonth,
            'last_total'  => round($monthly[$lastMonth] ?? 0.0, 2),
            'month_end'   => $inProgress ? $monthEnd : null,
            'history'     => array_map(static fn (float $value): float => round($value, 2), $history),
            'forecast'    => ForecastMath::forecast($history, ForecastMath::HORIZON, $inProgress ? 1 : 0),
            'trend'       => ForecastMath::trend(array_values($history)),
            'providers'   => self::trends($providers, $trendFrom, $lastComplete, $lastMonth),
            'services'    => self::trends($services, $trendFrom, $lastComplete, $lastMonth),
        ];
    }

    /**
     * Tendance de chaque fournisseur ou service sur les derniers mois complets, les plus coûteux
     * du dernier mois d'abord.
     *
     * @param array<string, array<string, float>> $series nom => mois => coût
     * @return list<array{name: string, last: float, average: float, trend: array{slope: float,
     *     percent: float, direction: string}|null}>
     */
    private static function trends(array $series, string $from, string $to, string $lastMonth): array
    {
        $rows = [];
        foreach ($series as $name => $months) {
            $values = $from <= $to ? array_values(ForecastMath::fillMonths($months, $from, $to)) : [];
            $rows[] = [
                'name'    => (string) $name,
                'last'    => round($months[$lastMonth] ?? 0.0, 2),
                'average' => $values === [] ? 0.0 : round(array_sum($values) / count($values), 2),
                'trend'   => ForecastMath::trend($values),
            ];
        }
        usort($rows, static fn (array $a, array $b): int => [-$a['last'], $a['name']] <=> [-$b['last'], $b['name']]);

        return array_slice($rows, 0, self::MAX_TRENDS);
    }

    /**
     * @return array<int|string, mixed>
     */
    private static function entityWhere(): array
    {
        return (new DbUtils())->getEntitiesRestrictCriteria(CostTables::LINES, '', '', false);
    }
}
