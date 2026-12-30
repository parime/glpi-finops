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

namespace GlpiPlugin\Finops\OpenCost;

use GlpiPlugin\Finops\Import\CsvCostParser;

/**
 * Additionne les allocations quotidiennes d'OpenCost par cluster, namespace et contrôleur. Fonctions
 * pures : aucune base. Le coût lu est totalCost, tel qu'OpenCost l'a calculé.
 *
 * @phpstan-type Item array{kind: string, cluster: string, namespace: string, controller_kind: string,
 *     controller: string, cost: float}
 */
final class AllocationReader
{
    public const KIND_WORKLOAD = 'workload';
    /** Capacité payée et non utilisée du cluster (__idle__). */
    public const KIND_IDLE = 'idle';
    /** Volumes et répartiteurs de charge rattachés à aucun pod (__unmounted__). */
    public const KIND_UNMOUNTED = 'unmounted';

    /** Noms réservés d'OpenCost (core/pkg/opencost/allocation.go). */
    public const IDLE = '__idle__';
    public const UNMOUNTED = '__unmounted__';
    public const UNALLOCATED = '__unallocated__';

    public const MAX_ITEMS = 20000;

    /**
     * @param list<array<mixed>> $sets Réponse d'OpenCostClient::dailyAllocations().
     * @return array{items: array<string, Item>, days: int, rejected: int}
     */
    public static function sum(array $sets): array
    {
        $items = [];
        $days = [];
        $rejected = 0;
        foreach ($sets as $index => $set) {
            foreach ($set as $name => $allocation) {
                $item = is_array($allocation) ? self::item((string) $name, $allocation) : null;
                if ($item === null) {
                    $rejected++;
                    continue;
                }
                $days[self::day($allocation) ?? 'set-' . $index] = true;
                $key = self::key($item);
                if (isset($items[$key])) {
                    $items[$key]['cost'] += $item['cost'];
                    continue;
                }
                $items[$key] = $item;
                if (count($items) > self::MAX_ITEMS) {
                    throw new OpenCostException(OpenCostException::R_TOO_MUCH);
                }
            }
        }

        return ['items' => $items, 'days' => count($days), 'rejected' => $rejected];
    }

    /**
     * @param Item $item
     */
    public static function key(array $item): string
    {
        return hash('sha256', implode("\x1F", [
            $item['kind'], $item['cluster'], $item['namespace'], $item['controller_kind'], $item['controller'],
        ]));
    }

    /**
     * Une allocation, ou null sans coût lisible (OpenCost écrit null pour un nombre incalculable) ou
     * avec un coût négatif.
     *
     * @param array<mixed> $allocation
     * @return Item|null
     */
    private static function item(string $name, array $allocation): ?array
    {
        $cost = $allocation['totalCost'] ?? null;
        if ((!is_int($cost) && !is_float($cost)) || $cost < 0) {
            return null;
        }
        $properties = is_array($allocation['properties'] ?? null) ? $allocation['properties'] : [];
        $item = [
            'kind'            => self::KIND_WORKLOAD,
            'cluster'         => self::text($properties, 'cluster', 255),
            'namespace'       => self::text($properties, 'namespace', 255),
            'controller_kind' => self::text($properties, 'controllerKind', 64),
            'controller'      => self::text($properties, 'controller', 255),
            'cost'            => (float) $cost,
        ];
        if (str_contains($name, self::IDLE)) {
            $item['kind'] = self::KIND_IDLE;
            $item['namespace'] = self::IDLE;
        } elseif ($item['namespace'] === self::UNMOUNTED) {
            $item['kind'] = self::KIND_UNMOUNTED;
        } elseif ($item['namespace'] === '') {
            // Sans namespace, seul un élément « non monté » est attendu.
            if (!str_contains($name, self::UNMOUNTED)) {
                return null;
            }
            $item['kind'] = self::KIND_UNMOUNTED;
            $item['namespace'] = self::UNMOUNTED;
        }
        if ($item['kind'] !== self::KIND_WORKLOAD) {
            $item['controller_kind'] = $item['controller'] = '';
        }

        return $item;
    }

    /**
     * @param array<mixed> $properties
     */
    private static function text(array $properties, string $field, int $max): string
    {
        $value = $properties[$field] ?? '';
        $value = is_string($value) ? CsvCostParser::clean($value, $max) : '';

        return $value === self::UNALLOCATED ? '' : $value;
    }

    /**
     * Jour de l'allocation, lu dans sa fenêtre.
     *
     * @param array<mixed> $allocation
     */
    private static function day(array $allocation): ?string
    {
        $window = $allocation['window'] ?? null;
        $start = is_array($window) ? ($window['start'] ?? null) : null;

        return is_string($start) && preg_match('/^\d{4}-\d{2}-\d{2}/', $start, $m) === 1 ? $m[0] : null;
    }
}
