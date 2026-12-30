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

use GlpiPlugin\Finops\Install\CostTables;
use Session;

/**
 * Conteneurs d'un service métier (issue #16) : quand le coût des nœuds d'un cluster Kubernetes est réparti
 * entre ses namespaces (issue #131), la part d'un namespace rattaché à un élément de GLPI revient à cet
 * élément et quitte le nœud, pour ne pas être comptée deux fois. Le total ne change jamais.
 *
 * Amounts : élément « type:identifiant » => monnaie => mois => montant.
 *
 * @phpstan-type Amounts array<string, array<string, array<string, float>>>
 */
final class ServiceContainers
{
    /**
     * Entités de la session seulement. « shares » : à ajouter à l'élément du namespace ; « moved » : à
     * retirer de l'élément du nœud, s'il en a un.
     *
     * @return array{shares: Amounts, moved: Amounts}
     */
    public static function forPeriod(string $from, string $to): array
    {
        global $DB;

        $out = ['shares' => [], 'moved' => []];
        $split = OpenCostSplit::forPeriod($from, $to);
        [$entities, $elements] = $split->isActive() ? self::elements() : [[], []];
        if ($entities === []) {
            return $out;
        }
        $columns = [
            'entities_id', 'usage_month', 'currency', 'provider', 'account', 'service', 'tags', 'resource',
        ];
        $iterator = $DB->request([
            'SELECT'  => [...$columns, 'SUM' => 'cost AS total'],
            'FROM'    => CostTables::LINES,
            'WHERE'   => [
                'entities_id' => $entities,
                ['usage_month' => ['>=', $from]],
                ['usage_month' => ['<=', $to]],
            ],
            'GROUPBY' => $columns,
        ]);
        foreach ($iterator as $line) {
            $currency = (string) $line['currency'];
            $month = (string) $line['usage_month'];
            $node = $elements[self::key((int) $line['entities_id'], $line['provider'], $line['resource'])] ?? null;
            foreach ($split->parts($line) as $part) {
                [$cluster, $namespace] = explode("\x1F", $part['key'], 2);
                $element = $elements[self::key(
                    (int) $line['entities_id'],
                    OpenCostMath::PROVIDER,
                    OpenCostMath::resource($part['cluster'], $cluster, $namespace)
                )] ?? null;
                if ($element === null) {
                    continue;
                }
                $out['shares'][$element][$currency][$month] =
                    ($out['shares'][$element][$currency][$month] ?? 0.0) + $part['total'];
                if ($node !== null) {
                    $out['moved'][$node][$currency][$month] =
                        ($out['moved'][$node][$currency][$month] ?? 0.0) + $part['total'];
                }
            }
        }

        return $out;
    }

    /**
     * Élément rattaché à chaque ressource, dans les entités de la session qui ont un namespace rattaché.
     *
     * @return array{list<int>, array<string, string>}
     */
    private static function elements(): array
    {
        global $DB;

        $entities = [];
        $iterator = $DB->request([
            'SELECT'   => 'entities_id',
            'DISTINCT' => true,
            'FROM'     => CostTables::RESOURCES,
            'WHERE'    => ['provider' => OpenCostMath::PROVIDER, 'items_id' => ['>', 0]],
        ]);
        foreach ($iterator as $row) {
            if (Session::haveAccessToEntity((int) $row['entities_id'])) {
                $entities[] = (int) $row['entities_id'];
            }
        }
        $elements = [];
        $iterator = $entities === [] ? [] : $DB->request([
            'SELECT' => ['entities_id', 'provider', 'resource', 'itemtype', 'items_id'],
            'FROM'   => CostTables::RESOURCES,
            'WHERE'  => ['entities_id' => $entities, 'items_id' => ['>', 0]],
        ]);
        foreach ($iterator as $row) {
            $elements[self::key((int) $row['entities_id'], $row['provider'], $row['resource'])] =
                $row['itemtype'] . ':' . $row['items_id'];
        }

        return [$entities, $elements];
    }

    private static function key(int $entity, string $provider, string $resource): string
    {
        return $entity . "\x1F" . mb_strtolower($provider . "\x1F" . $resource);
    }
}
