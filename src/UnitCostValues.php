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
use GlpiPlugin\Finops\Install\UnitCostTables;
use SavedSearch;
use Session;
use Throwable;

/**
 * Valeurs mensuelles des métriques métier (issue #167) : saisies, importées ou comptées dans GLPI
 * sur les seules entités de la métrique. Les utilisateurs, les postes et les recherches enregistrées
 * ne se comptent que tels qu'ils sont aujourd'hui (valeur du mois en cours) ; les tickets résolus se
 * comptent pour n'importe quel mois.
 */
final class UnitCostValues
{
    public const ORIGIN_MANUAL = 'manual';
    public const ORIGIN_CSV = 'csv';
    public const ORIGIN_GLPI = 'glpi';

    /**
     * @return array<string, array{value: float, origin: string}> Indexé par mois.
     */
    public static function all(int $metric): array
    {
        global $DB;

        $values = [];
        $iterator = $DB->request([
            'FROM'  => UnitCostTables::VALUES,
            'WHERE' => ['plugin_finops_businessmetrics_id' => $metric],
        ]);
        foreach ($iterator as $row) {
            $values[(string) $row['month']] = ['value' => (float) $row['value'], 'origin' => (string) $row['origin']];
        }

        return $values;
    }

    public static function set(int $metric, string $month, float $value, string $origin): void
    {
        global $DB;

        $key = ['plugin_finops_businessmetrics_id' => $metric, 'month' => $month];
        $now = $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s');
        $data = [
            'value'    => $value,
            'origin'   => $origin,
            'users_id' => (int) Session::getLoginUserID(),
            'date_mod' => $now,
        ];
        if (countElementsInTable(UnitCostTables::VALUES, $key) > 0) {
            $DB->update(UnitCostTables::VALUES, $data, $key);
        } else {
            $DB->insert(UnitCostTables::VALUES, $key + $data + ['date_creation' => $now]);
        }
    }

    public static function delete(int $metric, string $month): void
    {
        global $DB;

        $DB->delete(UnitCostTables::VALUES, ['plugin_finops_businessmetrics_id' => $metric, 'month' => $month]);
    }

    /**
     * Compte dans GLPI et enregistre : le mois de $today, ou pour les tickets les $months derniers
     * mois. Une recherche enregistrée a besoin d'une session qui la lit et voit tout le périmètre
     * (jamais par la tâche automatique).
     *
     * @param array<string, mixed> $metric
     * @return int Nombre de mois enregistrés.
     */
    public static function compute(array $metric, string $today, int $months = 2): int
    {
        $source = (string) $metric['source'];
        if ($source === BusinessMetric::SOURCE_MANUAL) {
            return 0;
        }
        $entities = BusinessMetric::perimeter($metric);
        $targets = $source === BusinessMetric::SOURCE_TICKETS
            ? UnitCostMath::months($today, $months)
            : [substr($today, 0, 7)];
        $done = 0;
        foreach ($targets as $month) {
            $count = match ($source) {
                BusinessMetric::SOURCE_USERS     => self::users($entities, $today),
                BusinessMetric::SOURCE_COMPUTERS => countElementsInTable('glpi_computers', [
                    'entities_id' => $entities,
                    'is_deleted'  => 0,
                    'is_template' => 0,
                ]),
                BusinessMetric::SOURCE_TICKETS   => self::tickets($entities, $month),
                default                          => self::search($metric),
            };
            if ($count === null) {
                continue;
            }
            self::set((int) $metric['id'], $month, (float) $count, self::ORIGIN_GLPI);
            $done++;
        }

        return $done;
    }

    /**
     * Comptes actifs, non supprimés, dans leurs dates de validité, habilités sur une entité du
     * périmètre.
     *
     * @param list<int> $entities
     */
    private static function users(array $entities, string $today): int
    {
        global $DB;

        $row = $DB->request([
            'SELECT'     => 'glpi_users.id',
            'DISTINCT'   => true,
            'COUNT'      => 'cpt',
            'FROM'       => 'glpi_users',
            'INNER JOIN' => ['glpi_profiles_users' => ['ON' => [
                'glpi_profiles_users' => 'users_id',
                'glpi_users'          => 'id',
            ]]],
            'WHERE'      => [
                'glpi_profiles_users.entities_id' => $entities,
                'glpi_users.is_active'            => 1,
                'glpi_users.is_deleted'           => 0,
                ['OR' => [
                    ['glpi_users.begin_date' => null],
                    ['glpi_users.begin_date' => ['<=', $today . ' 23:59:59']],
                ]],
                ['OR' => [
                    ['glpi_users.end_date' => null],
                    ['glpi_users.end_date' => ['>=', $today . ' 00:00:00']],
                ]],
            ],
        ])->current();

        return (int) ($row['cpt'] ?? 0);
    }

    /**
     * Tickets non supprimés du périmètre dont la date de résolution tombe dans le mois.
     *
     * @param list<int> $entities
     */
    private static function tickets(array $entities, string $month): int
    {
        $bounds = UnitCostMath::bounds($month);

        return countElementsInTable('glpi_tickets', [
            'entities_id' => $entities,
            'is_deleted'  => 0,
            ['solvedate' => ['>=', $bounds['start'] . ' 00:00:00']],
            ['solvedate' => ['<=', $bounds['end'] . ' 23:59:59']],
        ]);
    }

    /**
     * Type d'objets d'une recherche enregistrée que la session peut lire et compter par entité ; null
     * sinon.
     *
     * @return class-string<CommonDBTM>|null
     */
    public static function searchableItemtype(int $id): ?string
    {
        $search = new SavedSearch();
        if ($id <= 0 || !$search->can($id, READ) || (int) $search->fields['type'] !== SavedSearch::SEARCH) {
            return null;
        }
        $itemtype = (string) $search->fields['itemtype'];
        $item = getItemForItemtype($itemtype);
        if (!$item instanceof CommonDBTM || !$item->isEntityAssign() || !$itemtype::canView()) {
            return null;
        }

        return $itemtype;
    }

    /**
     * Résultats de la recherche enregistrée, entités actives réduites au périmètre le temps du
     * comptage.
     *
     * @param array<string, mixed> $metric
     */
    private static function search(array $metric): ?int
    {
        $id = (int) $metric['savedsearches_id'];
        if (!Session::getLoginUserID() || !BusinessMetric::covered($metric) || self::searchableItemtype($id) === null) {
            return null;
        }
        $search = new SavedSearch();
        $search->getFromDB($id);
        $keys = ['glpiactiveentities', 'glpiactiveentities_string', 'glpiactive_entity', 'glpishowallentities'];
        $saved = array_intersect_key($_SESSION, array_flip($keys));
        $entities = BusinessMetric::perimeter($metric);
        $_SESSION['glpiactiveentities'] = array_combine($entities, $entities);
        $_SESSION['glpiactiveentities_string'] = "'" . implode("', '", $entities) . "'";
        $_SESSION['glpiactive_entity'] = (int) $metric['entities_id'];
        $_SESSION['glpishowallentities'] = 0;
        try {
            $data = $search->execute(true);
        } catch (Throwable $e) {
            \Toolbox::logInFile('php-errors', 'FinOps saved search #' . $id . ': ' . $e->getMessage() . "\n");

            return null;
        } finally {
            foreach ($saved as $key => $value) {
                $_SESSION[$key] = $value;
            }
        }
        $total = $data['data']['totalcount'] ?? null;

        return is_numeric($total) ? (int) $total : null;
    }
}
