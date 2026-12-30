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

use Generator;
use GlpiPlugin\Finops\Install\OpenCostTables;

/**
 * Répartit, à la lecture, le coût déjà importé des nœuds d'un cluster Kubernetes entre ses namespaces
 * (issue #131). Rien n'est écrit sur les lignes de coût et le total ne change jamais : une ligne est
 * remplacée par des parts dont la somme est la ligne.
 *
 * Seuls comptent les clusters en répartition dont l'administrateur a choisi les coûts qui paient les
 * nœuds, avec les réglages gardés dans chaque mois. Une ligne qui paie plusieurs clusters est partagée
 * entre eux au prorata de leur coût selon OpenCost.
 *
 * @phpstan-type Entry array{cluster: int, scope: string, value: string, currency: string,
 *     weights: array<string, float>}
 */
final class OpenCostSplit
{
    private const SEPARATOR = "\x1E";

    /**
     * @param array<string, list<Entry>> $entries Par « entité|mois » ; poids par namespace.
     */
    private function __construct(private readonly array $entries)
    {
    }

    public static function forPeriod(string $from, string $to): self
    {
        global $DB;

        $months = iterator_to_array($DB->request([
            'FROM'  => OpenCostTables::MONTHS,
            'WHERE' => [
                ['usage_month' => ['>=', $from]],
                ['usage_month' => ['<=', $to]],
                'billing_mode' => OpenCostMath::MODE_SPLIT,
                'NOT'          => ['billed_scope' => AllocationMath::SHARED_NONE],
            ],
            'ORDER' => 'plugin_finops_opencostclusters_id',
        ]), false);
        $items = OpenCostCluster::items(array_map(static fn (array $month): int => (int) $month['id'], $months));
        $entries = [];
        foreach ($months as $month) {
            $rows = OpenCostMath::byNamespace(
                OpenCostMath::withIdle($items[(int) $month['id']] ?? [], (string) $month['idle_mode'])
            );
            $weights = array_filter(
                array_map(static fn (array $row): float => $row['cost'], $rows),
                static fn (float $cost): bool => $cost > 0
            );
            if ($weights === []) {
                continue;
            }
            $entries[$month['entities_id'] . '|' . $month['usage_month']][] = [
                'cluster'  => (int) $month['plugin_finops_opencostclusters_id'],
                'scope'    => (string) $month['billed_scope'],
                'value'    => (string) $month['billed_value'],
                'currency' => (string) $month['currency'],
                'weights'  => $weights,
            ];
        }

        return new self($entries);
    }

    public function isActive(): bool
    {
        return $this->entries !== [];
    }

    /**
     * Parts d'une ligne de coût (entities_id, usage_month, provider, account, service, tags, total) ;
     * aucune si elle ne paie aucun cluster.
     *
     * @param array<string, mixed> $line
     * @return list<array{cluster: int, key: string, namespace: string, total: float}>
     *     key : clé d'OpenCostMath::byNamespace().
     */
    public function parts(array $line): array
    {
        if ((string) ($line['provider'] ?? '') === OpenCostMath::PROVIDER) {
            return [];
        }
        $weights = [];
        $currency = null;
        foreach ($this->entries[$line['entities_id'] . '|' . ($line['usage_month'] ?? '')] ?? [] as $entry) {
            // Des coûts OpenCost en deux devises ne se comparent pas : le premier cluster l'emporte.
            if (
                ($currency !== null && $entry['currency'] !== $currency)
                || !AllocationMath::matchesShared($line, $entry['scope'], $entry['value'], '')
            ) {
                continue;
            }
            $currency = $entry['currency'];
            foreach ($entry['weights'] as $key => $weight) {
                $weights[$entry['cluster'] . self::SEPARATOR . $key] = $weight;
            }
        }
        $parts = [];
        foreach (OpenCostMath::share((float) $line['total'], $weights) as $id => $total) {
            [$cluster, $key] = explode(self::SEPARATOR, $id, 2);
            $parts[] = [
                'cluster'   => (int) $cluster,
                'key'       => $key,
                'namespace' => explode("\x1F", $key, 2)[1],
                'total'     => $total,
            ];
        }

        return $parts;
    }

    /**
     * Lignes où le coût des nœuds devient une ligne par namespace, avec l'étiquette « namespace ».
     *
     * @param iterable<array<string, mixed>> $lines
     * @return Generator<int, array<string, mixed>>
     */
    public function apply(iterable $lines): Generator
    {
        foreach ($lines as $line) {
            $parts = $this->isActive() ? $this->parts($line) : [];
            if ($parts === []) {
                yield $line;
                continue;
            }
            $tags = TagPolicy::decode(isset($line['tags']) ? (string) $line['tags'] : null);
            foreach ($parts as $part) {
                $line['total'] = $part['total'];
                $line['tags'] = (string) json_encode(
                    VirtualTagMath::replace($tags, OpenCostMath::TAG, $part['namespace']),
                    JSON_UNESCAPED_UNICODE
                );
                yield $line;
            }
        }
    }
}
