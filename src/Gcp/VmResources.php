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

namespace GlpiPlugin\Finops\Gcp;

use GlpiPlugin\Finops\Install\CostTables;
use GlpiPlugin\Finops\TagPolicy;

/**
 * Machines Google Cloud déjà vues dans les coûts (export détaillé, issue #5) : zones à interroger et lien
 * avec les recommandations (issue #263). L'export désigne une machine par son numéro et donne son nom à
 * part (étiquette « gcp:resource_name ») ; Recommender la désigne par son nom. Le rapprochement se fait donc
 * sur le projet, la zone et le nom, uniques ensemble
 * (https://docs.cloud.google.com/compute/docs/naming-resources).
 */
final class VmResources
{
    /** Ancienneté maximale du dernier coût d'une machine dont la zone est interrogée. */
    private const DAYS = 45;

    /** @var list<array{project: string, zone: string, name: string, resource: string, last_seen: string}> */
    private array $machines = [];

    public function __construct(int $entity)
    {
        global $DB;

        $iterator = $DB->request([
            'SELECT' => ['resource', 'account', 'tags', 'last_seen'],
            'FROM'   => CostTables::RESOURCES,
            'WHERE'  => [
                'entities_id' => $entity,
                'provider'    => BillingLines::PROVIDER,
                'resource'    => ['LIKE', '//compute.googleapis.com/%/zones/%/instance%'],
            ],
            'ORDER'  => 'last_seen DESC',
        ]);
        foreach ($iterator as $row) {
            if (preg_match('#/zones/([^/]+)/instances?/([^/]+)$#D', (string) $row['resource'], $m) !== 1) {
                continue;
            }
            $name = TagPolicy::value(TagPolicy::decode((string) $row['tags']), 'gcp:resource_name');
            $this->machines[] = [
                'project'   => (string) $row['account'],
                'zone'      => $m[1],
                'name'      => $name !== '' ? $name : $m[2],
                'resource'  => (string) $row['resource'],
                'last_seen' => (string) $row['last_seen'],
            ];
        }
    }

    /**
     * Projets et zones des machines facturées récemment.
     *
     * @return list<array{project: string, zone: string}>
     */
    public function places(?string $today = null): array
    {
        $since = gmdate('Y-m-d', (int) strtotime(($today ?? gmdate('Y-m-d')) . ' -' . self::DAYS . ' days'));
        $places = [];
        foreach ($this->machines as $machine) {
            if (
                $machine['last_seen'] >= $since
                && preg_match('/^' . BillingTable::PROJECT . '$/D', $machine['project']) === 1
                && preg_match(RecommendationPlaces::ZONE, $machine['zone']) === 1
            ) {
                $places[$machine['project'] . '/' . $machine['zone']] = [
                    'project' => $machine['project'], 'zone' => $machine['zone'],
                ];
            }
        }
        ksort($places);

        return array_values($places);
    }

    /**
     * Ajoute à chaque recommandation l'identifiant de sa machine dans les coûts, la plus récente d'abord.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    public function link(array $rows): array
    {
        $known = [];
        foreach ($this->machines as $machine) {
            $known[$machine['project'] . '/' . $machine['zone'] . '/' . $machine['name']][] = $machine['resource'];
        }
        foreach ($rows as &$row) {
            $parts = explode('/', (string) $row['resource']);
            $key = $row['account'] . '/' . $row['region'] . '/' . end($parts);
            $row['resources'] = [...(array) $row['resources'], ...($known[$key] ?? [])];
        }

        return $rows;
    }
}
