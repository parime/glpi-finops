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
use Itil_Project;
use Project;
use ProjectTask;
use ProjectTask_Ticket;
use Ticket;

/**
 * Estimation d'un projet avec celles de ses tickets et changements (issue #170). L'appelant a vérifié que le projet est
 * lisible.
 *
 * - Un ticket lié au projet et à une ou plusieurs de ses tâches ne compte qu'une fois.
 * - Chaque ticket ou changement est contrôlé avec can(). Un élément illisible n'est ni nommé ni compté ; le total est
 *   alors annoncé comme partiel, qu'il ait une estimation ou non, pour ne rien révéler.
 * - Un élément ou une tâche à la corbeille ne compte pas. Les sous-projets ont leur propre onglet.
 *
 * @phpstan-import-type Line from EstimateStore
 * @phpstan-import-type Total from EstimatePage
 * @phpstan-type Row array{name: string, url: string, type: string, icon: string, month: Total, year: Total,
 *     is_low: bool}
 */
final class EstimateProject
{
    /**
     * @return array{currency: string, month: Total, year: Total, unknown: int, partial: int, unpriced: int,
     *     is_hidden: bool, rows: list<Row>}|null Null si rien ne s'ajoute à l'estimation du projet.
     */
    public static function of(Project $project): ?array
    {
        $hidden = false;
        $parts = [];
        foreach (self::linked($project) as $itemtype => $ids) {
            $items = ItemLoader::load($itemtype, $ids);
            $readable = array_filter($items, static fn ($item): bool => $item->can((int) $item->getID(), READ));
            $hidden = $hidden || count($readable) < count($items);
            foreach (EstimateStore::ofItems($itemtype, array_keys($readable)) as $id => $estimate) {
                if ($estimate['lines'] !== []) {
                    $parts[] = $estimate + LinkedItem::present($readable[$id])
                        + ['type' => $itemtype::getTypeName(1), 'icon' => $itemtype::getIcon()];
                }
            }
        }
        if ($parts === [] && !$hidden) {
            return null;
        }
        $own = EstimateStore::ofItems(Project::class, [(int) $project->getID()])[(int) $project->getID()] ?? null;
        if ($own !== null && $own['lines'] !== []) {
            array_unshift($parts, $own + ['name' => __('This project', 'finops'), 'url' => '',
                'type' => Project::getTypeName(1), 'icon' => Project::getIcon()]);
        }
        $summary = EstimatePage::summary(array_merge(...array_column($parts, 'lines')));

        return $summary + [
            'unpriced'  => array_sum(array_column($parts, 'unpriced')),
            'is_hidden' => $hidden,
            'rows'      => array_map(static function (array $part) use ($summary): array {
                $own = EstimatePage::summary($part['lines'], $summary['currency']);

                return [
                    'name' => $part['name'], 'url' => $part['url'], 'type' => $part['type'], 'icon' => $part['icon'],
                    'month' => $own['month'], 'year' => $own['year'],
                    'is_low' => $own['unknown'] + $own['partial'] + $part['unpriced'] > 0,
                ];
            }, $parts),
        ];
    }

    /**
     * Tickets et changements liés au projet, et tickets liés à ses tâches, chacun une seule fois.
     *
     * @return array<class-string<Ticket|Change>, list<int>>
     */
    private static function linked(Project $project): array
    {
        global $DB;

        $id = (int) $project->getID();
        $linked = [Ticket::class => [], Change::class => []];
        $iterator = $DB->request([
            'SELECT' => ['itemtype', 'items_id'],
            'FROM'   => Itil_Project::getTable(),
            'WHERE'  => ['projects_id' => $id, 'itemtype' => array_keys($linked)],
            'ORDER'  => 'id',
        ]);
        foreach ($iterator as $row) {
            $linked[(string) $row['itemtype']][] = (int) $row['items_id'];
        }
        $links = ProjectTask_Ticket::getTable();
        $tasks = ProjectTask::getTable();
        $iterator = $DB->request([
            'SELECT'     => $links . '.tickets_id',
            'FROM'       => $links,
            'INNER JOIN' => [$tasks => ['ON' => [$links => 'projecttasks_id', $tasks => 'id']]],
            'WHERE'      => [$tasks . '.projects_id' => $id, $tasks . '.is_deleted' => 0],
        ]);
        foreach ($iterator as $row) {
            $linked[Ticket::class][] = (int) $row['tickets_id'];
        }

        return array_map(static fn (array $ids): array => array_values(array_unique($ids)), $linked);
    }
}
