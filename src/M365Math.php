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
 * Calculs sans base de données des licences Microsoft 365 (issue #172). Un nombre inconnu (null) rend
 * inconnu tout ce qui en dépend : rien n'est supposé.
 */
final class M365Math
{
    public const MODE_MANUAL = 'manual';
    public const MODE_CONTRACT = 'contract';
    public const MODES = [self::MODE_MANUAL, self::MODE_CONTRACT];

    public const PERIOD_MONTH = 'month';
    public const PERIOD_YEAR = 'year';
    public const PERIODS = [self::PERIOD_MONTH, self::PERIOD_YEAR];

    /** Seuls les produits de cible « User » s'attribuent à une personne (subscribedSku.appliesTo). */
    public const ASSIGNABLE = 'User';

    /** Unités actives attribuées à personne ; null si inconnu ou si le produit ne s'attribue pas. */
    public static function unassigned(string $appliesTo, ?int $enabled, ?int $consumed): ?int
    {
        return $appliesTo !== self::ASSIGNABLE || $enabled === null || $consumed === null
            ? null
            : max(0, $enabled - $consumed);
    }

    /**
     * Unités attribuées au-delà des unités actives et de celles en période de grâce (Microsoft les
     * laisse utilisables) ; 0 si tout est couvert.
     */
    public static function overAssigned(?int $enabled, ?int $warning, ?int $consumed): int
    {
        return $enabled === null || $warning === null || $consumed === null
            ? 0
            : max(0, $consumed - $enabled - $warning);
    }

    /**
     * Unités actives récupérables en libérant les licences des comptes désactivés, en plus de celles
     * attribuées à personne. Un produit déjà attribué au-delà des unités achetées n'en rend que
     * l'excédent.
     */
    public static function reclaimable(?int $enabled, ?int $consumed, ?int $disabled): ?int
    {
        return $enabled === null || $consumed === null || $disabled === null
            ? null
            : min($disabled, $consumed, max(0, $enabled - $consumed + $disabled));
    }

    /** Prix mensuel d'une licence, d'après le prix saisi. */
    public static function monthlyPrice(?float $price, string $period): ?float
    {
        return $price !== null && $period === self::PERIOD_YEAR ? $price / 12 : $price;
    }

    /** Économie mensuelle, null si le nombre ou le prix est inconnu. */
    public static function amount(?int $units, ?float $monthly): ?float
    {
        return $units === null || $monthly === null ? null : round($units * $monthly, 2);
    }

    /**
     * Coût mensuel des lignes de coût d'un contrat en cours à la date donnée. Une ligne sans date de
     * début ou de fin ne peut pas être ramenée au mois : elle est ignorée ; null s'il n'en reste pas.
     *
     * @param iterable<array{begin_date: ?string, end_date: ?string, cost: mixed}> $lines
     */
    public static function contractMonthlyCost(iterable $lines, string $today): ?float
    {
        $total = null;
        foreach ($lines as $line) {
            $begin = (string) $line['begin_date'];
            $end = (string) $line['end_date'];
            if ($begin === '' || $end === '' || $begin > $today || $end < $today) {
                continue;
            }
            $total = ($total ?? 0.0) + (float) $line['cost'] / self::months($begin, $end);
        }

        return $total;
    }

    /** Durée en mois d'une période dont les deux jours sont compris (un jour au moins). */
    public static function months(string $begin, string $end): float
    {
        $diff = (new \DateTimeImmutable($begin))->diff((new \DateTimeImmutable($end))->modify('+1 day'));

        return max(1 / 30, $diff->y * 12 + $diff->m + $diff->d / 30);
    }

    /**
     * Totaux par devise, jamais additionnés entre devises ; un montant inconnu n'est pas compté.
     *
     * @param iterable<array{currency: string, saving: ?float}> $rows
     * @return array<string, float>
     */
    public static function totals(iterable $rows): array
    {
        $totals = [];
        foreach ($rows as $row) {
            if ($row['saving'] !== null) {
                $totals[$row['currency']] = round(($totals[$row['currency']] ?? 0.0) + $row['saving'], 2);
            }
        }
        arsort($totals);

        return $totals;
    }
}
