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
 * Arithmétique des budgets (issue #9), sans base de données : bornes de la période en cours
 * (mois, trimestre, année), projection de fin de période au rythme courant, statut et niveaux
 * d'alerte atteints.
 */
final class BudgetMath
{
    public const PERIOD_MONTH = 'month';
    public const PERIOD_QUARTER = 'quarter';
    public const PERIOD_YEAR = 'year';
    public const PERIODS = [self::PERIOD_MONTH, self::PERIOD_QUARTER, self::PERIOD_YEAR];

    /** Statuts, du plus grave au moins grave. */
    public const STATUS_EXCEEDED = 'exceeded';
    /** Réalisé et commandes engagées au-dessus du budget (issue #140). */
    public const STATUS_COMMITTED = 'over_committed';
    public const STATUS_WARNING = 'warning';
    public const STATUS_AT_RISK = 'at_risk';
    public const STATUS_OK = 'ok';
    public const STATUS_NO_DATA = 'no_data';

    /** Niveaux d'alerte (une alerte par budget, par période et par niveau). */
    public const LEVEL_WARNING = 'warning';
    public const LEVEL_EXCEEDED = 'exceeded';
    public const LEVEL_PROJECTION = 'projection';
    public const LEVEL_COMMITTED = 'committed';

    public const MIN_THRESHOLD = 1;
    public const MAX_THRESHOLD = 500;

    /**
     * Période qui contient la date donnée : clé (2026-11, 2026-Q4, 2026), premier et dernier jour,
     * nombre de jours.
     *
     * @return array{key: string, start: string, end: string, days: int}
     */
    public static function period(string $period, string $date): array
    {
        $day = new DateTimeImmutable(substr($date, 0, 10));
        $year = (int) $day->format('Y');
        $month = (int) $day->format('n');
        switch ($period) {
            case self::PERIOD_YEAR:
                $start = $day->setDate($year, 1, 1);
                $end = $day->setDate($year, 12, 31);
                $key = (string) $year;
                break;
            case self::PERIOD_QUARTER:
                $quarter = intdiv($month - 1, 3) + 1;
                $start = $day->setDate($year, ($quarter - 1) * 3 + 1, 1);
                $end = $start->modify('+3 months -1 day');
                $key = $year . '-Q' . $quarter;
                break;
            default:
                $start = $day->setDate($year, $month, 1);
                $end = $start->modify('last day of this month');
                $key = $start->format('Y-m');
        }

        return [
            'key'   => $key,
            'start' => $start->format('Y-m-d'),
            'end'   => $end->format('Y-m-d'),
            'days'  => (int) $start->diff($end)->days + 1,
        ];
    }

    /**
     * Projection de fin de période au rythme courant : le consommé divisé par les jours écoulés
     * (jusqu'au dernier jour de données connu, au plus tard aujourd'hui), multiplié par les jours de
     * la période. Null sans donnée dans la période.
     *
     * @param array{start: string, end: string, days: int} $period
     */
    public static function projection(float $consumed, array $period, ?string $lastDate, string $today): ?float
    {
        if ($lastDate === null || $lastDate === '' || $lastDate < $period['start']) {
            return null;
        }
        $until = min(substr($lastDate, 0, 10), substr($today, 0, 10), $period['end']);
        $elapsed = (int) (new DateTimeImmutable($period['start']))->diff(new DateTimeImmutable($until))->days + 1;
        if ($elapsed <= 0) {
            return null;
        }

        return round($consumed / $elapsed * $period['days'], 4);
    }

    /**
     * Pourcentage consommé, entier (0 quand le budget est nul).
     */
    public static function ratio(float $amount, float $consumed): int
    {
        return $amount > 0 ? (int) floor($consumed / $amount * 100) : 0;
    }

    /**
     * Niveaux d'alerte atteints : seuil d'alerte, dépassement, projection au-dessus du budget
     * (si demandée). Chaque niveau est noté une fois par période. Le montant engagé par les commandes
     * (issue #140) compte pour le seuil d'alerte, et a son propre niveau quand il fait dépasser le budget.
     *
     * @return list<string>
     */
    public static function levels(
        float $amount,
        float $consumed,
        ?float $projected,
        int $warning,
        int $critical,
        bool $alertProjection,
        float $committed = 0.0
    ): array {
        $levels = [];
        if ($amount <= 0) {
            return $levels;
        }
        $ratio = $consumed / $amount * 100;
        $engaged = ($consumed + $committed) / $amount * 100;
        if ($engaged >= $warning) {
            $levels[] = self::LEVEL_WARNING;
        }
        if ($ratio >= $critical) {
            $levels[] = self::LEVEL_EXCEEDED;
        }
        if ($committed > 0 && $engaged >= $critical && $ratio < $critical) {
            $levels[] = self::LEVEL_COMMITTED;
        }
        if ($alertProjection && $projected !== null && $projected > $amount && $engaged < $critical) {
            $levels[] = self::LEVEL_PROJECTION;
        }

        return $levels;
    }

    /**
     * Statut du budget pour la période : dépassé, seuil d'alerte atteint, en risque (projection
     * au-dessus du budget), sans donnée, ou dans les clous.
     *
     * @param list<string> $levels
     */
    public static function status(array $levels, ?float $projected): string
    {
        if (in_array(self::LEVEL_EXCEEDED, $levels, true)) {
            return self::STATUS_EXCEEDED;
        }
        if (in_array(self::LEVEL_COMMITTED, $levels, true)) {
            return self::STATUS_COMMITTED;
        }
        if (in_array(self::LEVEL_WARNING, $levels, true)) {
            return self::STATUS_WARNING;
        }
        if (in_array(self::LEVEL_PROJECTION, $levels, true)) {
            return self::STATUS_AT_RISK;
        }

        return $projected === null ? self::STATUS_NO_DATA : self::STATUS_OK;
    }

    /**
     * Seuil en pourcentage, borné ; valeur par défaut si vide ou invalide.
     */
    public static function threshold(mixed $value, int $default): int
    {
        if (!is_numeric($value)) {
            return $default;
        }

        return max(self::MIN_THRESHOLD, min(self::MAX_THRESHOLD, (int) $value));
    }

    /**
     * Niveau du ticket proposé pour un statut de budget (issue #9) : dépassé, seuil d'alerte atteint
     * ou projection au-dessus du budget ; null quand le budget est dans les clous ou sans donnée.
     */
    public static function ticketLevel(string $status): ?string
    {
        return match ($status) {
            self::STATUS_EXCEEDED  => self::LEVEL_EXCEEDED,
            self::STATUS_COMMITTED => self::LEVEL_COMMITTED,
            self::STATUS_WARNING   => self::LEVEL_WARNING,
            self::STATUS_AT_RISK   => self::LEVEL_PROJECTION,
            default                => null,
        };
    }
}
