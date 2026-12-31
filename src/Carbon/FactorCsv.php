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

namespace GlpiPlugin\Finops\Carbon;

use GlpiPlugin\Finops\Import\CsvCostParser;
use GlpiPlugin\Finops\RecommendationMath;

/**
 * Jeu de facteurs de l'administrateur, en CSV (issue #21) : « provider, service, region, currency, kg_per_unit ».
 * Un facteur est en kg CO2e par unité de monnaie dépensée. « * » comme fournisseur vaut pour tous, sauf le
 * matériel sur site (Providers::ON_PREMISES) ; service et région vides valent pour tous. Tout ou rien.
 *
 * @phpstan-type Factor array{provider: string, service: string, region: string, currency: string, kg: float}
 */
final class FactorCsv
{
    public const COLUMNS = ['provider', 'service', 'region', 'currency', 'kg_per_unit'];
    public const REQUIRED = ['provider', 'currency', 'kg_per_unit'];
    public const ANY = '*';
    public const MAX_FACTORS = 5000;
    private const MAX_KG = 1000000.0;

    /**
     * @return array{factors: list<Factor>, errors: list<int>, fatal: ?string, missing: list<string>}
     *     errors : numéros des lignes refusées.
     */
    public static function parse(string $content): array
    {
        $out = ['factors' => [], 'errors' => [], 'fatal' => null, 'missing' => []];
        [$content, $error] = CsvCostParser::checkText($content);
        if ($error !== null) {
            return ['fatal' => $error] + $out;
        }
        $lines = preg_split('/\r\n|\n|\r/', $content) ?: [];
        $first = (string) array_shift($lines);
        $delimiter = CsvCostParser::guessDelimiter($first);
        $cells = static fn (string $line): array => array_map(
            static fn (?string $cell): string => CsvCostParser::clean((string) $cell),
            str_getcsv($line, $delimiter, '"', '')
        );
        $columns = array_flip(array_map('strtolower', $cells($first)));
        $missing = array_values(array_diff(self::REQUIRED, array_keys($columns)));
        if ($missing !== [] || count($lines) > self::MAX_FACTORS) {
            $fatal = $missing === [] ? CsvCostParser::E_TOO_MANY_LINES : CsvCostParser::E_COLUMNS;

            return ['fatal' => $fatal, 'missing' => $missing] + $out;
        }
        $known = [];
        foreach ($lines as $index => $line) {
            if (trim($line) === '') {
                continue;
            }
            $row = $cells($line);
            $value = static fn (string $column): string => isset($columns[$column])
                ? ($row[$columns[$column]] ?? '')
                : '';
            $factor = [
                'provider' => $value('provider') === self::ANY ? self::ANY : Providers::name($value('provider')),
                'service'  => $value('service'),
                'region'   => $value('region'),
                'currency' => RecommendationMath::currency($value('currency')),
                'kg'       => self::kilos($value('kg_per_unit')),
            ];
            $key = strtolower(implode("\x1F", array_slice($factor, 0, 4)));
            if (
                $factor['provider'] === '' || $factor['currency'] === '' || $factor['kg'] === null
                || isset($known[$key])
            ) {
                $out['errors'][] = $index + 2;
                continue;
            }
            $known[$key] = true;
            $out['factors'][] = $factor;
        }

        return $out;
    }

    private static function kilos(string $value): ?float
    {
        $value = str_replace(',', '.', $value);
        if (preg_match('/^\d{1,7}(\.\d{1,10})?$/D', $value) !== 1 || (float) $value > self::MAX_KG) {
            return null;
        }

        return (float) $value;
    }

    /**
     * Facteur le plus précis pour un coût : le fournisseur l'emporte sur le service, puis sur la région ; à
     * précision égale, celui dans la monnaie du coût.
     *
     * @param list<Factor> $factors
     * @return Factor|null
     */
    public static function best(
        array $factors,
        string $provider,
        string $service,
        string $region,
        string $currency
    ): ?array {
        $best = null;
        $top = -1;
        foreach ($factors as $factor) {
            $any = $factor['provider'] === self::ANY;
            if (
                ($any ? in_array($provider, Providers::ON_PREMISES, true) : $factor['provider'] !== $provider)
                || ($factor['service'] !== '' && strcasecmp($factor['service'], $service) !== 0)
                || ($factor['region'] !== '' && strcasecmp(
                    Providers::region($provider, $factor['region']),
                    Providers::region($provider, $region)
                ) !== 0)
            ) {
                continue;
            }
            $score = ($any ? 0 : 8) + ($factor['service'] === '' ? 0 : 4) + ($factor['region'] === '' ? 0 : 2)
                + ($factor['currency'] === $currency ? 1 : 0);
            if ($score > $top) {
                [$best, $top] = [$factor, $score];
            }
        }

        return $best;
    }
}
