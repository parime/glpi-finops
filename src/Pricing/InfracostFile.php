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

namespace GlpiPlugin\Finops\Pricing;

use GlpiPlugin\Finops\Import\CsvCostParser;
use GlpiPlugin\Finops\RecommendationMath;

/**
 * Lecture d'un fichier JSON produit par Infracost (issue #170). Le plugin n'exécute pas Infracost et n'appelle aucun
 * de ses services : il lit le fichier déposé. Deux formats officiels :
 *
 * - « infracost breakdown --format json », version 0.2 (projects[].breakdown et .diff, monthlyCost des ressources) :
 *   https://github.com/infracost/infracost/blob/master/schema/infracost.schema.json
 *   exemple : cmd/infracost/testdata/breakdown_format_json/breakdown_format_json.golden du même dépôt ;
 * - « infracost scan --json », l'outil actuel (projects[].resources, coûts par composant) :
 *   https://www.infracost.io/docs/features/cli_commands/
 *   https://github.com/infracost/cli/blob/main/internal/format/json.go
 *
 * Les montants sont des textes décimaux. Un montant absent, un prix introuvable (priceNotFound) ou une quantité
 * inconnue (usage_unknown) ne vaut jamais zéro : la ligne est marquée incomplète ou sans prix. Les métadonnées
 * (auteur, dépôt, chemins) ne sont pas lues.
 *
 * @phpstan-type Row array{name: string, detail: string, price: float|null, partial: bool}
 */
final class InfracostFile
{
    /** Coût de toute l'infrastructure décrite, ou seulement ce que le changement ajoute et retire. */
    public const MODE_ALL = 'breakdown';
    public const MODE_CHANGE = 'diff';

    public const VERSION = '0.2';
    public const MAX_ROWS = 1000;
    private const MAX_DEPTH = 64;
    private const MAX_NESTING = 10;

    public const E_JSON = 'json';
    public const E_FORMAT = 'format';
    public const E_VERSION = 'version';
    public const E_CURRENCY = 'currency';
    public const E_NO_CHANGE = 'no_change';
    public const E_TOO_MANY = 'too_many';

    /**
     * @return array{error: string, currency: string, date: string, rows: list<Row>, free: int, unsupported: int}
     */
    public static function parse(string $content, string $mode): array
    {
        $data = json_decode($content, true, self::MAX_DEPTH);
        if (!is_array($data)) {
            return self::refused(self::E_JSON);
        }
        $projects = $data['projects'] ?? null;
        if (!is_array($projects) || $projects === []) {
            return self::refused(self::E_FORMAT);
        }
        $legacy = array_key_exists('version', $data);
        if ($legacy && $data['version'] !== self::VERSION) {
            return self::refused(self::E_VERSION);
        }
        $currency = RecommendationMath::currency($data['currency'] ?? '');
        if ($currency === '') {
            return self::refused(self::E_CURRENCY);
        }
        if (!$legacy && $mode === self::MODE_CHANGE) {
            return self::refused(self::E_NO_CHANGE);
        }
        $result = ['error' => '', 'currency' => $currency, 'date' => self::day($data['timeGenerated'] ?? null),
            'rows' => [], 'free' => 0,
            'unsupported' => $legacy ? self::count($data['summary']['totalUnsupportedResources'] ?? 0) : 0];
        foreach ($projects as $project) {
            $block = is_array($project) ? ($legacy ? $project[$mode] ?? null : $project) : null;
            $resources = is_array($block) ? $block['resources'] ?? null : null;
            if (!is_array($resources)) {
                return self::refused(self::E_FORMAT);
            }
            $label = count($projects) > 1 ? self::text($project[$legacy ? 'name' : 'project_name'] ?? '') : '';
            foreach ($resources as $resource) {
                if (!is_array($resource) || self::text($resource['name'] ?? '') === '') {
                    return self::refused(self::E_FORMAT);
                }
                self::add($result, $resource, $label, $legacy);
                if (count($result['rows']) > self::MAX_ROWS) {
                    return self::refused(self::E_TOO_MANY);
                }
            }
        }

        return $result;
    }

    /**
     * @param array{rows: list<Row>, free: int, unsupported: int, ...} $result
     * @param array<mixed> $resource
     */
    private static function add(array &$result, array $resource, string $project, bool $legacy): void
    {
        if (!$legacy && ($resource['is_supported'] ?? true) === false) {
            $result['unsupported']++;

            return;
        }
        [$sum, $partial] = $legacy ? [self::amount($resource['monthlyCost'] ?? null), self::legacyPartial($resource)]
            : self::components($resource);
        if (!$partial && $sum !== null && abs($sum) < 0.0000005) {
            $result['free']++;

            return;
        }
        // Rien de chiffré et un prix qui manque : prix inconnu, pas une ligne à zéro.
        $price = $sum === null || ($partial && $sum === 0.0) ? null : $sum;
        $type = self::text($resource[$legacy ? 'resourceType' : 'type'] ?? '');
        $result['rows'][] = [
            'name'    => self::text($resource['name']),
            'detail'  => CsvCostParser::clean(implode(' - ', array_filter([$type, $project]))),
            'price'   => $price,
            'partial' => $partial && $price !== null,
        ];
    }

    /**
     * Format 0.2 : un composant au moins, sous-ressources comprises, est-il sans prix ou sans coût ?
     *
     * @param array<mixed> $resource
     */
    private static function legacyPartial(array $resource, int $level = 0): bool
    {
        foreach (self::items($resource, 'costComponents') as $component) {
            $missing = ($component['priceNotFound'] ?? false) === true;
            if ($missing || self::amount($component['monthlyCost'] ?? null) === null) {
                return true;
            }
        }
        foreach ($level < self::MAX_NESTING ? self::items($resource, 'subresources') : [] as $child) {
            if (self::legacyPartial($child, $level + 1)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Format de « scan » : somme des composants de la ressource et de ses sous-ressources, comme le fait l'outil
     * (fonction resourceMonthlyCost).
     *
     * @param array<mixed> $resource
     * @return array{0: float, 1: bool} Coût connu, et vrai si un composant n'en a pas.
     */
    private static function components(array $resource, int $level = 0): array
    {
        $sum = 0.0;
        $partial = false;
        foreach (self::items($resource, 'cost_components') as $component) {
            $cost = self::amount($component['total_monthly_cost'] ?? null);
            $partial = $partial || $cost === null || ($component['usage_unknown'] ?? false) === true;
            $sum += (float) $cost;
        }
        foreach ($level < self::MAX_NESTING ? self::items($resource, 'subresources') : [] as $child) {
            [$cost, $missing] = self::components($child, $level + 1);
            $sum += $cost;
            $partial = $partial || $missing;
        }

        return [$sum, $partial];
    }

    /**
     * @param array<mixed> $resource
     * @return list<array<mixed>>
     */
    private static function items(array $resource, string $key): array
    {
        return array_values(array_filter(is_array($resource[$key] ?? null) ? $resource[$key] : [], is_array(...)));
    }

    /** Montant en texte décimal ; null s'il est absent ou illisible. */
    private static function amount(mixed $value): ?float
    {
        if (!is_string($value) || preg_match('/^-?\d{1,13}(\.\d+)?$/D', $value) !== 1) {
            return null;
        }

        return abs((float) $value) <= CsvCostParser::MAX_AMOUNT ? (float) $value : null;
    }

    private static function count(mixed $value): int
    {
        return is_int($value) ? max(0, $value) : 0;
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? CsvCostParser::clean($value) : '';
    }

    private static function day(mixed $value): string
    {
        return is_string($value) && preg_match('/^(\d{4})-(\d{2})-(\d{2})T/', $value, $m) === 1
            && checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? substr($value, 0, 10) : '';
    }

    /**
     * @return array{error: string, currency: string, date: string, rows: list<Row>, free: int, unsupported: int}
     */
    private static function refused(string $error): array
    {
        return ['error' => $error, 'currency' => '', 'date' => '', 'rows' => [], 'free' => 0, 'unsupported' => 0];
    }

    public static function errorLabel(string $error): string
    {
        return match ($error) {
            self::E_JSON      => __('This file is not readable JSON.', 'finops'),
            self::E_VERSION   => sprintf(
                __('This version of the Infracost format is not supported: version %s is expected.', 'finops'),
                self::VERSION
            ),
            self::E_CURRENCY  => __('The file does not say its currency.', 'finops'),
            self::E_NO_CHANGE => __(
                'This file holds no comparison with the current state: choose the whole infrastructure.',
                'finops'
            ),
            self::E_TOO_MANY  => sprintf(__('Too many resources: %d at most.', 'finops'), self::MAX_ROWS),
            default           => __('This file does not have the structure of an Infracost JSON output.', 'finops'),
        };
    }
}
