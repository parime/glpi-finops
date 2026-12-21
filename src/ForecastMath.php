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
 * Prévisions et tendances des coûts (issue #17) : calculs purs, sans base de données ni session,
 * toujours sur une seule devise.
 *
 * - Fin du mois en cours : coût déjà consommé + moyenne quotidienne des jours écoulés x jours
 *   restants. Intervalle : +/- 1,96 x écart type des coûts quotidiens x racine des jours restants
 *   (environ 95 % si les jours se ressemblent), jamais sous le coût déjà consommé.
 * - Mois suivants : droite des moindres carrés sur les totaux des derniers mois complets (au moins
 *   MIN_MONTHS, au plus HISTORY_MONTHS ; un mois sans coût compte 0), prolongée. Intervalle de
 *   prévision classique : +/- 1,96 x erreur type de la prévision (écart des mois à la droite,
 *   élargi quand on s'éloigne des mois connus). Jamais de coût négatif.
 * - Tendance d'un fournisseur ou d'un service : pente de la même droite sur les TREND_MONTHS
 *   derniers mois complets, en % du coût mensuel moyen ; stable sous STABLE_PERCENT.
 */
final class ForecastMath
{
    public const HISTORY_MONTHS = 12;
    public const MIN_MONTHS = 3;
    public const HORIZON = 3;
    public const TREND_MONTHS = 6;
    public const STABLE_PERCENT = 5.0;
    /** Quantile de la loi normale pour un intervalle d'environ 95 %. */
    public const Z = 1.96;

    public const UP = 'up';
    public const DOWN = 'down';
    public const STABLE = 'stable';

    public static function daysInMonth(string $month): int
    {
        return (int) gmdate('t', (int) strtotime($month . '-01 00:00:00 UTC'));
    }

    /**
     * Mois « AAAA-MM » décalé de $offset mois.
     */
    public static function addMonths(string $month, int $offset): string
    {
        [$year, $number] = array_map('intval', explode('-', $month));
        $index = $year * 12 + ($number - 1) + $offset;

        return sprintf('%04d-%02d', intdiv($index, 12), $index % 12 + 1);
    }

    /**
     * Mois de $from à $to inclus, chacun avec son total ($monthly) ou 0.
     *
     * @param array<string, float> $monthly
     * @return array<string, float>
     */
    public static function fillMonths(array $monthly, string $from, string $to): array
    {
        $filled = [];
        for ($month = $from; $month <= $to; $month = self::addMonths($month, 1)) {
            $filled[$month] = (float) ($monthly[$month] ?? 0.0);
        }

        return $filled;
    }

    /**
     * Projection de fin de mois à partir des coûts quotidiens du mois (du 1er au dernier jour
     * connu ; un jour sans coût compte 0).
     *
     * @param array<string, float> $daily Coût par jour (AAAA-MM-JJ) du mois.
     * @return array{consumed: float, days: int, days_in_month: int, projected: float, low: float,
     *     high: float, complete: bool}|null
     */
    public static function monthEnd(array $daily, string $month): ?array
    {
        $daysInMonth = self::daysInMonth($month);
        $values = [];
        $last = 0;
        foreach ($daily as $date => $amount) {
            if (str_starts_with((string) $date, $month . '-')) {
                $day = (int) substr((string) $date, 8, 2);
                $values[$day] = ($values[$day] ?? 0.0) + (float) $amount;
                $last = max($last, $day);
            }
        }
        if ($last === 0) {
            return null;
        }
        $series = [];
        for ($day = 1; $day <= $last; $day++) {
            $series[] = $values[$day] ?? 0.0;
        }
        $consumed = array_sum($series);
        $remaining = $daysInMonth - $last;
        $mean = $consumed / $last;
        $projected = $consumed + $mean * $remaining;
        $margin = self::Z * self::deviation($series) * sqrt($remaining);

        return [
            'consumed'      => round($consumed, 2),
            'days'          => $last,
            'days_in_month' => $daysInMonth,
            'projected'     => round($projected, 2),
            'low'           => round(max($consumed, $projected - $margin), 2),
            'high'          => round($projected + $margin, 2),
            'complete'      => $remaining === 0,
        ];
    }

    /**
     * Droite des moindres carrés y = a + b x sur x = 0, 1, 2...
     *
     * @param list<float> $values
     * @return array{intercept: float, slope: float, residual: float, count: int, mean_x: float,
     *     sxx: float}|null Moins de MIN_MONTHS valeurs : null.
     */
    public static function regression(array $values): ?array
    {
        $count = count($values);
        if ($count < self::MIN_MONTHS) {
            return null;
        }
        $meanX = ($count - 1) / 2;
        $meanY = array_sum($values) / $count;
        $sxx = 0.0;
        $sxy = 0.0;
        foreach ($values as $x => $y) {
            $sxx += ($x - $meanX) ** 2;
            $sxy += ($x - $meanX) * ($y - $meanY);
        }
        $slope = $sxy / $sxx;
        $intercept = $meanY - $slope * $meanX;
        $sse = 0.0;
        foreach ($values as $x => $y) {
            $sse += ($y - ($intercept + $slope * $x)) ** 2;
        }

        return [
            'intercept' => $intercept,
            'slope'     => $slope,
            // Écart type des mois autour de la droite (n - 2 degrés de liberté).
            'residual'  => sqrt($sse / ($count - 2)),
            'count'     => $count,
            'mean_x'    => $meanX,
            'sxx'       => $sxx,
        ];
    }

    /**
     * Prévision des $horizon mois qui suivent le mois $first, d'après les totaux des mois complets
     * $monthly (consécutifs, le dernier étant le mois qui précède $first moins $skip mois).
     *
     * @param array<string, float> $monthly Mois complets consécutifs => total.
     * @param int                  $skip    Mois entre le dernier mois complet et le premier mois
     *                                      prévu (1 si le mois en cours est projeté à part).
     * @return list<array{month: string, value: float, low: float, high: float}>
     */
    public static function forecast(array $monthly, int $horizon = self::HORIZON, int $skip = 0): array
    {
        $months = array_keys($monthly);
        $fit = self::regression(array_values(array_map('floatval', $monthly)));
        if ($fit === null) {
            return [];
        }
        $last = (string) end($months);
        $rows = [];
        for ($step = 1; $step <= $horizon; $step++) {
            $x = $fit['count'] - 1 + $skip + $step;
            $value = $fit['intercept'] + $fit['slope'] * $x;
            $error = $fit['residual'] * sqrt(1 + 1 / $fit['count'] + ($x - $fit['mean_x']) ** 2 / $fit['sxx']);
            $rows[] = [
                'month' => self::addMonths($last, $skip + $step),
                'value' => round(max(0.0, $value), 2),
                'low'   => round(max(0.0, $value - self::Z * $error), 2),
                'high'  => round(max(0.0, $value + self::Z * $error), 2),
            ];
        }

        return $rows;
    }

    /**
     * Tendance d'une série de totaux mensuels : pente en % du coût mensuel moyen.
     *
     * @param list<float> $values
     * @return array{slope: float, percent: float, direction: string}|null
     */
    public static function trend(array $values): ?array
    {
        $fit = self::regression($values);
        $mean = $values === [] ? 0.0 : array_sum($values) / count($values);
        if ($fit === null || $mean <= 0.0) {
            return null;
        }
        $percent = round($fit['slope'] / $mean * 100, 1);
        $direction = abs($percent) < self::STABLE_PERCENT
            ? self::STABLE
            : ($percent > 0 ? self::UP : self::DOWN);

        return ['slope' => round($fit['slope'], 2), 'percent' => $percent, 'direction' => $direction];
    }

    /**
     * Écart type (population) d'une série.
     *
     * @param list<float> $values
     */
    public static function deviation(array $values): float
    {
        $count = count($values);
        if ($count < 2) {
            return 0.0;
        }
        $mean = array_sum($values) / $count;
        $sum = 0.0;
        foreach ($values as $value) {
            $sum += ($value - $mean) ** 2;
        }

        return sqrt($sum / $count);
    }
}
