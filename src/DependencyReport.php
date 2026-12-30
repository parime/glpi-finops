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
 * Page « Dépendance aux fournisseurs » (issue #14) : part de chaque fournisseur dans les coûts importés,
 * reliée aux fournisseurs de GLPI et, si GRC Manager est actif, à leur criticité, à leurs risques et aux
 * processus métier. Les coûts viennent de CostApi, comme pour un autre plugin.
 */
final class DependencyReport
{
    /**
     * @return array<string, mixed>
     */
    public static function page(string $today, int $months, GrcBridge $grc = new GrcBridge()): array
    {
        $period = DependencyMath::bounds($today, $months);
        $tables = DependencyMath::shares(CostApi::byAccount($period['from'], $period['to']), $period['to']);
        $suppliers = ProviderSupplier::readable();
        $providersOf = [];
        foreach ($suppliers as $provider => $links) {
            foreach ($links as $link) {
                $providersOf[$link['id']][] = (string) $provider;
            }
        }
        $names = array_unique(array_merge(
            ...array_map(static fn (array $table): array => array_column($table['providers'], 'provider'), $tables)
        ));
        $processes = self::processes($grc->processes(), $period, $providersOf);
        $byProvider = [];
        foreach ($processes as $process) {
            foreach ($process['providers'] as $provider) {
                $byProvider[$provider][] = ['name' => $process['name'], 'url' => $process['url']];
            }
        }

        return $period + [
            'months' => $months,
            'tables' => $tables,
            // Choix du formulaire ; une ligne sans fournisseur ne peut pas être reliée.
            'providers' => array_filter(array_combine($names, $names), static fn (string $n): bool => $n !== ''),
            'suppliers' => $suppliers,
            'supplier_info' => $grc->suppliers(array_keys($providersOf)),
            'processes' => $processes,
            'provider_processes' => $byProvider,
            'grc_active' => $grc->isActive(),
            'grc_processes' => $grc->canReadProcesses(),
            'grc_suppliers' => $grc->canReadSuppliers(),
        ];
    }

    /**
     * Processus avec leur coût, ceux qui dépendent d'un fournisseur d'abord.
     *
     * @param array<int, array{name: string, url: string, rto: string,
     *     items: list<array{itemtype: string, items_id: int}>}> $processes
     * @param array{from: string, to: string} $period
     * @param array<int, list<string>> $providersOf
     * @return list<array{name: string, url: string, rto: string, costs: array<string, float>,
     *     providers: list<string>, assets: int}>
     */
    private static function processes(array $processes, array $period, array $providersOf): array
    {
        $ids = [];
        foreach ($processes as $process) {
            foreach ($process['items'] as $item) {
                $ids[$item['itemtype']][$item['items_id']] = $item['items_id'];
            }
        }
        $costs = [];
        foreach ($ids as $itemtype => $list) {
            $rows = CostApi::forItems($itemtype, array_values($list), $period['from'], $period['to']);
            foreach ($rows as $row) {
                $costs[$itemtype . ':' . $row['items_id']][] = $row;
            }
        }
        $math = DependencyMath::processes($processes, $costs, $providersOf);
        $rows = [];
        foreach ($processes as $id => $process) {
            unset($process['items']);
            $rows[] = $process + $math[$id];
        }
        usort($rows, static fn (array $a, array $b): int => [$a['providers'] === [], $a['name']]
            <=> [$b['providers'] === [], $b['name']]);

        return $rows;
    }
}
