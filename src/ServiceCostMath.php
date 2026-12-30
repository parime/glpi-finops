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

/**
 * Partage du coût d'un service métier (issue #16), sans base ni session. Une seule règle : chaque coût est
 * compté une fois, et ce que partagent plusieurs éléments ou applications est divisé en parts égales.
 *
 * Une clé d'élément est « type:identifiant ». Un poids est la part d'un élément qui revient à une
 * application, de 0 à 1 ; la somme des poids d'un élément ne dépasse jamais 1.
 */
final class ServiceCostMath
{
    /**
     * Élément lié à des applications : une part égale à chacune.
     *
     * @param array<string, list<int>> $applications Par élément.
     * @return array<string, array<int, float>>
     */
    public static function equal(array $applications): array
    {
        return array_map(static function (array $ids): array {
            $ids = array_values(array_unique($ids));

            return array_fill_keys($ids, 1.0 / max(1, count($ids)));
        }, $applications);
    }

    /**
     * Contrat ou licence : une part égale à chaque élément qui le porte, qui revient aux applications de
     * cet élément. La part d'un élément hors de toute application n'est attribuée à personne.
     *
     * @param array<int, list<string>> $bearers Éléments par contrat ou licence.
     * @param array<string, array<int, float>> $weights Poids déjà connus des éléments.
     * @return array<int, array<int, float>> Par contrat ou licence ; absent sans aucune application.
     */
    public static function spread(array $bearers, array $weights): array
    {
        $out = [];
        foreach ($bearers as $id => $keys) {
            $keys = array_unique($keys);
            foreach ($keys as $key) {
                foreach ($weights[$key] ?? [] as $application => $weight) {
                    $out[$id][$application] = ($out[$id][$application] ?? 0.0) + $weight / count($keys);
                }
            }
        }

        return $out;
    }

    /**
     * Mois d'une période, le plus récent d'abord.
     *
     * @return list<string>
     */
    public static function months(string $from, string $to): array
    {
        $months = [];
        $month = new \DateTimeImmutable($to . '-01');
        while ($month->format('Y-m') >= $from) {
            $months[] = $month->format('Y-m');
            $month = $month->modify('-1 month');
        }

        return $months;
    }

    /**
     * Une table par monnaie, mois en lignes et natures en colonnes. Les mois sans coût restent à zéro.
     *
     * @param array<string, array<string, array<string, float>>> $sums Monnaie => mois => nature => montant.
     * @param list<string> $months
     * @param list<string> $natures
     * @return list<array{currency: string, natures: list<string>, rows: list<array{month: string,
     *     values: array<string, float>, total: float}>, totals: array<string, float>, total: float}>
     */
    public static function tables(array $sums, array $months, array $natures): array
    {
        ksort($sums);
        $tables = [];
        foreach ($sums as $currency => $byMonth) {
            $rows = [];
            $totals = array_fill_keys($natures, 0.0);
            foreach ($months as $month) {
                $values = [];
                foreach ($natures as $nature) {
                    $values[$nature] = $byMonth[$month][$nature] ?? 0.0;
                    $totals[$nature] += $values[$nature];
                }
                $rows[] = ['month' => $month, 'values' => $values, 'total' => array_sum($values)];
            }
            $tables[] = [
                'currency' => (string) $currency, 'natures' => $natures, 'rows' => $rows,
                'totals'   => $totals, 'total' => array_sum($totals),
            ];
        }

        return $tables;
    }
}
