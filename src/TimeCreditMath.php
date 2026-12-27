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
 * Calculs des forfaits de temps (issue #138), sans base de données : arrondi de la durée d'une
 * tâche, conversion en heures ou en jours, part consommée, niveaux d'alerte et statut. Toutes les
 * quantités internes sont en heures ; un forfait en jours les convertit avec ses heures par jour.
 */
final class TimeCreditMath
{
    public const UNIT_HOUR = 'hour';
    public const UNIT_DAY = 'day';
    public const UNITS = [self::UNIT_HOUR, self::UNIT_DAY];

    /** Arrondis proposés, en minutes, appliqués à chaque tâche (0 : durée exacte). */
    public const ROUNDINGS = [0, 5, 10, 15, 30, 60];

    public const LEVEL_WARNING = 'warning';
    public const LEVEL_EXHAUSTED = 'exhausted';

    /** Statuts, du plus grave au moins grave. */
    public const STATUS_OVERRUN = 'overrun';
    public const STATUS_EXHAUSTED = 'exhausted';
    public const STATUS_WARNING = 'warning';
    public const STATUS_OK = 'ok';
    public const STATUS_UNUSED = 'unused';
    public const STATUSES = [
        self::STATUS_OVERRUN, self::STATUS_EXHAUSTED, self::STATUS_WARNING, self::STATUS_OK, self::STATUS_UNUSED,
    ];

    /** Situation de la période par rapport à aujourd'hui. */
    public const PERIOD_UPCOMING = 'upcoming';
    public const PERIOD_CURRENT = 'current';
    public const PERIOD_ENDED = 'ended';

    public const MAX_QUANTITY = 100000.0;
    public const MIN_HOURS_PER_DAY = 1.0;
    public const MAX_HOURS_PER_DAY = 24.0;

    /**
     * Durée décomptée d'une tâche : arrondie à la tranche supérieure de $roundingMinutes minutes
     * (une tâche de 20 minutes compte 30 minutes avec un arrondi de 15 minutes).
     */
    public static function roundSeconds(int $seconds, int $roundingMinutes): int
    {
        if ($seconds <= 0) {
            return 0;
        }
        if ($roundingMinutes <= 0) {
            return $seconds;
        }
        $step = $roundingMinutes * 60;

        return (int) (ceil($seconds / $step) * $step);
    }

    public static function rounding(mixed $value): int
    {
        $minutes = is_numeric($value) ? (int) $value : 0;

        return in_array($minutes, self::ROUNDINGS, true) ? $minutes : 0;
    }

    /**
     * Heures exprimées dans l'unité du forfait.
     */
    public static function fromHours(float $hours, string $unit, float $hoursPerDay): float
    {
        if ($unit === self::UNIT_DAY && $hoursPerDay > 0) {
            return round($hours / $hoursPerDay, 2);
        }

        return round($hours, 2);
    }

    /**
     * Quantité dans l'unité du forfait, exprimée en heures.
     */
    public static function toHours(float $quantity, string $unit, float $hoursPerDay): float
    {
        return $unit === self::UNIT_DAY ? $quantity * $hoursPerDay : $quantity;
    }

    /**
     * Quantité saisie (virgule ou point), arrondie au centième ; null si absente ou hors bornes.
     */
    public static function quantity(mixed $value): ?float
    {
        $text = str_replace([' ', ','], ['', '.'], (string) $value);
        if (!is_numeric($text)) {
            return null;
        }
        $quantity = round((float) $text, 2);

        return $quantity > 0 && $quantity <= self::MAX_QUANTITY ? $quantity : null;
    }

    public static function hoursPerDay(mixed $value): float
    {
        $text = str_replace([' ', ','], ['', '.'], (string) $value);
        if (!is_numeric($text)) {
            return 8.0;
        }

        return max(self::MIN_HOURS_PER_DAY, min(self::MAX_HOURS_PER_DAY, round((float) $text, 2)));
    }

    /**
     * Part consommée du crédit disponible, en pour cent (arrondie à l'entier inférieur).
     */
    public static function ratio(float $available, float $consumed): int
    {
        return BudgetMath::ratio($available, $consumed);
    }

    /**
     * Niveaux d'alerte atteints : seuil d'alerte (par défaut 80 %), forfait épuisé (par défaut 100 %).
     *
     * @return list<string>
     */
    public static function levels(float $available, float $consumed, int $warning, int $critical): array
    {
        if ($available <= 0 || $consumed <= 0) {
            return [];
        }
        $ratio = $consumed / $available * 100;
        $levels = [];
        if ($ratio >= $warning) {
            $levels[] = self::LEVEL_WARNING;
        }
        if ($ratio >= $critical) {
            $levels[] = self::LEVEL_EXHAUSTED;
        }

        return $levels;
    }

    /**
     * Statut : en dépassement (consommé au-delà du crédit), épuisé (seuil d'épuisement atteint),
     * seuil d'alerte atteint, dans le forfait, ou rien de consommé.
     *
     * @param list<string> $levels
     */
    public static function status(array $levels, float $available, float $consumed): string
    {
        if ($consumed <= 0) {
            return self::STATUS_UNUSED;
        }
        if ($consumed > $available + 0.0001) {
            return self::STATUS_OVERRUN;
        }
        if (in_array(self::LEVEL_EXHAUSTED, $levels, true)) {
            return self::STATUS_EXHAUSTED;
        }

        return in_array(self::LEVEL_WARNING, $levels, true) ? self::STATUS_WARNING : self::STATUS_OK;
    }

    /**
     * Situation de la période [début, fin] le jour $today (dates AAAA-MM-JJ).
     */
    public static function periodState(string $begin, string $end, string $today): string
    {
        if ($today < $begin) {
            return self::PERIOD_UPCOMING;
        }

        return $today > $end ? self::PERIOD_ENDED : self::PERIOD_CURRENT;
    }

    /**
     * Date AAAA-MM-JJ valide, ou null.
     */
    public static function date(mixed $value): ?string
    {
        $text = trim((string) $value);
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $text, $m) !== 1) {
            return null;
        }

        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? "{$m[1]}-{$m[2]}-{$m[3]}" : null;
    }
}
