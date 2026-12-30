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
 * Conversion dans la devise de référence (issue #25), sans base ni session.
 *
 * - Un taux est le nombre d'unités de la devise de référence pour une unité de l'autre devise :
 *   montant converti = montant × taux.
 * - Un montant n'est converti qu'avec le taux de son propre mois. Sans ce taux, il reste hors du total et
 *   figure dans « missing » : jamais le taux d'un autre mois.
 * - Seul un total est arrondi, une fois, à partir des montants non arrondis.
 *
 * @phpstan-type Rates array<string, array<string, float>>
 * @phpstan-type Missing array{currency: string, amount: float, months: list<string>}
 * @phpstan-type Converted array{reference: string, total: float|null, missing: list<Missing>,
 *     rows: list<array{month: string, total: float|null, partial: bool, amounts: list<array{currency: string,
 *     amount: float, rate: float|null}>}>}
 */
final class ConversionMath
{
    public const DECIMALS = 10;
    /** Un montant plus petit vient d'un arrondi informatique : ni affiché ni signalé. */
    private const NOTHING = 0.0000005;

    /**
     * Total converti, mois par mois. Un total est null si rien n'a pu être converti.
     *
     * @param array<string, array<string, float>> $amounts Devise => mois => montant non arrondi.
     * @param Rates $rates Mois => devise => taux.
     * @param bool $always Résultat même si tous les montants sont déjà dans la devise de référence.
     * @return Converted|null Null s'il n'y a rien à convertir : aucun montant dans une autre devise.
     */
    public static function convert(array $amounts, array $rates, string $reference, bool $always = false): ?array
    {
        $byMonth = [];
        $foreign = $always;
        foreach ($amounts as $currency => $months) {
            foreach ($months as $month => $amount) {
                if (abs($amount) >= self::NOTHING) {
                    $byMonth[(string) $month][(string) $currency] = $amount;
                    $foreign = $foreign || $currency !== $reference;
                }
            }
        }
        if ($reference === '' || !$foreign) {
            return null;
        }
        krsort($byMonth);
        $rows = [];
        $total = null;
        $missing = [];
        foreach ($byMonth as $month => $values) {
            ksort($values);
            $sum = null;
            $partial = false;
            $list = [];
            foreach ($values as $currency => $amount) {
                $rate = $currency === $reference ? 1.0 : ($rates[$month][$currency] ?? null);
                if ($rate === null) {
                    $partial = true;
                    $missing[$currency] ??= ['currency' => $currency, 'amount' => 0.0, 'months' => []];
                    $missing[$currency]['amount'] += $amount;
                    $missing[$currency]['months'][] = $month;
                } else {
                    $sum = ($sum ?? 0.0) + $amount * $rate;
                }
                $list[] = ['currency' => $currency, 'amount' => $amount, 'rate' => $rate];
            }
            $total = $sum === null ? $total : ($total ?? 0.0) + $sum;
            $rows[] = [
                'month' => $month, 'total' => self::round($sum), 'partial' => $partial, 'amounts' => $list,
            ];
        }
        ksort($missing);

        return [
            'reference' => $reference, 'total' => self::round($total), 'missing' => array_values($missing),
            'rows'      => $rows,
        ];
    }

    /**
     * Taux saisi, en texte décimal exact : virgule ou point, plus grand que zéro, 10 décimales au plus.
     */
    public static function rate(string $value): ?string
    {
        $value = str_replace([' ', "\u{00A0}", "\u{202F}"], '', trim($value));
        if (preg_match('/^(\d{1,9})(?:[.,](\d{1,10}))?$/', $value, $m) !== 1) {
            return null;
        }
        $rate = (ltrim($m[1], '0') ?: '0') . '.' . str_pad($m[2] ?? '', self::DECIMALS, '0');

        return (float) $rate > 0.0 ? $rate : null;
    }

    /** Taux affiché sans zéros inutiles : 0.9200000000 donne 0.92. */
    public static function display(float|string $rate): string
    {
        $text = is_float($rate) ? number_format($rate, self::DECIMALS, '.', '') : $rate;

        return str_contains($text, '.') ? rtrim(rtrim($text, '0'), '.') : $text;
    }

    /**
     * Fichier CSV « month, currency, rate » et, si elle existe, « reference_currency », qui doit alors être
     * la devise de référence : un fichier dans l'autre sens est ainsi refusé. Tout ou rien.
     *
     * @return array{rates: list<array{month: string, currency: string, rate: string}>, errors: list<int>,
     *     header: bool} Numéros des lignes refusées ; header : colonnes obligatoires trouvées.
     */
    public static function parseCsv(string $content, string $reference): array
    {
        $content = str_starts_with($content, "\xEF\xBB\xBF") ? substr($content, 3) : $content;
        $lines = preg_split('/\r\n|\r|\n/', $content) ?: [];
        $first = (string) array_shift($lines);
        $counts = array_map(static fn (string $d): int => substr_count($first, $d), [';' => ';', "\t" => "\t"]);
        arsort($counts);
        $delimiter = max($counts) > 0 ? (string) array_key_first($counts) : ',';
        $cells = static fn (string $line): array => array_map(
            static fn (?string $cell): string => trim((string) $cell),
            str_getcsv($line, $delimiter, '"', '')
        );
        $columns = array_flip(array_map('strtolower', $cells($first)));
        if (!isset($columns['month'], $columns['currency'], $columns['rate'])) {
            return ['rates' => [], 'errors' => [], 'header' => false];
        }
        $rates = [];
        $errors = [];
        foreach ($lines as $index => $line) {
            if (trim($line) === '') {
                continue;
            }
            $row = $cells($line);
            $month = $row[$columns['month']] ?? '';
            $currency = RecommendationMath::currency($row[$columns['currency']] ?? '');
            $rate = self::rate($row[$columns['rate']] ?? '');
            $target = isset($columns['reference_currency'])
                ? strtoupper($row[$columns['reference_currency']] ?? '')
                : $reference;
            $key = $month . $currency;
            if (
                !UnitCostMath::isMonth($month) || $currency === '' || $currency === $reference || $rate === null
                || $target !== $reference || isset($rates[$key])
            ) {
                $errors[] = $index + 2;
                continue;
            }
            $rates[$key] = ['month' => $month, 'currency' => $currency, 'rate' => $rate];
        }

        return ['rates' => array_values($rates), 'errors' => $errors, 'header' => true];
    }

    private static function round(?float $amount): ?float
    {
        // + 0.0 : jamais « -0.00 ».
        return $amount === null ? null : round($amount, 2) + 0.0;
    }
}
