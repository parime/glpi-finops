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
 * Format CSV de l'export comptable (issue #22), sans base ni session : séparateur, séparateur
 * décimal et encodage réglables (Configuration > Plugins > FinOps, onglet Général), cellules texte
 * neutralisées contre l'injection de formules, fins de ligne CRLF.
 */
final class AccountingCsv
{
    /** @var array<string, string> Séparateurs de colonnes proposés (clé enregistrée => caractère). */
    public const SEPARATORS = ['semicolon' => ';', 'comma' => ',', 'tab' => "\t", 'pipe' => '|'];

    /** @var array<string, string> Séparateurs décimaux proposés. */
    public const DECIMALS = ['comma' => ',', 'point' => '.'];

    /** @var array<string, string> Encodages proposés (clé enregistrée => encodage de mbstring). */
    public const ENCODINGS = [
        'utf-8-bom'    => 'UTF-8',
        'utf-8'        => 'UTF-8',
        'windows-1252' => 'Windows-1252',
        'iso-8859-15'  => 'ISO-8859-15',
    ];

    /** @var array{separator: string, decimal: string, encoding: string} */
    public const DEFAULTS = ['separator' => 'semicolon', 'decimal' => 'comma', 'encoding' => 'utf-8-bom'];

    /**
     * Premiers caractères qui font lire une cellule comme une formule par un tableur : =, +, -, @,
     * tabulation, retour chariot, saut de ligne, et leurs formes pleine chasse.
     */
    private const FORMULA_STARTS = ['=', '+', '-', '@', "\t", "\r", "\n", '＝', '＋', '－', '＠'];

    /**
     * Réglages connus seulement ; une valeur inconnue reprend la valeur par défaut. Une virgule à la
     * fois séparateur de colonnes et séparateur décimal laisse la place au point décimal.
     *
     * @param array<string, mixed> $input Clés separator, decimal, encoding.
     * @return array{separator: string, decimal: string, encoding: string}
     */
    public static function settings(array $input): array
    {
        $pick = static function (string $key, array $allowed) use ($input): string {
            $value = $input[$key] ?? null;

            return is_string($value) && array_key_exists($value, $allowed) ? $value : self::DEFAULTS[$key];
        };
        $settings = [
            'separator' => $pick('separator', self::SEPARATORS),
            'decimal'   => $pick('decimal', self::DECIMALS),
            'encoding'  => $pick('encoding', self::ENCODINGS),
        ];
        if (self::SEPARATORS[$settings['separator']] === self::DECIMALS[$settings['decimal']]) {
            $settings['decimal'] = 'point';
        }

        return $settings;
    }

    /**
     * Cellule de CSV sans formule, pour tous les exports du plugin (comptable, répartition) :
     * préfixée d'une apostrophe quand elle commence par un caractère de FORMULA_STARTS (injection de
     * formules dans un tableur, OWASP « CSV Injection »). null devient vide ; un entier, un flottant
     * ou un texte qui n'est qu'un nombre décimal signé (montant négatif « -12,50 ») reste tel quel.
     */
    public static function neutralizeCell(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }
        $value = is_bool($value) ? ($value ? '1' : '0') : (string) $value;
        if ($value === '' || preg_match('/^[+-]?\d+(?:[.,]\d+)?$/', $value) === 1) {
            return $value;
        }
        foreach (self::FORMULA_STARTS as $start) {
            if (str_starts_with($value, $start)) {
                return "'" . $value;
            }
        }

        return $value;
    }

    /**
     * Ligne de CSV dont chaque cellule passe par neutralizeCell(), clés conservées. Tout appel à
     * fputcsv() du plugin s'écrit fputcsv($flux, AccountingCsv::neutralizeRow($ligne), ...).
     *
     * @param array<array-key, mixed> $row
     * @return array<array-key, string>
     */
    public static function neutralizeRow(array $row): array
    {
        return array_map(self::neutralizeCell(...), $row);
    }

    /**
     * Montant à deux décimales, sans séparateur de milliers, avec le séparateur décimal choisi. Un
     * montant négatif (avoir) reste un nombre : il n'est pas neutralisé.
     */
    public static function amount(float $value, string $decimal): string
    {
        $value = round($value, 2);
        if ($value == 0.0) {
            $value = 0.0;
        }

        return number_format($value, 2, self::DECIMALS[$decimal] ?? '.', '');
    }

    /**
     * Fichier CSV complet, encodé : une ligne d'en-tête puis une ligne par élément. Les flottants
     * sont des montants (amount()), les entiers restent tels quels, le reste est du texte neutralisé.
     *
     * @param list<string> $header
     * @param list<list<string|int|float>> $rows
     * @param array<string, mixed> $settings Réglages (normalisés par settings()).
     */
    public static function build(array $header, array $rows, array $settings): string
    {
        $settings = self::settings($settings);
        $stream = fopen('php://temp', 'r+');
        if ($stream === false) {
            return '';
        }
        $separator = self::SEPARATORS[$settings['separator']];
        $put = static function (array $cells) use ($stream, $separator, $settings): void {
            // Montants mis en forme d'abord : un montant négatif reste un nombre (neutralizeCell()).
            fputcsv($stream, self::neutralizeRow(array_map(
                static fn ($cell): mixed => is_float($cell) ? self::amount($cell, $settings['decimal']) : $cell,
                $cells
            )), $separator, '"', '', "\r\n");
        };
        $put($header);
        foreach ($rows as $row) {
            $put($row);
        }
        rewind($stream);
        $csv = (string) stream_get_contents($stream);
        fclose($stream);

        return self::encode($csv, $settings['encoding']);
    }

    /**
     * Texte UTF-8 converti dans l'encodage choisi : marque d'ordre des octets pour utf-8-bom (les
     * tableurs lisent alors les accents), caractères absents de l'encodage remplacés par « ? ».
     */
    public static function encode(string $csv, string $encoding): string
    {
        return match ($encoding) {
            'utf-8'        => $csv,
            'windows-1252',
            'iso-8859-15'  => (string) mb_convert_encoding($csv, self::ENCODINGS[$encoding], 'UTF-8'),
            default        => "\u{FEFF}" . $csv,
        };
    }
}
