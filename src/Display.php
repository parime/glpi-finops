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
use DateTimeZone;
use Html;
use IntlDateFormatter;
use IntlDatePatternGenerator;
use Session;

/**
 * Nombres et mois à l'écran, comme la personne les lit : format de nombre de ses préférences GLPI, mois en
 * toutes lettres dans sa langue. Appelée par les gabarits à travers _format.html.twig. Jamais pour un export,
 * une adresse, la valeur d'un champ ni ce qui est enregistré (contenu d'un ticket) : ceux-là gardent une
 * écriture fixe, relue par un programme ou par une autre personne.
 */
final class Display
{
    /** Nombre à l'écran, deux décimales pour un montant. */
    public static function number(mixed $value, int $decimals = 2): string
    {
        global $CFG_GLPI;

        // Html::formatNumber() lit la session sans valeur par défaut.
        $_SESSION['glpinumber_format'] ??= $CFG_GLPI['number_format'] ?? 0;

        return self::unbroken(Html::formatNumber(is_numeric($value) ? (float) $value : 0.0, false, $decimals));
    }

    /** Nombre sans zéros inutiles : taux, pourcentage, quantité. */
    public static function short(mixed $value, int $max = 2): string
    {
        $number = is_numeric($value) ? (float) $value : 0.0;
        $decimals = 0;
        while ($decimals < $max && abs(round($number, $decimals) - round($number, $max)) > 1e-12) {
            $decimals++;
        }

        return self::number($number, $decimals);
    }

    /** « 2026-12 » donne « décembre 2026 » ; tout autre texte (trimestre, année) est rendu tel quel. */
    public static function month(string $month): string
    {
        global $CFG_GLPI;

        if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) !== 1) {
            return $month;
        }
        $utc = new DateTimeZone('UTC');
        $locale = (string) (Session::getLanguage() ?? $CFG_GLPI['language'] ?? 'en_GB');
        $pattern = (new IntlDatePatternGenerator($locale))->getBestPattern('yMMMM');
        $formatter = new IntlDateFormatter(
            $locale,
            IntlDateFormatter::NONE,
            IntlDateFormatter::NONE,
            $utc,
            IntlDateFormatter::GREGORIAN,
            $pattern === false ? 'LLLL y' : $pattern
        );
        $text = $formatter->format(new DateTimeImmutable($month . '-01', $utc));

        return $text === false ? $month : self::unbroken($text);
    }

    /**
     * @param iterable<int|string> $months
     */
    public static function months(iterable $months): string
    {
        $texts = [];
        foreach ($months as $month) {
            $texts[] = self::month((string) $month);
        }

        return implode(', ', $texts);
    }

    /** Espaces insécables : un montant ou un mois ne se coupe pas en deux dans une colonne étroite. */
    private static function unbroken(string $text): string
    {
        return str_replace(' ', "\u{A0}", $text);
    }
}
