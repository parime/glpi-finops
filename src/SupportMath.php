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
 * Calculs des coûts du support (issue #166), sans base ni session : montant d'une tâche, état de
 * facturation, tarif saisi, mois d'une période, évolution. Ce qui n'est pas connu vaut null, jamais 0.
 */
final class SupportMath
{
    /** États d'une tâche dans le relevé du temps passé. */
    public const BILLABLE = 'billable';
    public const CREDIT = 'credit';
    public const NOT_BILLABLE = 'not_billable';
    public const EXCLUDED = 'excluded';
    public const ALREADY_BILLED = 'already_billed';
    public const STATUSES = [
        self::BILLABLE, self::CREDIT, self::NOT_BILLABLE, self::EXCLUDED, self::ALREADY_BILLED,
    ];

    public const MAX_RATE = 100000.0;
    /** Mois au plus dans le rapport des coûts. */
    public const MAX_MONTHS = 36;

    /**
     * État de facturation d'une tâche. Une tâche déjà figée dans un relevé clos n'est jamais
     * facturée deux fois ; une tâche retirée du décompte (garantie, geste commercial) ou d'une
     * catégorie non facturable ne l'est pas ; une tâche couverte par un forfait est déjà payée.
     */
    public static function status(bool $alreadyBilled, bool $excluded, bool $freeCategory, bool $credit): string
    {
        return match (true) {
            $alreadyBilled => self::ALREADY_BILLED,
            $excluded      => self::EXCLUDED,
            $freeCategory  => self::NOT_BILLABLE,
            $credit        => self::CREDIT,
            default        => self::BILLABLE,
        };
    }

    /**
     * Montant d'une tâche, arrondi au centième (le total additionne les montants arrondis, comme une
     * facture) ; null si la durée n'est pas saisie ou si aucun tarif n'est connu.
     */
    public static function amount(int $seconds, ?float $rate): ?float
    {
        return $seconds <= 0 || $rate === null ? null : round($seconds * $rate / 3600, 2);
    }

    /**
     * Tarif horaire saisi (virgule ou point) ; null si vide, négatif, trop grand ou illisible. Zéro
     * est un tarif connu (gratuit).
     */
    public static function rate(mixed $value): ?float
    {
        $text = is_scalar($value) ? (string) $value : '';
        $text = str_replace([' ', "\u{A0}", "\u{202F}", ','], ['', '', '', '.'], $text);
        if (!is_numeric($text)) {
            return null;
        }
        $rate = round((float) $text, 4);

        return $rate >= 0 && $rate <= self::MAX_RATE ? $rate : null;
    }

    /**
     * Mois (AAAA-MM) de $from à $to compris, MAX_MONTHS au plus : les plus récents sont gardés.
     *
     * @return non-empty-list<string>
     */
    public static function months(string $from, string $to): array
    {
        $months = [$to];
        while ($months[0] > $from && count($months) < self::MAX_MONTHS) {
            array_unshift($months, self::shift($months[0], -1));
        }

        return $months;
    }

    /** Mois décalé de $offset mois. */
    public static function shift(string $month, int $offset): string
    {
        $index = (int) substr($month, 0, 4) * 12 + (int) substr($month, 5, 2) - 1 + $offset;

        return sprintf('%04d-%02d', intdiv($index, 12), $index % 12 + 1);
    }

    /** Dernier jour d'un mois (AAAA-MM-JJ). */
    public static function lastDay(string $month): string
    {
        return (new \DateTimeImmutable($month . '-01'))->format('Y-m-t');
    }

    /** Évolution en %, null si elle ne se calcule pas (mois précédent inconnu ou nul). */
    public static function change(?float $previous, ?float $current): ?float
    {
        return $previous === null || $current === null || $previous <= 0
            ? null
            : round(($current - $previous) / $previous * 100, 1);
    }

    public static function hours(int $seconds): float
    {
        return round($seconds / 3600, 2);
    }
}
