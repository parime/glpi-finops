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

use CommonDBTM;
use Contract;
use GlpiPlugin\Finops\Install\NativeCostTables;
use Infocom;
use Session;
use SoftwareLicense;

/**
 * Lecture des coûts des contrats (lignes de coût) et des licences logicielles (valeur des informations
 * financières) de GLPI (issue #15), jamais modifiés ici. Rien n'est lu tant que l'administrateur ne l'a
 * pas activé, et rien n'est compté sans une décision par objet : sa facture peut déjà arriver par une
 * source importée. Une licence liée à un contrat qui porte un coût est couverte par ce contrat.
 *
 * Droits : ceux de GLPI en plus de celui du plugin (contrats ; licences et informations financières),
 * et entités de la session, sans les objets hérités d'une entité parente.
 *
 * @phpstan-type Part array{cost: float, from: string, to: string, rule: string}
 * @phpstan-type Item array{itemtype: string, id: int, name: string, url: string, entities_id: int,
 *     end: string, renewal: int, parts: list<Part>, undated: float, covered: bool, linked: bool,
 *     decision: string, decided_by: int, decided_on: string}
 */
final class NativeCost
{
    /** Réglage d'activation de chaque type d'objet. */
    public const TYPES = [Contract::class => 'native_contracts', SoftwareLicense::class => 'native_licenses'];

    public const UNDECIDED = '';
    public const COUNTED = 'count';
    public const IMPORTED = 'imported';
    public const M365 = 'm365';
    public const IGNORED = 'ignored';
    public const DECISIONS = [self::UNDECIDED, self::COUNTED, self::IMPORTED, self::M365, self::IGNORED];

    /**
     * Types activés par l'administrateur.
     *
     * @return list<class-string<CommonDBTM>>
     */
    public static function enabledTypes(): array
    {
        $settings = Config::load();

        return array_keys(array_filter(self::TYPES, static fn (string $key): bool => $settings[$key] === '1'));
    }

    /** Droit de GLPI de lire les montants d'un type d'objet. */
    public static function isReadable(string $itemtype): bool
    {
        return match ($itemtype) {
            Contract::class        => (bool) Contract::canView(),
            SoftwareLicense::class => (bool) SoftwareLicense::canView()
                && (bool) Session::haveRight(Infocom::$rightname, READ),
            default                => false,
        };
    }

    /**
     * Types activés que la session peut lire.
     *
     * @return list<class-string<CommonDBTM>>
     */
    public static function types(): array
    {
        return array_values(array_filter(self::enabledTypes(), self::isReadable(...)));
    }

    /**
     * Un objet entre dans les totaux par décision explicite, jamais en plus du contrat qui le couvre.
     *
     * @param Item $item
     */
    public static function isCounted(array $item): bool
    {
        return $item['decision'] === self::COUNTED && !$item['covered'];
    }

    /**
     * Objets de la session, avec leurs montants répartis.
     *
     * @return list<Item>
     */
    public static function items(string $today): array
    {
        $items = [];
        foreach (self::types() as $itemtype) {
            $where = getEntitiesRestrictCriteria($itemtype::getTable());
            array_push($items, ...self::load($itemtype, $where, $today, true));
        }

        return $items;
    }

    /**
     * Contrats ou licences donnés que la session peut lire, y compris ceux d'une entité parente partagés
     * avec ses sous-entités (coût d'une application, issue #16).
     *
     * @param class-string<CommonDBTM> $itemtype
     * @param list<int> $ids
     * @return list<Item>
     */
    public static function itemsById(string $itemtype, array $ids, string $today): array
    {
        return $ids === [] || !in_array($itemtype, self::types(), true)
            ? [] : self::load($itemtype, [$itemtype::getTable() . '.id' => $ids], $today, true);
    }

    /**
     * Objets des entités données, sans contrôle des droits : calcul interne d'un mois à clore.
     *
     * @param list<int> $entities
     * @return list<Item>
     */
    public static function itemsOfEntities(array $entities, string $today): array
    {
        $items = [];
        foreach ($entities === [] ? [] : self::enabledTypes() as $itemtype) {
            $where = [$itemtype::getTable() . '.entities_id' => $entities];
            array_push($items, ...self::load($itemtype, $where, $today, false));
        }

        return $items;
    }

    /**
     * @param class-string<CommonDBTM> $itemtype
     * @param array<mixed> $where
     * @return list<Item>
     */
    private static function load(string $itemtype, array $where, string $today, bool $checkRights): array
    {
        global $DB;

        $table = $itemtype::getTable();
        $fields = [];
        $names = [];
        $iterator = $DB->request([
            'FROM'  => $table,
            'WHERE' => [$table . '.is_deleted' => 0, $table . '.is_template' => 0] + $where,
            'ORDER' => [$table . '.name', $table . '.id'],
        ]);
        $rows = array_column(iterator_to_array($iterator, false), null, 'id');
        foreach ($checkRights ? ItemLoader::withGroups($itemtype, $rows) : $rows as $id => $row) {
            $item = new $itemtype();
            $item->getFromResultSet($row);
            if (!$checkRights || $item->can($id, READ)) {
                $fields[$id] = $row;
                $names[$id] = $checkRights ? LinkedItem::present($item) : ['name' => '', 'url' => ''];
            }
        }
        if ($fields === []) {
            return [];
        }
        $isContract = $itemtype === Contract::class;
        $costs = $isContract ? self::contractParts($fields) : self::licenseParts($fields);
        $links = $isContract ? self::licensedContracts($fields) : self::licenseContracts($fields, $today);
        $decisions = self::decisions($itemtype, array_keys($fields));
        $items = [];
        foreach ($fields as $id => $row) {
            $items[] = [
                'itemtype'    => $itemtype,
                'id'          => $id,
                'entities_id' => (int) $row['entities_id'],
                'end'         => $isContract
                    ? NativeCostMath::contractEnd($row, $today)
                    : (string) $row['expire'],
                'renewal'     => (int) ($row['renewal'] ?? 0),
                'parts'       => $costs[$id]['parts'] ?? [],
                'undated'     => $costs[$id]['undated'] ?? 0.0,
                'covered'     => $links[$id]['covered'] ?? false,
                'linked'      => $links[$id]['linked'] ?? false,
                'decision'    => (string) ($decisions[$id]['decision'] ?? self::UNDECIDED),
                'decided_by'  => (int) ($decisions[$id]['users_id'] ?? 0),
                'decided_on'  => (string) ($decisions[$id]['date_mod'] ?? ''),
            ] + $names[$id];
        }

        return $items;
    }

    /**
     * Lignes de coût des contrats, chacune sur sa période.
     *
     * @param array<int, array<string, mixed>> $contracts
     * @return array<int, array{parts: list<Part>, undated: float}>
     */
    private static function contractParts(array $contracts): array
    {
        global $DB;

        $costs = [];
        $iterator = $DB->request([
            'SELECT' => ['contracts_id', 'begin_date', 'end_date', 'cost'],
            'FROM'   => 'glpi_contractcosts',
            'WHERE'  => ['contracts_id' => array_keys($contracts), 'NOT' => ['cost' => 0]],
            'ORDER'  => ['begin_date DESC', 'id DESC'],
        ]);
        foreach ($iterator as $row) {
            $id = (int) $row['contracts_id'];
            $period = NativeCostMath::contractPeriod($row['begin_date'], $row['end_date'], $contracts[$id]);
            $costs[$id] = self::addPart($costs[$id] ?? null, (float) $row['cost'], $period);
        }

        return $costs;
    }

    /**
     * Valeur des licences (onglet Gestion de GLPI), de la mise en service ou, à défaut, de l'achat ou de
     * la commande jusqu'à l'expiration. C'est la valeur de toute la licence, pas d'une unité.
     *
     * @param array<int, array<string, mixed>> $licenses
     * @return array<int, array{parts: list<Part>, undated: float}>
     */
    private static function licenseParts(array $licenses): array
    {
        global $DB;

        $costs = [];
        $iterator = $DB->request([
            'SELECT' => ['items_id', 'value', 'use_date', 'buy_date', 'order_date', 'sink_time'],
            'FROM'   => Infocom::getTable(),
            'WHERE'  => [
                'itemtype' => SoftwareLicense::class,
                'items_id' => array_keys($licenses),
                'NOT'      => ['value' => 0],
            ],
        ]);
        foreach ($iterator as $row) {
            $id = (int) $row['items_id'];
            $begin = $row['use_date'] ?? $row['buy_date'] ?? $row['order_date'];
            $period = NativeCostMath::licensePeriod($begin, $licenses[$id]['expire'], (int) $row['sink_time']);
            $costs[$id] = self::addPart($costs[$id] ?? null, (float) $row['value'], $period);
        }

        return $costs;
    }

    /**
     * @param array{parts: list<Part>, undated: float}|null $costs
     * @param array{from: string, to: string, rule: string}|null $period
     * @return array{parts: list<Part>, undated: float}
     */
    private static function addPart(?array $costs, float $cost, ?array $period): array
    {
        $costs ??= ['parts' => [], 'undated' => 0.0];
        if ($period === null) {
            $costs['undated'] += $cost;
        } else {
            $costs['parts'][] = ['cost' => $cost] + $period;
        }

        return $costs;
    }

    /**
     * Contrats de GLPI liés à chaque licence : l'un d'eux est-il en cours, l'un d'eux porte-t-il un coût ?
     * Le second point ne dépend pas des droits de la session, sinon les totaux changeraient avec eux.
     *
     * @param array<int, array<string, mixed>> $licenses
     * @return array<int, array{linked: bool, covered: bool}>
     */
    private static function licenseContracts(array $licenses, string $today): array
    {
        global $DB;

        $rows = iterator_to_array($DB->request([
            'SELECT'     => [
                'glpi_contracts_items.items_id AS licenses_id', 'glpi_contracts.id AS contracts_id',
                'begin_date', 'duration', 'periodicity', 'renewal',
            ],
            'FROM'       => 'glpi_contracts_items',
            'INNER JOIN' => ['glpi_contracts' => ['ON' => [
                'glpi_contracts_items' => 'contracts_id', 'glpi_contracts' => 'id',
            ]]],
            'WHERE'      => [
                'glpi_contracts_items.itemtype' => SoftwareLicense::class,
                'glpi_contracts_items.items_id' => array_keys($licenses),
                'glpi_contracts.is_deleted'     => 0,
                'glpi_contracts.is_template'    => 0,
            ],
        ]), false);
        $costly = [];
        if ($rows !== [] && in_array(Contract::class, self::enabledTypes(), true)) {
            $costly = array_column(iterator_to_array($DB->request([
                'SELECT'   => 'contracts_id',
                'DISTINCT' => true,
                'FROM'     => 'glpi_contractcosts',
                'WHERE'    => ['contracts_id' => array_column($rows, 'contracts_id'), 'NOT' => ['cost' => 0]],
            ]), false), 'contracts_id', 'contracts_id');
        }
        $links = [];
        foreach ($rows as $row) {
            $end = NativeCostMath::contractEnd($row, $today);
            $active = (string) $row['begin_date'] <= $today && ($end === '' || $end >= $today);
            $link = $links[(int) $row['licenses_id']] ?? ['linked' => false, 'covered' => false];
            $links[(int) $row['licenses_id']] = [
                'linked'  => $link['linked'] || $active,
                'covered' => $link['covered'] || isset($costly[$row['contracts_id']]),
            ];
        }

        return $links;
    }

    /**
     * Contrats liés à au moins une licence.
     *
     * @param array<int, array<string, mixed>> $contracts
     * @return array<int, array{linked: bool, covered: bool}>
     */
    private static function licensedContracts(array $contracts): array
    {
        global $DB;

        $links = [];
        $iterator = $DB->request([
            'SELECT'     => 'contracts_id',
            'DISTINCT'   => true,
            'FROM'       => 'glpi_contracts_items',
            'INNER JOIN' => ['glpi_softwarelicenses' => ['ON' => [
                'glpi_contracts_items' => 'items_id', 'glpi_softwarelicenses' => 'id',
            ]]],
            'WHERE'      => [
                'itemtype'     => SoftwareLicense::class,
                'contracts_id' => array_keys($contracts),
                'glpi_softwarelicenses.is_deleted' => 0,
            ],
        ]);
        foreach ($iterator as $row) {
            $links[(int) $row['contracts_id']] = ['linked' => true, 'covered' => false];
        }

        return $links;
    }

    /**
     * @param list<int> $ids
     * @return array<int, array<string, mixed>>
     */
    private static function decisions(string $itemtype, array $ids): array
    {
        global $DB;

        $rows = $DB->request([
            'FROM'  => NativeCostTables::DECISIONS,
            'WHERE' => ['itemtype' => $itemtype, 'items_id' => $ids],
        ]);

        return array_column(iterator_to_array($rows, false), null, 'items_id');
    }

    /**
     * Enregistre la décision pour des objets « type:identifiant ». Droit de modifier du plugin, droit de
     * GLPI de lire l'objet et accès à son entité ; les autres sont ignorés.
     *
     * @param list<string> $keys
     * @return int Nombre d'objets enregistrés.
     */
    public static function decide(array $keys, string $decision): int
    {
        global $DB;

        if (!in_array($decision, self::DECISIONS, true) || !Session::haveRight(Menu::RIGHTNAME, UPDATE)) {
            return 0;
        }
        $types = self::types();
        $saved = 0;
        foreach (array_unique($keys) as $key) {
            [$itemtype, $id] = explode(':', $key, 2) + [1 => '0'];
            // Pour GLPI, l'identifiant 0 est un nouvel objet, que can() accepterait.
            if (!in_array($itemtype, $types, true) || (int) $id <= 0) {
                continue;
            }
            $item = new $itemtype();
            if (!$item->can((int) $id, READ) || !Session::haveAccessToEntity((int) $item->fields['entities_id'])) {
                continue;
            }
            $DB->updateOrInsert(NativeCostTables::DECISIONS, [
                'decision' => $decision,
                'users_id' => (int) Session::getLoginUserID(),
                'date_mod' => $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s'),
            ], ['itemtype' => $itemtype, 'items_id' => (int) $id]);
            $saved++;
        }

        return $saved;
    }
}
