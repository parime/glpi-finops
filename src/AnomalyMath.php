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
 * Anomalies de coût (issue #18) : calculs purs, sans base de données ni session.
 *
 * Méthode simple et explicable, appliquée à chaque série quotidienne (une entité, un fournisseur,
 * un service, une devise : jamais d'addition entre devises) :
 * - référence du jour = médiane des coûts des jours précédents, sur la fenêtre réglable (un jour sans
 *   ligne de coût compte 0, à partir du premier jour connu de la série) ;
 * - écart habituel = écart absolu médian (MAD) de ces jours multiplié par 1,4826 (équivalent d'un
 *   écart type pour des coûts réguliers), jamais moins de 10 % de la référence ni de 0,01 : une
 *   série parfaitement stable ne signale pas le moindre centime de plus ;
 * - anomalie si le coût du jour dépasse la référence d'au moins « facteur » fois l'écart habituel
 *   ET d'au moins le montant minimal réglable. Score = hausse / écart habituel.
 * Seules les hausses sont signalées. Un jour n'est évalué qu'avec au moins MIN_HISTORY jours
 * d'historique dans la fenêtre.
 */
final class AnomalyMath
{
    public const DEFAULT_FACTOR = 3.0;
    public const MIN_FACTOR = 1.0;
    public const MAX_FACTOR = 20.0;
    public const DEFAULT_WINDOW = 28;
    public const MIN_WINDOW = 7;
    public const MAX_WINDOW = 90;
    public const DEFAULT_MIN_AMOUNT = 10.0;
    public const MAX_MIN_AMOUNT = 1000000.0;

    /** Jours d'historique nécessaires dans la fenêtre pour évaluer un jour. */
    public const MIN_HISTORY = 7;
    /** Rapport entre l'écart absolu médian et l'écart type d'une loi normale. */
    public const MAD_SCALE = 1.4826;
    /** Écart habituel minimal, en part de la référence. */
    public const MIN_RELATIVE_SCALE = 0.1;
    public const MIN_SCALE = 0.01;

    public const SEVERITY_MODERATE = 'moderate';
    public const SEVERITY_STRONG = 'strong';

    /**
     * Réglages bornés, lus dans la configuration du plugin (clés anomaly_*).
     *
     * @param array<string, mixed> $config
     * @return array{factor: float, window: int, min_amount: float, notify: bool}
     */
    public static function settings(array $config): array
    {
        return [
            'factor'     => self::boundedFloat(
                $config['anomaly_factor'] ?? null,
                self::MIN_FACTOR,
                self::MAX_FACTOR,
                self::DEFAULT_FACTOR,
                1
            ),
            'window'     => UnderusedMath::bounded(
                $config['anomaly_window'] ?? null,
                self::MIN_WINDOW,
                self::MAX_WINDOW,
                self::DEFAULT_WINDOW
            ),
            'min_amount' => self::boundedFloat(
                $config['anomaly_min_amount'] ?? null,
                0.0,
                self::MAX_MIN_AMOUNT,
                self::DEFAULT_MIN_AMOUNT,
                2
            ),
            'notify'     => (string) ($config['anomaly_notify'] ?? '0') === '1',
        ];
    }

    public static function boundedFloat(mixed $value, float $min, float $max, float $default, int $precision): float
    {
        if (!is_numeric($value)) {
            return $default;
        }

        return round(max($min, min($max, (float) $value)), $precision);
    }

    /**
     * @param list<float> $values
     */
    public static function median(array $values): float
    {
        if ($values === []) {
            return 0.0;
        }
        sort($values);
        $count = count($values);
        $middle = intdiv($count, 2);

        return $count % 2 === 1 ? $values[$middle] : ($values[$middle - 1] + $values[$middle]) / 2;
    }

    /**
     * Référence et écart habituel d'un historique.
     *
     * @param list<float> $history
     * @return array{baseline: float, scale: float}
     */
    public static function baseline(array $history): array
    {
        $median = self::median($history);
        $deviations = array_map(static fn (float $value): float => abs($value - $median), $history);
        $scale = max(
            self::MAD_SCALE * self::median($deviations),
            self::MIN_RELATIVE_SCALE * abs($median),
            self::MIN_SCALE
        );

        return ['baseline' => $median, 'scale' => $scale];
    }

    /**
     * Anomalies d'une série quotidienne, pour les jours de $from à $to inclus.
     *
     * @param array<string, float|int|string> $daily Coût par jour (Y-m-d), une seule devise.
     * @param array{factor: float, window: int, min_amount: float, notify?: bool} $settings
     * @return list<array{date: string, amount: float, baseline: float, scale: float, increase: float, score: float}>
     */
    public static function detect(array $daily, array $settings, string $from, string $to): array
    {
        $series = [];
        foreach ($daily as $date => $amount) {
            $time = strtotime((string) $date . ' 00:00:00 UTC');
            if ($time !== false) {
                $series[gmdate('Y-m-d', $time)] = ($series[gmdate('Y-m-d', $time)] ?? 0.0) + (float) $amount;
            }
        }
        if ($series === []) {
            return [];
        }
        ksort($series);
        $first = (int) strtotime(array_key_first($series) . ' 00:00:00 UTC');
        $start = strtotime($from . ' 00:00:00 UTC');
        $end = strtotime($to . ' 00:00:00 UTC');
        if ($start === false || $end === false) {
            return [];
        }
        $anomalies = [];
        foreach ($series as $date => $amount) {
            $day = (int) strtotime($date . ' 00:00:00 UTC');
            if ($day < $start || $day > $end || $amount <= 0.0) {
                continue;
            }
            $history = [];
            for ($back = $settings['window']; $back >= 1; $back--) {
                $previous = $day - $back * 86400;
                if ($previous >= $first) {
                    $history[] = $series[gmdate('Y-m-d', $previous)] ?? 0.0;
                }
            }
            if (count($history) < self::MIN_HISTORY) {
                continue;
            }
            $reference = self::baseline($history);
            $increase = $amount - $reference['baseline'];
            if ($increase < $settings['min_amount'] || $increase < $settings['factor'] * $reference['scale']) {
                continue;
            }
            $anomalies[] = [
                'date'     => $date,
                'amount'   => round($amount, 6),
                'baseline' => round($reference['baseline'], 6),
                'scale'    => round($reference['scale'], 6),
                'increase' => round($increase, 6),
                'score'    => round($increase / $reference['scale'], 1),
            ];
        }

        return $anomalies;
    }

    /**
     * Gravité d'une anomalie : forte à partir de deux fois le facteur réglé.
     */
    public static function severity(float $score, float $factor): string
    {
        return $score >= 2 * $factor ? self::SEVERITY_STRONG : self::SEVERITY_MODERATE;
    }
}
