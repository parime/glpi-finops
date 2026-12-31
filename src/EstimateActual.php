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

use Change;
use Change_Item;
use CommonDBTM;
use Item_Project;
use Item_Ticket;
use Project;

/**
 * Coût réel à côté de l'estimation (issue #170), sans aucun lien nouveau : les éléments déjà liés au ticket, au
 * changement ou au projet (onglet Éléments de GLPI), auxquels des ressources de coût sont rattachées dans FinOps.
 * Montants lus par CostApi, donc avec ses droits et ses entités.
 *
 * @phpstan-type Actual array{month: string, total: float, uncounted: list<array{currency: string, amount: float}>,
 *     items: list<array{name: string, url: string}>}
 */
final class EstimateActual
{
    /** Derniers mois complets regardés. */
    public const MONTHS = 3;

    /**
     * Coût du dernier mois complet connu, dans la devise de l'estimation ; null sans élément lié ou sans coût.
     *
     * @return Actual|null
     */
    public static function of(CommonDBTM $item, string $currency, ?string $today = null): ?array
    {
        $first = substr($today ?? date('Y-m-d'), 0, 7) . '-01';
        $from = date('Y-m', (int) strtotime($first . ' -' . self::MONTHS . ' months'));
        $to = date('Y-m', (int) strtotime($first . ' -1 month'));
        $rows = [];
        foreach (self::linked($item) as $itemtype => $ids) {
            $rows = [...$rows, ...CostApi::forItems($itemtype, $ids, $from, $to)];
        }
        if ($rows === []) {
            return null;
        }
        $month = max(array_column($rows, 'month'));
        $amounts = [];
        $items = [];
        foreach ($rows as $row) {
            if ($row['month'] === $month) {
                $amounts[$row['currency']][$month] = ($amounts[$row['currency']][$month] ?? 0.0) + $row['cost'];
                $items[$row['itemtype']][$row['items_id']] = $row['items_id'];
            }
        }
        $names = [];
        foreach ($items as $itemtype => $ids) {
            foreach (ItemLoader::readable($itemtype, array_values($ids), true) as $linked) {
                $names[] = LinkedItem::present($linked);
            }
        }

        return ['month' => $month, 'items' => $names] + PurchaseBudget::converted($amounts, $currency);
    }

    /**
     * @return array<string, list<int>> Par type d'élément qui peut porter un coût.
     */
    private static function linked(CommonDBTM $item): array
    {
        global $DB;

        [$table, $field] = match (true) {
            $item instanceof Change  => [Change_Item::getTable(), 'changes_id'],
            $item instanceof Project => [Item_Project::getTable(), 'projects_id'],
            default                  => [Item_Ticket::getTable(), 'tickets_id'],
        };
        $linked = [];
        $iterator = $DB->request([
            'SELECT' => ['itemtype', 'items_id'],
            'FROM'   => $table,
            'WHERE'  => [$field => (int) $item->getID(), 'itemtype' => CostApi::itemtypes()],
        ]);
        foreach ($iterator as $row) {
            $linked[(string) $row['itemtype']][] = (int) $row['items_id'];
        }

        return $linked;
    }
}
