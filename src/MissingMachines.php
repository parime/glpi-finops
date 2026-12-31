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
use ComputerType;
use DbUtils;
use Dropdown;
use GlpiPlugin\Finops\Install\CostTables;
use Session;
use State;

/**
 * Machines virtuelles facturées absentes du parc de GLPI (issue #261), Gestion > FinOps > Ressources :
 * aperçu, puis création des ordinateurs cochés, dans l'entité de la ressource, et rattachement immédiat.
 *
 * Est absente une machine reconnue (MachineIdentity), encore facturée, sans actif rattaché et sans actif
 * ressemblant (AssetMatcher, toutes les règles, même celles retirées des réglages : aucun doublon). Rien
 * n'est créé sans confirmation, et tout est vérifié à nouveau à la création.
 */
final class MissingMachines
{
    /** Machine encore facturée : vue dans les coûts depuis moins de jours que cela. */
    public const RECENT_DAYS = UnderusedMath::RECENT_DAYS;
    /** Machines affichées, et créées, au plus en une fois. */
    public const MAX_ROWS = 100;
    /** Ressources examinées au plus par affichage. */
    public const MAX_SCAN = 500;

    /** Afficher : lecture du plugin ; créer : modification du plugin et création d'ordinateurs. */
    public static function canCreate(): bool
    {
        return Resource::canUpdate() && (bool) Computer::canCreate();
    }

    /**
     * Machines absentes des entités de la session, les plus récemment facturées d'abord. « matched » :
     * machines écartées parce qu'un actif de GLPI leur ressemble ; « more » : tout n'a pas été examiné.
     *
     * @return array{rows: list<array<string, mixed>>, matched: int, more: bool}
     */
    public static function listing(?string $today = null): array
    {
        global $DB;

        $table = CostTables::RESOURCES;
        $iterator = $DB->request([
            'FROM'  => $table,
            'WHERE' => [
                (new DbUtils())->getEntitiesRestrictCriteria($table, '', '', false),
                'items_id'  => 0,
                'last_seen' => ['>=', self::firstDay($today)],
                // Présélection ; MachineIdentity décide.
                ['OR' => [
                    ['resource' => ['LIKE', 'i-%']],
                    ['resource' => ['LIKE', '%/i-%']],
                    ['resource' => ['LIKE', '%/virtualMachines/%']],
                    ['resource' => ['LIKE', '//compute.googleapis.com/%/instance%']],
                    ['service' => ['LIKE', '% virtual machine']],
                    ['service' => ['LIKE', 'Public Cloud instance%']],
                ]],
            ],
            'ORDER' => ['last_seen DESC', 'id DESC'],
            'LIMIT' => self::MAX_SCAN + 1,
        ]);
        $rows = [];
        $matched = 0;
        $scanned = 0;
        $more = false;
        foreach ($iterator as $row) {
            if (++$scanned > self::MAX_SCAN || count($rows) >= self::MAX_ROWS) {
                $more = true;
                break;
            }
            $machine = self::machine($row);
            if ($machine === null) {
                continue;
            }
            if (self::looksKnown($row, $machine['name'])) {
                $matched++;
                continue;
            }
            $rows[] = $machine;
        }

        return ['rows' => self::withCosts($rows), 'matched' => $matched, 'more' => $more];
    }

    /**
     * Crée l'ordinateur de chaque machine choisie et la rattache. Une ressource hors des droits, déjà
     * rattachée, plus facturée ou qui ressemble maintenant à un actif est laissée de côté.
     *
     * @param array<int|string, mixed> $ids Identifiants de ressources.
     * @return array{created: int, skipped: int}
     */
    public static function create(array $ids, int $stateId = 0, int $typeId = 0, ?string $today = null): array
    {
        $result = ['created' => 0, 'skipped' => 0];
        $common = [];
        if ($stateId > 0 && (new State())->getFromDB($stateId)) {
            $common['states_id'] = $stateId;
        }
        if ($typeId > 0 && (new ComputerType())->getFromDB($typeId)) {
            $common['computertypes_id'] = $typeId;
        }
        $ids = array_unique(array_map(static fn (mixed $id): int => is_scalar($id) ? (int) $id : 0, $ids));
        foreach (array_slice($ids, 0, self::MAX_ROWS) as $id) {
            $created = self::canCreate() && self::createOne($id, $common, self::firstDay($today));
            $result[$created ? 'created' : 'skipped']++;
        }

        return $result;
    }

    /**
     * @param array<string, int> $common Statut et type choisis.
     */
    private static function createOne(int $id, array $common, string $firstDay): bool
    {
        $resource = new Resource();
        if (!$resource->can($id, UPDATE)) {
            return false;
        }
        $row = $resource->fields;
        $machine = self::machine($row);
        if (
            $machine === null || (int) $row['items_id'] > 0 || (string) $row['last_seen'] < $firstDay
            || self::looksKnown($row, $machine['name'])
        ) {
            return false;
        }
        $input = $common + [
            'name'        => $machine['name'],
            'entities_id' => $machine['entities_id'],
            'uuid'        => $machine['uuid'],
            'comment'     => sprintf(
                __('Created by the FinOps plugin from the billed resource %1$s (%2$s).', 'finops'),
                $machine['resource'],
                $machine['provider']
            ),
        ];
        $computer = new Computer();
        if (!$computer->can(-1, CREATE, $input)) {
            return false;
        }
        $computerId = (int) $computer->add($input);

        return $computerId > 0 && Resource::link($id, Computer::class, $computerId);
    }

    /**
     * @param array<string, mixed> $row Ligne de la table des ressources.
     * @return array{id: int, entities_id: int, entity: string, provider: string, account: string,
     *     service: string, resource: string, name: string, uuid: string, last_seen: string, url: string}|null
     */
    private static function machine(array $row): ?array
    {
        $resource = (string) $row['resource'];
        if (!MachineIdentity::isMachine((string) $row['provider'], (string) $row['service'], $resource)) {
            return null;
        }

        return [
            'id'          => (int) $row['id'],
            'entities_id' => (int) $row['entities_id'],
            'entity'      => (string) Dropdown::getDropdownName('glpi_entities', (int) $row['entities_id']),
            'provider'    => (string) $row['provider'],
            'account'     => (string) $row['account'],
            'service'     => (string) $row['service'],
            'resource'    => $resource,
            'name'        => MachineIdentity::name($resource, self::tags($row)),
            'uuid'        => MachineIdentity::uuid($resource),
            'last_seen'   => (string) $row['last_seen'],
            'url'         => Menu::url(Menu::TAB_RESOURCES, ['id' => (int) $row['id']]),
        ];
    }

    /**
     * Un actif visible de GLPI ressemble à la machine (identifiant, numéro de série, nom, étiquette).
     *
     * @param array<string, mixed> $row
     */
    private static function looksKnown(array $row, string $name): bool
    {
        $row['tags'] = self::tags($row);
        $row['tags']['name'] = $name;
        $found = AssetMatcher::propose($row, AssetMatcher::RULES);

        return $found['proposal'] !== null || $found['ambiguous'];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, string>
     */
    private static function tags(array $row): array
    {
        return array_change_key_case(TagPolicy::decode(isset($row['tags']) ? (string) $row['tags'] : null));
    }

    /**
     * Coût du dernier mois connu de chaque machine (même calcul que les ressources sous-utilisées).
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private static function withCosts(array $rows): array
    {
        global $DB;

        if ($rows === []) {
            return [];
        }
        $key = static fn (array $row): string => $row['entities_id'] . "\x1F" . $row['provider']
            . "\x1F" . $row['resource'];
        $first = (new \DateTimeImmutable(min(array_column($rows, 'last_seen'))))->modify('-1 month')->format('Y-m-d');
        $lines = [];
        $iterator = $DB->request([
            'SELECT' => ['entities_id', 'provider', 'resource', 'usage_date', 'cost', 'currency'],
            'FROM'   => CostTables::LINES,
            'WHERE'  => [
                'entities_id' => array_values(array_unique(array_column($rows, 'entities_id'))),
                'provider'    => array_values(array_unique(array_column($rows, 'provider'))),
                'resource'    => array_values(array_unique(array_column($rows, 'resource'))),
                'usage_date'  => ['>', $first],
            ],
        ]);
        foreach ($iterator as $line) {
            $lines[$key($line)][] = [
                'usage_date' => (string) $line['usage_date'],
                'cost'       => (float) $line['cost'],
                'currency'   => (string) $line['currency'],
                'tags'       => [],
            ];
        }
        foreach ($rows as &$row) {
            [$row['monthly_cost'], $row['currency']] = UnderusedMath::monthlyCost(
                $lines[$key($row)] ?? [],
                (string) $row['last_seen']
            );
        }

        return $rows;
    }

    private static function firstDay(?string $today): string
    {
        return (new \DateTimeImmutable($today ?? substr((string) Session::getCurrentTime(), 0, 10)))
            ->modify('-' . self::RECENT_DAYS . ' days')->format('Y-m-d');
    }
}
