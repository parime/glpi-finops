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

/**
 * Calculs de la dépendance aux fournisseurs (issue #14), sans base ni session. Une table par monnaie.
 *
 * @phpstan-type Share array{provider: string, accounts: int, total: float, last: float, share: float|null}
 */
final class DependencyMath
{
    /** Durées proposées, en mois terminés. */
    public const PERIODS = [1, 3, 6, 12];
    public const DEFAULT_PERIOD = 12;

    public static function period(mixed $months): int
    {
        $months = is_numeric($months) ? (int) $months : 0;

        return in_array($months, self::PERIODS, true) ? $months : self::DEFAULT_PERIOD;
    }

    /**
     * Premier et dernier des derniers mois terminés : le mois en cours, incomplet, est écarté.
     *
     * @return array{from: string, to: string}
     */
    public static function bounds(string $today, int $months): array
    {
        $first = new DateTimeImmutable(substr($today, 0, 7) . '-01');

        return [
            'from' => $first->modify('-' . $months . ' months')->format('Y-m'),
            'to'   => $first->modify('-1 month')->format('Y-m'),
        ];
    }

    /**
     * Part de chaque fournisseur dans la dépense, le plus coûteux d'abord. Un fournisseur dont les avoirs
     * dépassent les coûts n'a pas de part et ne fausse pas celle des autres.
     *
     * @param list<array{provider: string, account: string, month: string, currency: string, cost: float}> $rows
     * @return list<array{currency: string, total: float, providers: list<Share>}>
     */
    public static function shares(array $rows, string $lastMonth): array
    {
        $sums = [];
        foreach ($rows as $row) {
            $sum = $sums[$row['currency']][$row['provider']] ?? ['accounts' => [], 'total' => 0.0, 'last' => 0.0];
            $sum['accounts'][$row['account']] = true;
            $sum['total'] += $row['cost'];
            $sum['last'] += $row['month'] === $lastMonth ? $row['cost'] : 0.0;
            $sums[$row['currency']][$row['provider']] = $sum;
        }
        ksort($sums);
        $tables = [];
        foreach ($sums as $currency => $byProvider) {
            $base = array_sum(array_map(static fn (array $sum): float => max(0.0, $sum['total']), $byProvider));
            $providers = [];
            foreach ($byProvider as $provider => $sum) {
                $providers[] = [
                    'provider' => (string) $provider,
                    'accounts' => count($sum['accounts']),
                    'total'    => $sum['total'],
                    'last'     => $sum['last'],
                    'share'    => $sum['total'] > 0 ? 100 * $sum['total'] / $base : null,
                ];
            }
            usort($providers, static fn (array $a, array $b): int => [$b['total'], $a['provider']]
                <=> [$a['total'], $b['provider']]);
            $tables[] = [
                'currency'  => (string) $currency,
                'total'     => array_sum(array_column($providers, 'total')),
                'providers' => $providers,
            ];
        }

        return $tables;
    }

    /**
     * Coût et fournisseurs de chaque processus : somme des coûts de ses éléments, chacun compté une fois
     * par processus. Un fournisseur vient du coût d'un élément ou d'un fournisseur de GLPI relié.
     *
     * @param array<int, array{items: list<array{itemtype: string, items_id: int}>, ...}> $processes
     * @param array<string, list<array{provider: string, month: string, currency: string, cost: float, ...}>> $costs
     *     Coûts par élément « type:identifiant ».
     * @param array<int, list<string>> $providers Fournisseurs de coûts par fournisseur de GLPI.
     * @return array<int, array{costs: array<string, float>, providers: list<string>, assets: int}>
     */
    public static function processes(array $processes, array $costs, array $providers): array
    {
        $out = [];
        foreach ($processes as $id => $process) {
            $sums = [];
            $names = [];
            $assets = 0;
            $keys = [];
            foreach ($process['items'] as $item) {
                $keys[$item['itemtype'] . ':' . $item['items_id']] = $item;
            }
            foreach ($keys as $key => $item) {
                if ($item['itemtype'] === 'Supplier') {
                    $names += array_fill_keys($providers[$item['items_id']] ?? [], true);
                    continue;
                }
                $assets += isset($costs[$key]) ? 1 : 0;
                foreach ($costs[$key] ?? [] as $row) {
                    $sums[$row['currency']] = ($sums[$row['currency']] ?? 0.0) + $row['cost'];
                    $names[$row['provider']] = true;
                }
            }
            ksort($sums);
            ksort($names);
            $out[$id] = [
                'costs' => $sums, 'providers' => array_map('strval', array_keys($names)), 'assets' => $assets,
            ];
        }

        return $out;
    }
}
