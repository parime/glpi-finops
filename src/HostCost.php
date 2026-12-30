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
use GlpiPlugin\Finops\Sangfor\ScpInventoryReader;
use GlpiPlugin\Finops\Virtual\PriceGrid;
use Session;

/**
 * Coût d'un mois et taille des ordinateurs qui hébergent des conteneurs (issue #13), d'après ce que FinOps
 * connaît déjà : les coûts importés de leurs ressources. Rien n'est estimé : une taille inconnue reste inconnue.
 *
 * - Machine sur site : son coût est séparé entre processeur, mémoire et disque d'après les prix de sa
 *   plateforme (PriceGrid) ; sa taille est celle facturée.
 * - Autre ressource : moitié processeur, moitié mémoire ; taille lue dans les composants de l'ordinateur.
 * - Le coût d'un namespace OpenCost n'est pas celui d'un hôte : il est laissé de côté.
 *
 * @phpstan-type Parts array{cpu: float, memory: float, disk: float}
 * @phpstan-type Host array{sums: array<string, Parts>, size: array{cpu: int, memory: int}|null,
 *     resources: int, hidden: int, missing: int, opencost: bool}
 */
final class HostCost
{
    /** Fournisseurs dont chaque ligne porte la taille de la machine ce jour-là. */
    public const VIRTUAL = [
        VirtPlatform::KIND_PROXMOX, VirtPlatform::KIND_HYPERV, VirtPlatform::KIND_VMWARE,
        ScpInventoryReader::PROVIDER,
    ];

    private const NONE = ['cpu' => 0.0, 'memory' => 0.0, 'disk' => 0.0];

    /**
     * @param list<int> $ids Ordinateurs que la session peut lire (à vérifier avant).
     * @return array<int, Host> Par ordinateur.
     */
    public static function of(array $ids, string $month, string $today): array
    {
        global $DB;

        if ($ids === []) {
            return [];
        }
        $hosts = array_fill_keys($ids, [
            'sums' => [], 'size' => null, 'resources' => 0, 'hidden' => 0, 'missing' => 0, 'opencost' => false,
        ]);
        foreach (self::hardware($ids) as $id => $size) {
            $hosts[$id]['size'] = $size;
        }
        $virtual = [];
        $iterator = $DB->request([
            'SELECT' => ['entities_id', 'provider', 'resource', 'items_id'],
            'FROM'   => CostTables::RESOURCES,
            'WHERE'  => [
                'itemtype' => 'Computer', 'items_id' => $ids, ['provider' => ['<>', OpenCostMath::PROVIDER]],
            ],
        ]);
        foreach ($iterator as $row) {
            $id = (int) $row['items_id'];
            $isVisible = Session::haveAccessToEntity((int) $row['entities_id']);
            $hosts[$id][$isVisible ? 'resources' : 'hidden']++;
            if ($isVisible && in_array($row['provider'], self::VIRTUAL, true)) {
                $virtual[] = $row;
            }
        }
        foreach (CostApi::forItems('Computer', $ids, $month, $month) as $row) {
            if (!in_array($row['provider'], [OpenCostMath::PROVIDER, ...self::VIRTUAL], true)) {
                $half = $row['cost'] / 2;
                self::add($hosts[$row['items_id']], $row['currency'], ['cpu' => $half, 'memory' => $half] + self::NONE);
            }
        }
        foreach ($virtual as $resource) {
            self::addMachine($hosts[(int) $resource['items_id']], $resource, $month, $today);
        }
        // Nœud dont OpenCost répartit déjà le coût entre ses namespaces : même coût, vu autrement.
        foreach (array_keys(ServiceContainers::forPeriod($month, $month)['moved']) as $key) {
            [$itemtype, $id] = explode(':', $key, 2);
            if ($itemtype === 'Computer' && isset($hosts[(int) $id])) {
                $hosts[(int) $id]['opencost'] = true;
            }
        }

        return $hosts;
    }

    /**
     * Lignes d'une machine sur site : une par jour lu, avec sa taille.
     *
     * @param Host $host
     * @param array<string, mixed> $resource
     */
    private static function addMachine(array &$host, array $resource, string $month, string $today): void
    {
        global $DB;

        $provider = (string) $resource['provider'];
        $pricing = $provider === ScpInventoryReader::PROVIDER ? null : VirtPlatform::pricing(
            $provider,
            (int) $resource['entities_id'],
            (string) $resource['resource'],
            $month,
            $today
        );
        $host['missing'] = max($host['missing'], count($pricing['missing'] ?? []));
        $iterator = $DB->request([
            'SELECT' => ['cost', 'currency', 'tags'],
            'FROM'   => CostTables::LINES,
            'WHERE'  => [
                'entities_id' => (int) $resource['entities_id'],
                'provider'    => $provider,
                'resource'    => (string) $resource['resource'],
                'usage_month' => $month,
            ],
            'ORDER'  => ['usage_date', 'id'],
        ]);
        foreach ($iterator as $line) {
            $tags = TagPolicy::decode(isset($line['tags']) ? (string) $line['tags'] : null);
            $size = [
                'cpu'    => (int) round((float) ($tags['vcpu'] ?? 0) * ContainerCostMath::CORE),
                'memory' => (int) round((float) ($tags['memory_gb'] ?? 0) * ContainerCostMath::GIB),
            ];
            if ($size['cpu'] > 0 && $size['memory'] > 0) {
                // La dernière du mois l'emporte.
                $host['size'] = $size;
            }
            $parts = self::parts((float) $line['cost'], $tags, $pricing['grid'] ?? null);
            self::add($host, (string) $line['currency'], $parts);
        }
    }

    /**
     * Coût d'une ligne par nature, dans les proportions des prix actuels ; sans eux, moitié processeur et moitié
     * mémoire. La somme est toujours le coût de la ligne.
     *
     * @param array<string, string> $tags
     * @return Parts
     */
    public static function parts(float $cost, array $tags, ?PriceGrid $grid): array
    {
        $parts = $grid?->monthlyParts([
            'power'     => (string) ($tags['power'] ?? ''),
            'vcpu'      => (int) ($tags['vcpu'] ?? 0),
            'memory_mb' => (int) round(1024 * (float) ($tags['memory_gb'] ?? 0)),
            'disk_mb'   => (int) round(1024 * (float) ($tags['disk_gb'] ?? 0)),
        ]);
        $total = $parts === null ? 0.0 : array_sum($parts);
        if ($parts === null || $total <= 0) {
            return ['cpu' => $cost / 2, 'memory' => $cost / 2] + self::NONE;
        }

        return [
            'cpu'    => $cost * $parts['cpu'] / $total,
            'memory' => $cost * $parts['memory'] / $total,
            'disk'   => $cost * $parts['disk'] / $total,
        ];
    }

    /**
     * @param Host $host
     * @param Parts $parts
     */
    private static function add(array &$host, string $currency, array $parts): void
    {
        $sums = $host['sums'][$currency] ?? self::NONE;
        foreach ($parts as $nature => $amount) {
            $sums[$nature] += $amount;
        }
        $host['sums'][$currency] = $sums;
    }

    /**
     * Cœurs et mémoire des composants de l'ordinateur ; absent si l'un des deux manque.
     *
     * @param list<int> $ids
     * @return array<int, array{cpu: int, memory: int}>
     */
    private static function hardware(array $ids): array
    {
        global $DB;

        $sizes = [];
        $components = [
            'cpu'    => ['glpi_items_deviceprocessors', 'nbcores', ContainerCostMath::CORE],
            'memory' => ['glpi_items_devicememories', 'size', 1048576],
        ];
        foreach ($components as $nature => [$table, $field, $factor]) {
            $iterator = $DB->request([
                'SELECT' => ['items_id', $field],
                'FROM'   => $table,
                'WHERE'  => ['itemtype' => 'Computer', 'items_id' => $ids, 'is_deleted' => 0],
            ]);
            $unknown = [];
            foreach ($iterator as $row) {
                $id = (int) $row['items_id'];
                $sizes[$id][$nature] = ($sizes[$id][$nature] ?? 0) + (int) $row[$field] * $factor;
                if ((int) $row[$field] <= 0) {
                    $unknown[$id] = true;
                }
            }
            // Un composant sans valeur : la taille entière est inconnue, pas seulement plus petite.
            foreach (array_keys($unknown) as $id) {
                unset($sizes[$id][$nature]);
            }
        }
        $known = [];
        foreach ($sizes as $id => $size) {
            if (isset($size['cpu'], $size['memory'])) {
                $known[$id] = ['cpu' => $size['cpu'], 'memory' => $size['memory']];
            }
        }

        return $known;
    }
}
