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

use GlpiPlugin\Finops\Import\CsvCostParser;
use Normalizer;

/**
 * Règles des étiquettes virtuelles (issue #168), sans base de données : lecture du formulaire,
 * contrôle, et valeur d'une étiquette virtuelle pour une ligne de coût. Une règle a une à trois
 * conditions, toutes vraies, sur un champ et un opérateur choisis dans une liste ; la première règle
 * qui convient l'emporte. Ni expression régulière, ni SQL : seulement des comparaisons de textes
 * bornés, sans tenir compte de la casse ni des accents (comme les regroupements de la base).
 *
 * @phpstan-type Condition array{field: string, key: string, operator: string, values: list<string>}
 * @phpstan-type Rule array{conditions: list<Condition>, mode: string, value: string}
 * @phpstan-type Definition array{name: string, fallback: string, default_value: string, rules: list<Rule>}
 * @phpstan-type FormRow array{position: string, conditions: list<array{field: string, key: string,
 *     operator: string, value: string}>, mode: string, value: string}
 */
final class VirtualTagMath
{
    public const FIELD_TAG = 'tag';
    public const FIELD_RESOURCE = 'resource';
    public const FIELD_REGION = 'region';
    public const FIELD_ASSET = 'asset';
    public const FIELD_ASSET_GROUP = 'asset_group';
    public const FIELD_ASSET_LOCATION = 'asset_location';
    /** Champs lus sur l'actif de GLPI rattaché à la ressource. */
    public const ASSET_FIELDS = [self::FIELD_ASSET, self::FIELD_ASSET_GROUP, self::FIELD_ASSET_LOCATION];
    public const FIELDS = [
        'provider', 'account', 'service', self::FIELD_REGION, self::FIELD_RESOURCE, self::FIELD_TAG,
        ...self::ASSET_FIELDS,
    ];

    public const OPERATOR_IS = 'is';
    public const OPERATOR_CONTAINS = 'contains';
    public const OPERATOR_STARTS = 'starts';
    public const OPERATOR_ENDS = 'ends';
    public const OPERATOR_EMPTY = 'empty';
    public const OPERATOR_FILLED = 'filled';
    public const OPERATORS = [
        self::OPERATOR_IS, self::OPERATOR_CONTAINS, self::OPERATOR_STARTS, self::OPERATOR_ENDS,
        self::OPERATOR_EMPTY, self::OPERATOR_FILLED,
    ];
    /** Opérateurs sans valeur à comparer. */
    public const OPERATORS_ALONE = [self::OPERATOR_EMPTY, self::OPERATOR_FILLED];

    /** Valeur donnée par une règle : un texte, ou celle d'une étiquette du fournisseur. */
    public const MODE_FIXED = 'fixed';
    public const MODE_TAG = 'tag';
    public const MODES = [self::MODE_FIXED, self::MODE_TAG];

    /** Sans règle qui convient : non réparti, étiquette du fournisseur de même nom, ou valeur par défaut. */
    public const FALLBACK_NONE = 'none';
    public const FALLBACK_PROVIDER = 'provider';
    public const FALLBACK_DEFAULT = 'default';
    public const FALLBACKS = [self::FALLBACK_NONE, self::FALLBACK_PROVIDER, self::FALLBACK_DEFAULT];

    public const MAX_RULES = 30;
    public const MAX_CONDITIONS = 3;
    public const MAX_VALUES = 20;
    /** Longueur du champ des valeurs d'une condition (plusieurs valeurs séparées par « ; »). */
    public const MAX_INPUT = 1000;

    public const E_TOO_MANY_RULES = 'too_many_rules';
    public const E_TOO_MANY_VALUES = 'too_many_values';
    public const E_NO_CONDITION = 'no_condition';
    public const E_NO_KEY = 'no_key';
    public const E_NO_VALUE = 'no_value';
    public const E_NO_RESULT = 'no_result';
    public const E_NO_RULE = 'no_rule';

    /**
     * Lignes du formulaire ramenées à une forme fixe, faites de textes seulement.
     *
     * @return list<FormRow>
     */
    public static function rows(mixed $input): array
    {
        $text = static fn (mixed $value, int $max = 255): string => is_scalar($value)
            ? CsvCostParser::clean(mb_scrub((string) $value), $max)
            : '';
        $rows = [];
        foreach (is_array($input) ? array_slice($input, 0, self::MAX_RULES * 2) : [] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $conditions = [];
            $posted = is_array($row['conditions'] ?? null) ? array_values($row['conditions']) : [];
            for ($i = 0; $i < self::MAX_CONDITIONS; $i++) {
                $condition = is_array($posted[$i] ?? null) ? $posted[$i] : [];
                $conditions[] = [
                    'field'    => $text($condition['field'] ?? ''),
                    'key'      => $text($condition['key'] ?? '', CsvCostParser::MAX_TAG_LENGTH),
                    'operator' => $text($condition['operator'] ?? ''),
                    'value'    => $text($condition['value'] ?? '', self::MAX_INPUT),
                ];
            }
            $rows[] = [
                'position'   => $text($row['position'] ?? '', 10),
                'conditions' => $conditions,
                'mode'       => $text($row['mode'] ?? ''),
                'value'      => $text($row['value'] ?? '', CsvCostParser::MAX_TAG_LENGTH),
            ];
        }

        return $rows;
    }

    /**
     * Règles d'un formulaire, dans l'ordre des positions ; une ligne entièrement vide est ignorée.
     *
     * @param list<FormRow> $rows
     * @return array{rules: list<Rule>, error: string, line: int} Code d'erreur vide si tout est lisible.
     */
    public static function parse(array $rows): array
    {
        $refuse = static fn (string $error, int $line): array => ['rules' => [], 'error' => $error, 'line' => $line];
        $order = array_keys($rows);
        usort($order, static fn (int $a, int $b): int => [self::position($rows[$a]), $a]
            <=> [self::position($rows[$b]), $b]);
        $rules = [];
        foreach ($order as $index) {
            $row = $rows[$index];
            $conditions = [];
            foreach ($row['conditions'] as $posted) {
                if (!in_array($posted['field'], self::FIELDS, true)) {
                    continue;
                }
                $condition = self::condition($posted);
                if (is_string($condition)) {
                    return $refuse($condition, count($rules) + 1);
                }
                $conditions[] = $condition;
            }
            if ($conditions === [] && $row['value'] === '') {
                continue;
            }
            $error = match (true) {
                $conditions === []                => self::E_NO_CONDITION,
                $row['value'] === ''              => self::E_NO_RESULT,
                count($rules) >= self::MAX_RULES  => self::E_TOO_MANY_RULES,
                default                           => '',
            };
            if ($error !== '') {
                return $refuse($error, count($rules) + 1);
            }
            $rules[] = [
                'conditions' => $conditions,
                'mode'       => in_array($row['mode'], self::MODES, true) ? $row['mode'] : self::MODE_FIXED,
                'value'      => $row['value'],
            ];
        }

        return $rules === [] ? $refuse(self::E_NO_RULE, 0) : ['rules' => $rules, 'error' => '', 'line' => 0];
    }

    /**
     * @param array{field: string, key: string, operator: string, value: string} $posted
     * @return Condition|string Condition lue, ou code d'erreur.
     */
    private static function condition(array $posted): array|string
    {
        $isTag = $posted['field'] === self::FIELD_TAG;
        if ($isTag && $posted['key'] === '') {
            return self::E_NO_KEY;
        }
        $operator = in_array($posted['operator'], self::OPERATORS, true) ? $posted['operator'] : self::OPERATOR_IS;
        $values = [];
        if (!in_array($operator, self::OPERATORS_ALONE, true)) {
            foreach (explode(';', $posted['value']) as $value) {
                if (trim($value) !== '') {
                    $values[self::fold($value)] = trim($value);
                }
            }
            if ($values === []) {
                return self::E_NO_VALUE;
            }
            if (count($values) > self::MAX_VALUES) {
                return self::E_TOO_MANY_VALUES;
            }
        }

        return [
            'field'    => $posted['field'],
            'key'      => $isTag ? $posted['key'] : '',
            'operator' => $operator,
            'values'   => array_values($values),
        ];
    }

    /**
     * @param FormRow $row
     */
    private static function position(array $row): float
    {
        return is_numeric($row['position']) ? (float) $row['position'] : (float) PHP_INT_MAX;
    }

    /**
     * Règles enregistrées remises en lignes de formulaire, de 10 en 10.
     *
     * @param list<Rule> $rules
     * @return list<FormRow>
     */
    public static function toRows(array $rules): array
    {
        $rows = [];
        foreach ($rules as $index => $rule) {
            $rows[] = [
                'position'   => (string) (($index + 1) * 10),
                'conditions' => array_map(static fn (array $condition): array => [
                    'field'    => $condition['field'],
                    'key'      => $condition['key'],
                    'operator' => $condition['operator'],
                    'value'    => implode('; ', $condition['values']),
                ], $rule['conditions']),
                'mode'       => $rule['mode'],
                'value'      => $rule['value'],
            ];
        }

        return self::rows($rows);
    }

    /**
     * Règles enregistrées en JSON, contrôlées comme un formulaire ; illisibles : aucune.
     *
     * @return list<Rule>
     */
    public static function decode(?string $json): array
    {
        $decoded = json_decode((string) $json, true, 8);
        $rows = [];
        foreach (is_array($decoded) ? $decoded : [] as $rule) {
            $conditions = [];
            foreach (is_array($rule['conditions'] ?? null) ? $rule['conditions'] : [] as $condition) {
                $values = is_array($condition['values'] ?? null) ? $condition['values'] : [];
                $conditions[] = ['value' => implode(';', array_filter($values, 'is_string'))]
                    + (is_array($condition) ? $condition : []);
            }
            $rows[] = ['conditions' => $conditions, 'mode' => $rule['mode'] ?? '', 'value' => $rule['value'] ?? ''];
        }

        return self::parse(self::rows($rows))['rules'];
    }

    /** Texte comparé sans la casse, les accents ni les espaces autour. */
    public static function fold(string $value): string
    {
        if (preg_match('/[^\x00-\x7F]/', $value) === 1 && class_exists(Normalizer::class)) {
            $decomposed = Normalizer::normalize($value, Normalizer::FORM_D);
            $value = $decomposed === false ? $value : (string) preg_replace('/\p{Mn}+/u', '', $decomposed);
        }

        return mb_strtolower(trim($value));
    }

    /**
     * La définition lit-elle l'un de ces champs ?
     *
     * @param Definition $definition
     * @param list<string> $fields
     */
    public static function uses(array $definition, array $fields): bool
    {
        foreach ($definition['rules'] as $rule) {
            foreach ($rule['conditions'] as $condition) {
                if (in_array($condition['field'], $fields, true)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Valeur de l'étiquette virtuelle pour une ligne, et ce qui l'a donnée : numéro de la règle (à
     * partir de 0), self::FALLBACK_DEFAULT, self::FALLBACK_PROVIDER ou self::FALLBACK_NONE (non
     * réparti, valeur vide).
     *
     * @param Definition $definition
     * @param array<string, mixed> $line Ligne de coût (provider, account, service, region, resource).
     * @param array<string, string> $tags Étiquettes du fournisseur.
     * @param array<string, list<string>> $asset Champs de l'actif rattaché (ASSET_FIELDS).
     * @return array{value: string, source: int|string}
     */
    public static function resolve(array $definition, array $line, array $tags, array $asset): array
    {
        foreach ($definition['rules'] as $index => $rule) {
            foreach ($rule['conditions'] as $condition) {
                $field = $condition['field'];
                $actual = match (true) {
                    $field === self::FIELD_TAG                  => [TagPolicy::value($tags, $condition['key'])],
                    in_array($field, self::ASSET_FIELDS, true) => $asset[$field] ?? [],
                    default                                     => [(string) ($line[$field] ?? '')],
                };
                if (!self::matches($condition, $actual)) {
                    continue 2;
                }
            }
            $value = $rule['mode'] === self::MODE_TAG ? TagPolicy::value($tags, $rule['value']) : $rule['value'];
            if ($value !== '') {
                return ['value' => $value, 'source' => $index];
            }
        }
        if ($definition['fallback'] === self::FALLBACK_DEFAULT && $definition['default_value'] !== '') {
            return ['value' => $definition['default_value'], 'source' => self::FALLBACK_DEFAULT];
        }
        if ($definition['fallback'] === self::FALLBACK_PROVIDER) {
            $value = TagPolicy::value($tags, $definition['name']);
            if ($value !== '') {
                return ['value' => $value, 'source' => self::FALLBACK_PROVIDER];
            }
        }

        return ['value' => '', 'source' => self::FALLBACK_NONE];
    }

    /**
     * @param Condition $condition
     * @param list<string> $actual Valeurs portées par la ligne (plusieurs groupes possibles).
     */
    private static function matches(array $condition, array $actual): bool
    {
        $actual = array_filter(array_map(self::fold(...), $actual), static fn (string $v): bool => $v !== '');
        if (in_array($condition['operator'], self::OPERATORS_ALONE, true)) {
            return ($actual === []) === ($condition['operator'] === self::OPERATOR_EMPTY);
        }
        foreach ($condition['values'] as $expected) {
            $expected = self::fold($expected);
            foreach ($actual as $value) {
                $found = match ($condition['operator']) {
                    self::OPERATOR_CONTAINS => str_contains($value, $expected),
                    self::OPERATOR_STARTS   => str_starts_with($value, $expected),
                    self::OPERATOR_ENDS     => str_ends_with($value, $expected),
                    default                 => $value === $expected,
                };
                if ($found) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Étiquettes d'une ligne où l'étiquette virtuelle remplace celle du fournisseur de même nom.
     *
     * @param array<string, string> $tags
     * @return array<string, string>
     */
    public static function replace(array $tags, string $name, string $value): array
    {
        $key = mb_strtolower($name);
        foreach (array_keys($tags) as $existing) {
            if (mb_strtolower((string) $existing) === $key) {
                unset($tags[$existing]);
            }
        }
        if ($value !== '') {
            $tags[$name] = $value;
        }

        return $tags;
    }
}
