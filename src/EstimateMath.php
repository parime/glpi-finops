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
 * Arithmétique des estimations (issue #170), sans base ni session.
 *
 * - Un prix à l'heure compte pour les heures d'utilisation du mois ; 730 heures pour un mois entier, comme Infracost.
 * - La durée d'une ligne est en mois. Le total annuel est celui des douze premiers mois.
 * - Un prix inconnu (null) ne vaut jamais zéro : la ligne reste hors du total et elle est comptée à part.
 *
 * @phpstan-type Line array{name: string, detail: string, source: string, quantity: float, price_unit: string,
 *     unit_price: float|null, currency: string, hours: float, months: int, is_partial: bool, ...}
 */
final class EstimateMath
{
    public const HOURS = 730;
    /** Heures d'un mois de 31 jours. */
    public const MAX_HOURS = 744;
    public const YEAR = 12;
    public const MAX_MONTHS = 120;

    public const UNIT_HOUR = 'hour';
    public const UNIT_MONTH = 'month';

    /**
     * Coût d'un mois d'utilisation, non arrondi ; null si le prix est inconnu.
     *
     * @param array{quantity: float, price_unit: string, unit_price: float|null, hours: float, ...} $line
     */
    public static function monthly(array $line): ?float
    {
        if ($line['unit_price'] === null) {
            return null;
        }

        return $line['quantity'] * $line['unit_price']
            * ($line['price_unit'] === self::UNIT_HOUR ? $line['hours'] : 1.0);
    }

    /**
     * Coût des $period premiers mois, la ligne s'arrêtant à la fin de sa durée.
     *
     * @param array{quantity: float, price_unit: string, unit_price: float|null, hours: float, months: int, ...} $line
     */
    public static function over(array $line, int $period): ?float
    {
        $monthly = self::monthly($line);

        return $monthly === null ? null : $monthly * min($period, $line['months']);
    }

    /**
     * Total par devise sur les $period premiers mois.
     *
     * @param list<Line> $lines
     * @return array<string, float>
     */
    public static function totals(array $lines, int $period): array
    {
        $totals = [];
        foreach ($lines as $line) {
            $cost = self::over($line, $period);
            if ($cost !== null) {
                $totals[$line['currency']] = ($totals[$line['currency']] ?? 0.0) + $cost;
            }
        }
        ksort($totals);

        return $totals;
    }

    /**
     * Devise des totaux : la devise de référence ; sans elle, celle des lignes si elles n'en ont qu'une, sinon la
     * devise par défaut.
     *
     * @param list<Line> $lines
     */
    public static function currency(array $lines, string $reference, string $default): string
    {
        $currencies = array_values(array_unique(array_column($lines, 'currency')));

        return $reference !== '' ? $reference : (count($currencies) === 1 ? $currencies[0] : $default);
    }

    /**
     * @param list<Line> $lines
     */
    public static function unknown(array $lines): int
    {
        return count(array_filter($lines, static fn (array $line): bool => $line['unit_price'] === null));
    }
}
