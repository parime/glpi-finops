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

use Computer;
use DbUtils;
use GlpiPlugin\Finops\Install\CostTables;
use ItemVirtualMachine;

/**
 * Lien entre les VM d'un inventaire (Sangfor SCP, Proxmox VE, Hyper-V, VMware vSphere) et les ordinateurs
 * de GLPI, par la ressource facturée de chaque VM. L'ordinateur est proposé par UUID puis par nom ; rien
 * n'est rattaché sans un clic.
 */
final class VmLinks
{
    public const MAX_SUGGESTIONS = 2000;

    /**
     * Ressource, actif rattaché et proposition de chaque VM, dans le même ordre.
     *
     * @param list<array{resource: string, uuid: string, name: string}> $vms
     * @return list<array{resource_id: int, linked: string,
     *     suggestion: array{id: int, name: string, by: string}|null}>
     */
    public static function resolve(array $vms, int $entity, string $provider): array
    {
        global $DB;

        $resources = [];
        foreach (array_chunk(array_column($vms, 'resource'), 500) as $chunk) {
            $iterator = $DB->request([
                'FROM'  => CostTables::RESOURCES,
                'WHERE' => ['entities_id' => $entity, 'provider' => $provider, 'resource' => $chunk],
            ]);
            foreach ($iterator as $row) {
                $resources[(string) $row['resource']] = $row;
            }
        }
        $suggestions = count($vms) <= self::MAX_SUGGESTIONS ? self::suggestions($vms) : ['uuid' => [], 'name' => []];
        $links = [];
        foreach ($vms as $vm) {
            $resource = $resources[$vm['resource']] ?? null;
            $linked = $resource !== null && (string) ($resource['itemtype'] ?? '') !== ''
                && (int) $resource['items_id'] > 0;
            $links[] = [
                'resource_id' => $resource !== null ? (int) $resource['id'] : 0,
                'linked'      => $linked
                    ? \Dropdown::getDropdownName(
                        getTableForItemType((string) $resource['itemtype']),
                        (int) $resource['items_id']
                    )
                    : '',
                'suggestion'  => $linked ? null : self::suggestion($vm, $suggestions),
            ];
        }

        return $links;
    }

    /**
     * Rattache une VM à un ordinateur par sa ressource (créée à la lecture) : mêmes contrôles que la page
     * des ressources (Resource::link). Faux si la ressource n'existe pas ou si un droit manque.
     */
    public static function link(int $entity, string $provider, string $resource, int $computerId): bool
    {
        global $DB;

        $row = $DB->request([
            'FROM'  => CostTables::RESOURCES,
            'WHERE' => ['entities_id' => $entity, 'provider' => $provider, 'resource' => $resource],
            'LIMIT' => 1,
        ])->current();

        return $row !== null && Resource::link((int) $row['id'], Computer::class, $computerId);
    }

    /**
     * @param array{resource: string, uuid: string, name: string} $vm
     * @param array{uuid: array<string, array{id: int, name: string}>,
     *     name: array<string, list<array{id: int, name: string}>>} $suggestions
     * @return array{id: int, name: string, by: string}|null
     */
    private static function suggestion(array $vm, array $suggestions): ?array
    {
        foreach (self::uuids($vm['uuid']) as $uuid) {
            if (isset($suggestions['uuid'][$uuid])) {
                return $suggestions['uuid'][$uuid] + ['by' => 'uuid'];
            }
        }
        $byName = $suggestions['name'][mb_strtolower($vm['name'])] ?? [];

        return count($byName) === 1 ? $byName[0] + ['by' => 'name'] : null;
    }

    /**
     * Écritures possibles d'un UUID, comme les cherche GLPI : selon le système, dmidecode inverse l'ordre
     * des octets des premiers blocs.
     *
     * @return list<string> En minuscules.
     */
    private static function uuids(string $uuid): array
    {
        return $uuid === '' ? [] : array_values(array_unique(ItemVirtualMachine::getUUIDRestrictCriteria($uuid)));
    }

    /**
     * Ordinateurs de GLPI visibles par la session (ni supprimés ni modèles) dont l'UUID est celui d'une
     * VM, ou dont le nom est celui d'une VM.
     *
     * @param list<array{resource: string, uuid: string, name: string}> $vms
     * @return array{uuid: array<string, array{id: int, name: string}>,
     *     name: array<string, list<array{id: int, name: string}>>}
     */
    private static function suggestions(array $vms): array
    {
        global $DB;

        $found = ['uuid' => [], 'name' => []];
        foreach (array_chunk($vms, 500) as $chunk) {
            // Comparaison sans casse : interclassement de GLPI (utf8mb4_unicode_ci).
            $uuids = array_merge(...array_map(self::uuids(...), array_column($chunk, 'uuid')));
            $iterator = $DB->request([
                'SELECT' => ['id', 'name', 'uuid'],
                'FROM'   => 'glpi_computers',
                'WHERE'  => self::criteria(array_values(array_unique(array_column($chunk, 'name'))), $uuids),
            ]);
            foreach ($iterator as $row) {
                $computer = ['id' => (int) $row['id'], 'name' => (string) $row['name']];
                $uuid = strtolower((string) $row['uuid']);
                if (in_array($uuid, $uuids, true)) {
                    $found['uuid'][$uuid] = $computer;
                }
                $found['name'][mb_strtolower((string) $row['name'])][$computer['id']] = $computer;
            }
        }
        $found['name'] = array_map('array_values', $found['name']);

        return $found;
    }

    /**
     * Ordinateurs visibles portant un de ces noms ou un de ces UUID. Critères groupés : celui des entités
     * peut lui aussi avoir une clé « OR » (entité fille).
     *
     * @param list<string> $names
     * @param list<string> $uuids
     * @return array<int|string, mixed>
     */
    public static function criteria(array $names, array $uuids): array
    {
        return [
            'is_deleted'  => 0,
            'is_template' => 0,
            (new DbUtils())->getEntitiesRestrictCriteria('glpi_computers', '', '', true),
            ['OR' => ['name' => $names] + ($uuids === [] ? [] : ['uuid' => $uuids])],
        ];
    }
}
