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
 * Calculs des cartes FinOps du tableau de bord GLPI (issue #23), sans base de données : mois
 * précédent, devise principale d'un mois, évolution d'un mois sur l'autre et classement des plus
 * gros postes. Les montants ne sont jamais additionnés entre devises.
 */
final class DashboardMath
{
    /** Nombre de postes des cartes « principaux fournisseurs » et « principaux services ». */
    public const TOP = 5;

    /**
     * Mois précédent d'un mois « AAAA-MM » ; '' si le mois n'a pas ce format.
     */
    public static function previousMonth(string $month): string
    {
        if (preg_match('/^(\d{4})-(\d{2})$/', $month, $parts) !== 1) {
            return '';
        }
        $year = (int) $parts[1];
        $number = (int) $parts[2];
        if ($number < 1 || $number > 12) {
            return '';
        }

        return $number === 1 ? sprintf('%04d-12', $year - 1) : sprintf('%04d-%02d', $year, $number - 1);
    }

    /**
     * Devise principale d'un mois : celle du plus gros total (à égalité, la première par ordre
     * alphabétique) ; '' sans montant.
     *
     * @param array<string, float> $totals devise => total du mois
     */
    public static function mainCurrency(array $totals): string
    {
        if ($totals === []) {
            return '';
        }
        $currencies = array_keys($totals);
        usort(
            $currencies,
            static fn (string $a, string $b): int => [-$totals[$a], $a] <=> [-$totals[$b], $b]
        );

        return (string) $currencies[0];
    }

    /**
     * Évolution en pourcentage, arrondie à l'unité ; null sans base de comparaison (mois précédent
     * absent ou nul).
     */
    public static function trend(float $current, ?float $previous): ?int
    {
        if ($previous === null || abs($previous) < 0.005) {
            return null;
        }

        return (int) round(($current - $previous) / abs($previous) * 100);
    }

    /**
     * Les $limit plus gros postes, du plus gros au plus petit (à égalité, par nom), montants
     * arrondis au centime ; un poste sans nom garde la clé ''.
     *
     * @param array<string, float> $amounts nom => montant
     * @return list<array{name: string, amount: float}>
     */
    public static function top(array $amounts, int $limit = self::TOP): array
    {
        $rows = [];
        foreach ($amounts as $name => $amount) {
            $rows[] = ['name' => (string) $name, 'amount' => round($amount, 2)];
        }
        usort(
            $rows,
            static fn (array $a, array $b): int => [-$a['amount'], $a['name']] <=> [-$b['amount'], $b['name']]
        );

        return array_slice($rows, 0, max(0, $limit));
    }
    /**
     * Données du graphique de prévision (issue #17) : les $months derniers mois complets, le mois en
     * cours (coût consommé et projection) puis les mois prévus. Une série vaut 0 là où elle n'a pas
     * de valeur (graphique en barres).
     *
     * @param array<string, mixed> $report Entrée de CostForecast::report().
     * @return array{labels: list<string>, actual: list<float>, forecast: list<float>}
     */
    public static function forecastChart(array $report, int $months): array
    {
        $labels = [];
        $actual = [];
        $forecast = [];
        $history = array_slice((array) $report['history'], -$months, null, true);
        foreach ($history as $month => $amount) {
            $labels[] = (string) $month;
            $actual[] = (float) $amount;
            $forecast[] = 0.0;
        }
        if (is_array($report['month_end'])) {
            $labels[] = (string) $report['last_month'];
            $actual[] = (float) $report['month_end']['consumed'];
            $forecast[] = (float) $report['month_end']['projected'];
        }
        foreach ((array) $report['forecast'] as $row) {
            $labels[] = (string) $row['month'];
            $actual[] = 0.0;
            $forecast[] = (float) $row['value'];
        }

        return ['labels' => $labels, 'actual' => $actual, 'forecast' => $forecast];
    }
}
