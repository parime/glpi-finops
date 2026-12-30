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
use DbUtils;
use Group_Item;

/**
 * Éléments de GLPI chargés par lots, une requête par type, pour contrôler les droits de chacun avec
 * can() sans le relire en base.
 */
final class ItemLoader
{
    /**
     * Éléments existants, ni à la corbeille ni gabarits, sans contrôle des droits : à l'appelant d'appeler
     * can() avant d'en montrer quoi que ce soit.
     *
     * @param list<int> $ids
     * @param bool $trashed Avec ceux de la corbeille et les gabarits.
     * @return array<int, CommonDBTM> Par identifiant ; vide pour un type inconnu.
     */
    public static function load(string $itemtype, array $ids, bool $trashed = false): array
    {
        global $DB;

        $rows = [];
        $criteria = self::criteria($itemtype, $ids, $trashed);
        foreach ($criteria === null ? [] : $DB->request($criteria) as $row) {
            $rows[(int) $row['id']] = $row;
        }
        $items = [];
        foreach (self::withGroups($itemtype, $rows) as $id => $row) {
            $item = (new DbUtils())->getItemForItemtype($itemtype);
            if ($item instanceof CommonDBTM) {
                $item->getFromResultSet($row);
                $items[$id] = $item;
            }
        }

        return $items;
    }

    /**
     * Éléments que la session peut lire.
     *
     * @param list<int> $ids
     * @return array<int, CommonDBTM>
     */
    public static function readable(string $itemtype, array $ids, bool $trashed = false): array
    {
        return array_filter(
            self::load($itemtype, $ids, $trashed),
            static fn (CommonDBTM $item): bool => $item->can((int) $item->getID(), READ)
        );
    }

    /**
     * Identifiants des éléments existants, ni à la corbeille ni gabarits.
     *
     * @param list<int> $ids
     * @return list<int>
     */
    public static function existing(string $itemtype, array $ids): array
    {
        global $DB;

        $criteria = self::criteria($itemtype, $ids);

        return $criteria === null ? [] : array_map(
            'intval',
            array_column(iterator_to_array($DB->request(['SELECT' => 'id'] + $criteria), false), 'id')
        );
    }

    /**
     * Groupes de chaque élément, que GLPI lit pour les droits « assigné » et « possédé ».
     *
     * @param array<int, array<string, mixed>> $rows Par identifiant.
     * @return array<int, array<string, mixed>>
     */
    public static function withGroups(string $itemtype, array $rows): array
    {
        global $DB;

        if ($rows === []) {
            return [];
        }
        foreach ($rows as $id => $row) {
            $rows[$id] = ['groups_id' => [], 'groups_id_tech' => []] + $row;
        }
        $iterator = $DB->request([
            'SELECT' => ['items_id', 'groups_id', 'type'],
            'FROM'   => Group_Item::getTable(),
            'WHERE'  => ['itemtype' => $itemtype, 'items_id' => array_keys($rows)],
        ]);
        foreach ($iterator as $link) {
            $field = (int) $link['type'] === Group_Item::GROUP_TYPE_TECH ? 'groups_id_tech' : 'groups_id';
            $rows[(int) $link['items_id']][$field][] = (int) $link['groups_id'];
        }

        return $rows;
    }

    /**
     * @param list<int> $ids
     * @return array<string, mixed>|null
     */
    private static function criteria(string $itemtype, array $ids, bool $trashed = false): ?array
    {
        $ids = array_values(array_unique(array_filter($ids, static fn (int $id): bool => $id > 0)));
        $item = $ids === [] ? false : (new DbUtils())->getItemForItemtype($itemtype);
        if (!$item instanceof CommonDBTM) {
            return null;
        }
        $where = ['id' => $ids];
        if (!$trashed && $item->maybeDeleted()) {
            $where['is_deleted'] = 0;
        }
        if (!$trashed && $item->maybeTemplate()) {
            $where['is_template'] = 0;
        }

        return ['FROM' => $item::getTable(), 'WHERE' => $where];
    }
}
