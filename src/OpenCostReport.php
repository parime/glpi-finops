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

use Appliance;
use GlpiPlugin\Finops\Install\CostTables;
use GlpiPlugin\Finops\OpenCost\AllocationReader;

/**
 * Coûts d'un cluster Kubernetes par namespace et charge de travail (issue #131), pour sa page et pour
 * l'onglet FinOps d'une application : estimation d'OpenCost, et part du coût déjà facturé des nœuds.
 * L'appelant a vérifié le droit de lire le cluster ou les ressources.
 */
final class OpenCostReport
{
    /**
     * Mois d'un cluster ; $month vide ou inconnu : le plus récent. Null si rien n'est encore lu.
     *
     * @return array<string, mixed>|null
     */
    public static function month(OpenCostCluster $cluster, string $month): ?array
    {
        $months = $cluster->months();
        if ($months === []) {
            return null;
        }
        $current = $months[0];
        foreach ($months as $row) {
            if ((string) $row['usage_month'] === $month) {
                $current = $row;
            }
        }
        $id = (int) $current['id'];
        $month = (string) $current['usage_month'];
        $all = OpenCostCluster::items([$id])[$id] ?? [];
        $items = OpenCostMath::withIdle($all, (string) $current['idle_mode']);
        $total = array_sum(array_column($items, 'cost'));
        $resources = self::resources($cluster);
        $billed = [];
        foreach (self::billed((int) $cluster->fields['entities_id'], $month, $month) as $part) {
            if ($part['cluster'] === (int) $cluster->getID()) {
                $billed[$part['key']][$part['currency']] = ($billed[$part['key']][$part['currency']] ?? 0.0)
                    + $part['total'];
            }
        }
        $rows = [];
        $billedTotals = [];
        foreach (OpenCostMath::byNamespace($items) as $key => $namespace) {
            $resource = $resources[OpenCostMath::resource(
                (int) $cluster->getID(),
                $namespace['cluster'],
                $namespace['namespace']
            )] ?? null;
            foreach ($billed[$key] ?? [] as $currency => $amount) {
                $billedTotals[$currency] = ($billedTotals[$currency] ?? 0.0) + $amount;
            }
            $rows[] = [
                'label'     => OpenCostMath::label($namespace['namespace']),
                'share'     => AllocationMath::share($namespace['cost'], $total),
                'billed'    => $billed[$key] ?? [],
                'workloads' => self::workloads($items, $namespace, $billed[$key] ?? []),
            ] + $namespace + self::link($resource, $namespace);
        }
        usort($rows, static fn (array $a, array $b): int => $b['cost'] <=> $a['cost']);
        $idle = 0.0;
        foreach ($all as $item) {
            $idle += $item['kind'] === AllocationReader::KIND_IDLE ? $item['cost'] : 0.0;
        }
        $settings = array_intersect_key($current, array_flip([
            'billing_mode', 'idle_mode', 'billed_scope', 'billed_value', 'currency', 'closed', 'is_final',
        ]));

        return [
            'month'         => $month,
            'months'        => array_map(static fn (array $row): string => (string) $row['usage_month'], $months),
            'days'          => (int) $current['days'],
            'month_days'    => (int) (new \DateTimeImmutable($month . '-01'))->format('t'),
            'rows'          => $rows,
            'total'         => $total,
            'idle'          => $idle,
            'idle_share'    => AllocationMath::share($idle, $total),
            'billed_totals' => $billedTotals,
            'proposals'     => count(array_filter($rows, static fn (array $row): bool => $row['proposal'] !== null)),
        ] + $settings;
    }

    /**
     * Charges de travail d'un namespace, avec leur part du coût facturé.
     *
     * @param array<string, array{kind: string, cluster: string, namespace: string, controller_kind: string,
     *     controller: string, cost: float}> $items
     * @param array{kind: string, cluster: string, namespace: string, cost: float} $namespace
     * @param array<string, float> $billed
     * @return list<array{kind: string, name: string, cost: float, billed: array<string, float>}>
     */
    private static function workloads(array $items, array $namespace, array $billed): array
    {
        if ($namespace['kind'] !== AllocationReader::KIND_WORKLOAD) {
            return [];
        }
        $rows = [];
        foreach ($items as $item) {
            if ($item['cluster'] !== $namespace['cluster'] || $item['namespace'] !== $namespace['namespace']) {
                continue;
            }
            $rows[] = [
                'kind'   => $item['controller_kind'],
                'name'   => $item['controller'],
                'cost'   => $item['cost'],
                'billed' => array_map(
                    static fn (float $amount): float => $namespace['cost'] > 0
                        ? $amount * $item['cost'] / $namespace['cost']
                        : 0.0,
                    $billed
                ),
            ];
        }

        return $rows;
    }

    /**
     * Parts des coûts déjà importés d'une entité, par cluster et namespace.
     *
     * @return list<array{cluster: int, key: string, namespace: string, total: float, currency: string, month: string}>
     */
    private static function billed(int $entity, string $from, string $to): array
    {
        global $DB;

        $split = OpenCostSplit::forPeriod($from, $to);
        if (!$split->isActive()) {
            return [];
        }
        $columns = ['entities_id', 'usage_month', 'currency', 'provider', 'account', 'service', 'tags'];
        $iterator = $DB->request([
            'SELECT'  => [...$columns, 'SUM' => 'cost AS total'],
            'FROM'    => CostTables::LINES,
            'WHERE'   => [
                'entities_id' => $entity,
                ['usage_month' => ['>=', $from]],
                ['usage_month' => ['<=', $to]],
            ],
            'GROUPBY' => $columns,
        ]);
        $parts = [];
        foreach ($iterator as $line) {
            foreach ($split->parts($line) as $part) {
                $parts[] = $part + [
                    'currency' => (string) $line['currency'], 'month' => (string) $line['usage_month'],
                ];
            }
        }

        return $parts;
    }

    /**
     * Ressources des namespaces d'un cluster, par identifiant.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function resources(OpenCostCluster $cluster): array
    {
        global $DB;

        $rows = [];
        $iterator = $DB->request([
            'FROM'  => CostTables::RESOURCES,
            'WHERE' => [
                'entities_id' => (int) $cluster->fields['entities_id'],
                'provider'    => OpenCostMath::PROVIDER,
                'resource'    => ['LIKE', 'opencost-' . (int) $cluster->getID() . '/%'],
            ],
        ]);
        foreach ($iterator as $row) {
            $rows[(string) $row['resource']] = $row;
        }

        return $rows;
    }

    /**
     * Actif rattaché au namespace, sinon application du même nom à proposer.
     *
     * @param array<string, mixed>|null $resource
     * @param array{kind: string, cluster: string, namespace: string, cost: float} $namespace
     * @return array{resource_id: int, linked: array{name: string, url: string}|null,
     *     proposal: array{id: int, name: string}|null}
     */
    private static function link(?array $resource, array $namespace): array
    {
        $linked = null;
        $proposal = null;
        if ($resource !== null && (int) $resource['items_id'] > 0) {
            $item = getItemForItemtype((string) $resource['itemtype']);
            if ($item instanceof \CommonDBTM && $item->getFromDB((int) $resource['items_id'])) {
                $linked = LinkedItem::present($item);
            }
        }
        if ($resource !== null && $linked === null) {
            $proposal = AssetMatcher::applianceNamed($namespace['namespace'], (int) $resource['entities_id']);
        }

        return ['resource_id' => (int) ($resource['id'] ?? 0), 'linked' => $linked, 'proposal' => $proposal];
    }

    /**
     * Rattache des namespaces aux applications proposées, recalculées ici : toutes, ou celle d'une seule
     * ressource. Mêmes contrôles que la page des ressources (Resource::link).
     */
    public static function linkProposals(OpenCostCluster $cluster, int $resourceId = 0): int
    {
        $linked = 0;
        foreach (self::resources($cluster) as $resource) {
            if ((int) $resource['items_id'] > 0 || ($resourceId > 0 && (int) $resource['id'] !== $resourceId)) {
                continue;
            }
            $proposal = AssetMatcher::applianceNamed((string) $resource['service'], (int) $resource['entities_id']);
            if ($proposal !== null && Resource::link((int) $resource['id'], Appliance::class, $proposal['id'])) {
                $linked++;
            }
        }

        return $linked;
    }

    /**
     * Part, par mois, du coût déjà facturé des nœuds pour les namespaces rattachés à un actif. Ces
     * montants ne s'ajoutent à aucun total.
     *
     * @param list<array<string, mixed>> $rows Ressources présentées par Resource.
     * @return list<array{month: string, costs: array<string, float>}>
     */
    public static function sharesForResources(array $rows): array
    {
        $wanted = [];
        foreach ($rows as $row) {
            if ($row['provider'] === OpenCostMath::PROVIDER) {
                $wanted[(int) $row['entities_id']][(string) $row['resource']] = true;
            }
        }
        $months = [];
        $from = (new \DateTimeImmutable('first day of this month'))
            ->modify('-' . (CostReport::MONTHS - 1) . ' months')->format('Y-m');
        foreach ($wanted as $entity => $resources) {
            foreach (self::billed($entity, $from, date('Y-m')) as $part) {
                [$name, $namespace] = explode("\x1F", $part['key'], 2);
                if (isset($resources[OpenCostMath::resource($part['cluster'], $name, $namespace)])) {
                    $months[$part['month']][$part['currency']] = ($months[$part['month']][$part['currency']] ?? 0.0)
                        + $part['total'];
                }
            }
        }
        krsort($months);
        $out = [];
        foreach ($months as $month => $costs) {
            $out[] = ['month' => (string) $month, 'costs' => $costs];
        }

        return $out;
    }
}
