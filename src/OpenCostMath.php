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
use GlpiPlugin\Finops\OpenCost\AllocationReader;

/**
 * Arithmétique des coûts Kubernetes (issue #131), sans base : coût inutilisé réparti ou non, partage
 * d'un montant déjà facturé, lignes de coût d'un mois. Un partage rend toujours le montant de départ.
 *
 * @phpstan-import-type Item from AllocationReader
 */
final class OpenCostMath
{
    public const PROVIDER = 'opencost';
    /** Étiquette qui porte le namespace, sur les lignes de coût et dans la répartition. */
    public const TAG = 'namespace';

    /** Les nœuds sont déjà dans les coûts importés : OpenCost les répartit, sans rien ajouter. */
    public const MODE_SPLIT = 'split';
    /** Le cluster n'est facturé nulle part ailleurs : ses coûts sont ajoutés. */
    public const MODE_COUNT = 'count';
    public const MODES = [self::MODE_SPLIT, self::MODE_COUNT];

    public const IDLE_SEPARATE = 'separate';
    public const IDLE_SHARED = 'shared';
    public const IDLE_MODES = [self::IDLE_SEPARATE, self::IDLE_SHARED];

    /**
     * Applique le choix du coût inutilisé : à part, ou réparti au prorata du coût de chaque élément.
     * Sans autre coût que l'inutilisé, il reste à part. Le total ne change pas.
     *
     * @param array<string, Item> $items
     * @return array<string, Item>
     */
    public static function withIdle(array $items, string $idleMode): array
    {
        if ($idleMode !== self::IDLE_SHARED) {
            return $items;
        }
        $idle = 0.0;
        $used = 0.0;
        foreach ($items as $item) {
            if ($item['kind'] === AllocationReader::KIND_IDLE) {
                $idle += $item['cost'];
            } else {
                $used += $item['cost'];
            }
        }
        if ($used <= 0) {
            return $items;
        }
        $shared = [];
        foreach ($items as $key => $item) {
            if ($item['kind'] !== AllocationReader::KIND_IDLE) {
                $shared[$key] = ['cost' => $item['cost'] * ($used + $idle) / $used] + $item;
            }
        }

        return $shared;
    }

    /**
     * Coût par namespace, tous contrôleurs confondus.
     *
     * @param array<string, Item> $items
     * @return array<string, array{kind: string, cluster: string, namespace: string, cost: float}>
     */
    public static function byNamespace(array $items): array
    {
        $rows = [];
        foreach ($items as $item) {
            $key = $item['cluster'] . "\x1F" . $item['namespace'];
            $rows[$key] ??= [
                'kind' => $item['kind'], 'cluster' => $item['cluster'], 'namespace' => $item['namespace'],
                'cost' => 0.0,
            ];
            $rows[$key]['cost'] += $item['cost'];
        }

        return $rows;
    }

    /**
     * Partage un montant au prorata de poids positifs ; la dernière part prend le reste, de sorte que
     * la somme des parts est le montant. Sans poids : aucune part.
     *
     * @param array<string, float> $weights
     * @return array<string, float>
     */
    public static function share(float $amount, array $weights): array
    {
        $weights = array_filter($weights, static fn (float $weight): bool => $weight > 0);
        $total = array_sum($weights);
        $last = array_key_last($weights);
        $parts = [];
        $left = $amount;
        foreach ($weights as $key => $weight) {
            $parts[$key] = $key === $last ? $left : $amount * $weight / $total;
            $left -= $parts[$key];
        }

        return $parts;
    }

    /**
     * Identifiant de la ressource d'un namespace : propre à la connexion, car OpenCost donne souvent
     * le même nom par défaut à tous les clusters. Finit par le namespace.
     */
    public static function resource(int $clusterId, string $cluster, string $namespace): string
    {
        $parts = ['opencost-' . $clusterId, CsvCostParser::clean($cluster, 120), CsvCostParser::clean($namespace, 100)];

        return implode('/', array_filter($parts, static fn (string $part): bool => $part !== ''));
    }

    /**
     * Clé d'une ligne de coût : une seule ligne par connexion, mois et élément.
     */
    public static function lineKey(int $clusterId, string $month, string $itemKey): string
    {
        return hash('sha256', self::PROVIDER . '|' . $clusterId . '|' . $month . '|' . $itemKey);
    }

    /**
     * Lignes de coût d'un mois terminé, au format commun de l'import : une par charge de travail.
     *
     * @param array<string, Item> $items
     * @return list<array<string, string>>
     */
    public static function costRows(
        array $items,
        string $idleMode,
        string $currency,
        string $name,
        int $clusterId,
        string $month
    ): array {
        $rows = [];
        foreach (self::withIdle($items, $idleMode) as $key => $item) {
            $cost = number_format(min($item['cost'], 1.0e12), 6, '.', '');
            if ((float) $cost <= 0) {
                continue;
            }
            $tags = [self::TAG => $item['namespace']];
            if ($item['controller'] !== '') {
                $tags['controller'] = ltrim($item['controller_kind'] . ':' . $item['controller'], ':');
            }
            $rows[] = [
                'usage_date'  => $month . '-01',
                'usage_month' => $month,
                'provider'    => self::PROVIDER,
                'account'     => CsvCostParser::clean($name),
                'service'     => $item['namespace'],
                'resource'    => $item['kind'] === AllocationReader::KIND_WORKLOAD
                    ? self::resource($clusterId, $item['cluster'], $item['namespace'])
                    : '',
                'cost'        => $cost,
                'currency'    => $currency,
                'tags'        => CsvCostParser::parseTags((string) json_encode($tags)),
                'source_key'  => self::lineKey($clusterId, $month, $key),
            ];
        }

        return $rows;
    }

    /**
     * Périodes à demander entre deux jours : sept jours au plus, sans jamais dépasser un mois.
     *
     * @return list<array{0: string, 1: string}> Début inclus, fin exclue.
     */
    public static function chunks(string $start, string $end): array
    {
        $chunks = [];
        while ($start < $end) {
            $next = min(
                (new \DateTimeImmutable($start))->modify('+7 days')->format('Y-m-d'),
                self::nextMonth(substr($start, 0, 7)),
                $end
            );
            $chunks[] = [$start, $next];
            $start = $next;
        }

        return $chunks;
    }

    /** Premier jour du mois qui suit. */
    public static function nextMonth(string $month): string
    {
        return (new \DateTimeImmutable($month . '-01'))->modify('+1 month')->format('Y-m-d');
    }

    /** Nom affiché d'un namespace, ou des deux éléments réservés d'OpenCost. */
    public static function label(string $namespace): string
    {
        return match ($namespace) {
            AllocationReader::IDLE      => __('Idle capacity', 'finops'),
            AllocationReader::UNMOUNTED => __('Volumes and load balancers without a pod', 'finops'),
            default                     => $namespace,
        };
    }
}
