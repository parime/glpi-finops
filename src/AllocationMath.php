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

/**
 * Arithmétique de la répartition des coûts (issue #7), sans base de données : axe de répartition
 * d'une ligne de coût (entité, centre de coût, étiquette, service, fournisseur, compte), appartenance
 * d'une ligne aux coûts partagés, clé de répartition manuelle en pourcentages, et répartition des
 * coûts partagés entre les destinataires (directe, au prorata des coûts directs, à parts égales ou
 * selon la clé manuelle). Le reste non réparti est toujours rendu : il reste visible.
 */
final class AllocationMath
{
    /** Axes de répartition (destinataires du relevé). */
    public const DIMENSION_ENTITY = 'entity';
    public const DIMENSION_COST_CENTER = 'cost_center';
    public const DIMENSION_TAG = 'tag';
    public const DIMENSION_SERVICE = 'service';
    public const DIMENSION_PROVIDER = 'provider';
    public const DIMENSION_ACCOUNT = 'account';
    public const DIMENSIONS = [
        self::DIMENSION_ENTITY, self::DIMENSION_COST_CENTER, self::DIMENSION_TAG,
        self::DIMENSION_SERVICE, self::DIMENSION_PROVIDER, self::DIMENSION_ACCOUNT,
    ];

    /** Règles de répartition des coûts partagés. */
    public const METHOD_DIRECT = 'direct';
    public const METHOD_PROPORTIONAL = 'proportional';
    public const METHOD_EVEN = 'even';
    public const METHOD_FIXED = 'fixed';
    public const METHODS = [self::METHOD_DIRECT, self::METHOD_PROPORTIONAL, self::METHOD_EVEN, self::METHOD_FIXED];

    /** Coûts partagés : aucune portée en plus des coûts non affectés, ou une portée comme les budgets. */
    public const SHARED_NONE = 'none';
    public const SHARED_SCOPES = [
        self::SHARED_NONE, CostBudget::SCOPE_PROVIDER, CostBudget::SCOPE_ACCOUNT, self::DIMENSION_SERVICE,
        CostBudget::SCOPE_COST_CENTER, CostBudget::SCOPE_TAG,
    ];

    public const MAX_KEYS = 100;
    private const PRECISION = 4;

    /**
     * Valeur d'une ligne de coût sur un axe ; '' quand la ligne ne porte pas la valeur (coût non
     * affecté). L'axe entité rend l'identifiant de l'entité.
     *
     * @param array<string, mixed> $line Ligne de coût (entities_id, provider, account, service, tags).
     */
    public static function dimensionValue(array $line, string $dimension, string $tagKey): string
    {
        return match ($dimension) {
            self::DIMENSION_ENTITY      => (string) (int) ($line['entities_id'] ?? 0),
            self::DIMENSION_SERVICE     => trim((string) ($line['service'] ?? '')),
            self::DIMENSION_PROVIDER    => trim((string) ($line['provider'] ?? '')),
            self::DIMENSION_ACCOUNT     => trim((string) ($line['account'] ?? '')),
            self::DIMENSION_COST_CENTER,
            self::DIMENSION_TAG         => trim(TagPolicy::value(
                TagPolicy::decode(isset($line['tags']) ? (string) $line['tags'] : null),
                trim($tagKey)
            )),
            default                     => '',
        };
    }

    /**
     * Clé de regroupement d'une valeur : sans la casse ni les espaces autour (CC2 et cc2 sont le même
     * centre de coût, comme pour les budgets).
     */
    public static function groupKey(string $value): string
    {
        return mb_strtolower(trim($value));
    }

    /**
     * La ligne fait-elle partie des coûts partagés désignés par la portée (mêmes portées que les
     * budgets, plus le service) ? Fournisseur, compte et service comparés exactement, centre de coût
     * et étiquette sans la casse.
     *
     * @param array<string, mixed> $line
     */
    public static function matchesShared(array $line, string $scope, string $value, string $costCenterTag): bool
    {
        $value = trim($value);
        if ($scope === self::SHARED_NONE || $value === '') {
            return false;
        }

        return match ($scope) {
            CostBudget::SCOPE_PROVIDER    => (string) ($line['provider'] ?? '') === $value,
            CostBudget::SCOPE_ACCOUNT     => (string) ($line['account'] ?? '') === $value,
            self::DIMENSION_SERVICE       => (string) ($line['service'] ?? '') === $value,
            CostBudget::SCOPE_COST_CENTER => self::groupKey(
                self::dimensionValue($line, self::DIMENSION_COST_CENTER, $costCenterTag)
            ) === self::groupKey($value),
            CostBudget::SCOPE_TAG         => self::matchesTag($line, $value),
            default                       => false,
        };
    }

    /**
     * @param array<string, mixed> $line
     */
    private static function matchesTag(array $line, string $value): bool
    {
        [$key, $expected] = array_pad(explode('=', $value, 2), 2, '');
        if (trim($key) === '') {
            return false;
        }

        return self::groupKey(self::dimensionValue($line, self::DIMENSION_TAG, $key)) === self::groupKey($expected);
    }

    /**
     * Clé de répartition manuelle : une part par ligne (ou séparée par des points-virgules), écrite
     * « destinataire=pourcentage » (CC-MKT=60). Destinataires regroupés sans la casse, pourcentages
     * positifs. Null si une ligne est illisible ou si le total dépasse 100 %.
     *
     * @return array<string, array{label: string, percent: float}>|null
     */
    public static function parseKeys(string $text): ?array
    {
        $keys = [];
        $total = 0.0;
        foreach (preg_split('/[;\r\n]+/', $text) ?: [] as $entry) {
            if (trim($entry) === '') {
                continue;
            }
            $position = strrpos($entry, '=');
            if ($position === false) {
                return null;
            }
            $label = CsvCostParser::clean(substr($entry, 0, $position));
            $percent = str_replace([' ', ',', '%'], ['', '.', ''], substr($entry, $position + 1));
            if ($label === '' || !is_numeric($percent) || (float) $percent <= 0) {
                return null;
            }
            $group = self::groupKey($label);
            $keys[$group] = [
                'label'   => $keys[$group]['label'] ?? $label,
                'percent' => round(($keys[$group]['percent'] ?? 0.0) + (float) $percent, 4),
            ];
            $total += (float) $percent;
            if (count($keys) > self::MAX_KEYS || $total > 100.0001) {
                return null;
            }
        }

        return $keys;
    }

    /**
     * Clé de répartition remise en texte, une part par ligne.
     *
     * @param array<string, array{label: string, percent: float}> $keys
     */
    public static function formatKeys(array $keys): string
    {
        $lines = [];
        foreach ($keys as $key) {
            $lines[] = $key['label'] . '=' . rtrim(rtrim(number_format($key['percent'], 4, '.', ''), '0'), '.');
        }

        return implode("\n", $lines);
    }

    /**
     * Répartit les coûts partagés entre les destinataires, selon la règle :
     * - directe : chaque destinataire garde ses coûts directs, les coûts partagés restent non répartis ;
     * - au prorata : au prorata des coûts directs positifs de chaque destinataire ;
     * - à parts égales : entre les destinataires qui ont des coûts directs ;
     * - clé manuelle : selon les pourcentages ; un destinataire de la clé sans coût direct reçoit sa
     *   part, la part non couverte par la clé (total sous 100 %) reste non répartie.
     * Les montants sont arrondis à 4 décimales ; l'écart d'arrondi va à la plus grande part, de
     * sorte que la somme des parts plus le non réparti égale toujours le coût partagé.
     *
     * @param array<string, float> $direct Coûts directs par destinataire (clé de regroupement).
     * @param array<string, array{label: string, percent: float}> $keys Clé manuelle (METHOD_FIXED).
     * @return array{rows: array<string, array{direct: float, shared: float, total: float}>, unallocated: float}
     */
    public static function allocate(array $direct, float $shared, string $method, array $keys = []): array
    {
        $rows = [];
        foreach ($direct as $key => $amount) {
            $rows[(string) $key] = ['direct' => round($amount, self::PRECISION), 'shared' => 0.0, 'total' => 0.0];
        }
        $weights = [];
        switch ($method) {
            case self::METHOD_PROPORTIONAL:
                foreach ($direct as $key => $amount) {
                    if ($amount > 0) {
                        $weights[(string) $key] = $amount;
                    }
                }
                break;
            case self::METHOD_EVEN:
                foreach (array_keys($direct) as $key) {
                    $weights[(string) $key] = 1.0;
                }
                break;
            case self::METHOD_FIXED:
                foreach ($keys as $key => $entry) {
                    $weights[(string) $key] = $entry['percent'];
                    $rows[(string) $key] ??= ['direct' => 0.0, 'shared' => 0.0, 'total' => 0.0];
                }
                break;
        }
        $sum = array_sum($weights);
        $distributed = 0.0;
        if ($shared != 0.0 && $sum > 0) {
            // Clé manuelle : les pourcentages portent sur le coût partagé entier (100 % au plus) ;
            // sinon les poids sont relatifs et tout est réparti.
            $base = $method === self::METHOD_FIXED ? 100.0 : $sum;
            $target = $method === self::METHOD_FIXED
                ? round($shared * min(100.0, $sum) / 100, self::PRECISION)
                : $shared;
            $largest = null;
            foreach ($weights as $key => $weight) {
                $part = round($shared * $weight / $base, self::PRECISION);
                $rows[$key]['shared'] = $part;
                $distributed += $part;
                if ($largest === null || abs($part) > abs($rows[$largest]['shared'])) {
                    $largest = $key;
                }
            }
            $gap = round($target - $distributed, self::PRECISION);
            if ($largest !== null && $gap != 0.0) {
                $rows[$largest]['shared'] = round($rows[$largest]['shared'] + $gap, self::PRECISION);
                $distributed = $target;
            }
        }
        foreach ($rows as $key => $row) {
            $rows[$key]['total'] = round($row['direct'] + $row['shared'], self::PRECISION);
        }

        return ['rows' => $rows, 'unallocated' => round($shared - $distributed, self::PRECISION)];
    }

    /**
     * Part d'un montant dans un total, en pourcentage à une décimale (0 sans total positif).
     */
    public static function share(float $amount, float $total): float
    {
        return $total > 0 ? round($amount / $total * 100, 1) : 0.0;
    }

    /**
     * Mois saisi (AAAA-MM) ou valeur par défaut.
     */
    public static function month(mixed $value, string $default): string
    {
        $value = is_string($value) ? trim($value) : '';
        if (preg_match('/^(\d{4})-(\d{2})$/', $value, $m) === 1 && (int) $m[2] >= 1 && (int) $m[2] <= 12) {
            return $value;
        }

        return $default;
    }

    /**
     * Cellule de CSV sans formule : une valeur qui commence par =, +, -, @, tabulation ou retour
     * chariot est préfixée d'une apostrophe (injection de formules dans un tableur). Même règle que
     * l'export comptable (AccountingCsv::cell).
     */
    public static function csvCell(string $value): string
    {
        return AccountingCsv::cell($value);
    }
}
