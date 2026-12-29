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
 * Coûts unitaires (issue #167), sans base de données : mois affichés, coût unitaire d'un mois (jamais
 * calculé sans dénominateur connu et positif ni sans coût importé), évolution, alertes à lever et
 * lecture d'un fichier CSV de valeurs mensuelles.
 */
final class UnitCostMath
{
    public const MONTHS = 12;
    public const MAX_VALUE = 999999999999.0;
    public const MAX_ROWS = 600;

    /** Raisons pour lesquelles un coût unitaire n'est pas calculable ('' : calculé). */
    public const NO_VALUE = 'no_value';
    public const ZERO_VALUE = 'zero_value';
    public const NO_COST = 'no_cost';
    /** La session ne voit pas toutes les entités de la métrique. */
    public const RESTRICTED = 'restricted';

    public const LEVEL_THRESHOLD = 'threshold';
    public const LEVEL_INCREASE = 'increase';

    /**
     * Les $count derniers mois (AAAA-MM), du plus ancien au mois de $today.
     *
     * @return list<string>
     */
    public static function months(string $today, int $count = self::MONTHS): array
    {
        $first = new \DateTimeImmutable(substr($today, 0, 7) . '-01');
        $months = [];
        for ($i = $count - 1; $i >= 0; $i--) {
            $months[] = $first->modify("-{$i} months")->format('Y-m');
        }

        return $months;
    }

    /**
     * Premier et dernier jour d'un mois.
     *
     * @return array{start: string, end: string}
     */
    public static function bounds(string $month): array
    {
        $first = new \DateTimeImmutable($month . '-01');

        return ['start' => $first->format('Y-m-d'), 'end' => $first->format('Y-m-t')];
    }

    public static function isMonth(string $month): bool
    {
        return preg_match('/^(20\d{2}|2100)-(0[1-9]|1[0-2])$/', $month) === 1;
    }

    /**
     * Coût unitaire : coût du mois divisé par la valeur de la métrique. null avec sa raison quand la
     * valeur est absente, nulle (ou négative) ou qu'aucun coût n'est importé : jamais 0 par défaut.
     *
     * @return array{value: float|null, reason: string}
     */
    public static function unitCost(?float $cost, ?float $quantity): array
    {
        $reason = match (true) {
            $quantity === null => self::NO_VALUE,
            $quantity <= 0     => self::ZERO_VALUE,
            $cost === null     => self::NO_COST,
            default            => '',
        };

        return ['value' => $reason === '' ? round($cost / $quantity, 6) : null, 'reason' => $reason];
    }

    /**
     * Évolution en pourcentage sur le mois précédent ; null sans les deux coûts unitaires ou quand
     * le précédent n'est pas positif.
     */
    public static function change(?float $current, ?float $previous): ?float
    {
        if ($current === null || $previous === null || $previous <= 0) {
            return null;
        }

        return round(($current - $previous) / $previous * 100, 1);
    }

    /**
     * Alertes d'un mois : coût unitaire au-dessus du seuil, ou en hausse de plus de N %. Un réglage à
     * 0 désactive son alerte.
     *
     * @return list<string>
     */
    public static function levels(?float $unit, ?float $change, float $threshold, int $increase): array
    {
        $levels = [];
        if ($threshold > 0 && $unit !== null && $unit > $threshold) {
            $levels[] = self::LEVEL_THRESHOLD;
        }
        if ($increase > 0 && $change !== null && $change > $increase) {
            $levels[] = self::LEVEL_INCREASE;
        }

        return $levels;
    }

    /**
     * Nombre saisi (virgule ou point, espaces des milliers) entre 0 et MAX_VALUE ; null sinon.
     */
    public static function number(string $value): ?float
    {
        $value = str_replace([' ', "\u{00A0}", "\u{202F}", ','], ['', '', '', '.'], trim($value));
        if (preg_match('/^\d+(\.\d+)?$/', $value) !== 1 || (float) $value > self::MAX_VALUE) {
            return null;
        }

        return round((float) $value, 4);
    }

    /**
     * Fichier de valeurs mensuelles : deux colonnes « mois (AAAA-MM) ; valeur », séparées par un
     * point-virgule, une tabulation ou une virgule (la première ligne décide), en-tête facultatif.
     * Les lignes refusées sont données avec leur numéro ; un mois répété est refusé.
     *
     * @return array{values: array<string, float>, errors: list<int>}
     */
    public static function parseCsv(string $content): array
    {
        $content = (string) preg_replace('/^\xEF\xBB\xBF/', '', $content);
        $lines = preg_split('/\r\n|\r|\n/', $content) ?: [];
        $values = [];
        $errors = [];
        $separator = null;
        $rows = 0;
        foreach ($lines as $index => $line) {
            if (trim($line) === '') {
                continue;
            }
            $separator ??= str_contains($line, ';') ? ';' : (str_contains($line, "\t") ? "\t" : ',');
            $cells = array_map('trim', str_getcsv($line, $separator, '"', ''));
            $month = (string) $cells[0];
            // En-tête : première ligne non vide sans aucun chiffre.
            if ($rows++ === 0 && preg_match('/\d/', $line) !== 1) {
                continue;
            }
            $value = count($cells) === 2 ? self::number((string) $cells[1]) : null;
            if (!self::isMonth($month) || $value === null || isset($values[$month]) || $rows > self::MAX_ROWS) {
                $errors[] = $index + 1;
                continue;
            }
            $values[$month] = $value;
        }

        return ['values' => $values, 'errors' => $errors];
    }
}
