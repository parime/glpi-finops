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

use DbUtils;

/**
 * Noms affichés par les coûts du support (issue #166), lus en une requête par table et non un par
 * un : un rapport peut citer des milliers de demandeurs. Un identifiant sans ligne (supprimé de
 * GLPI) garde un nom lisible.
 */
final class SupportNames
{
    /**
     * @param list<int> $ids
     * @return array<int, string>
     */
    public static function users(array $ids): array
    {
        global $DB;

        $names = self::unknown($ids);
        if ($names !== []) {
            $rows = $DB->request([
                'SELECT' => ['id', 'name', 'realname', 'firstname'],
                'FROM'   => 'glpi_users',
                'WHERE'  => ['id' => array_keys($names)],
            ]);
            foreach ($rows as $row) {
                $names[(int) $row['id']] = (new DbUtils())->formatUserName(
                    (int) $row['id'],
                    $row['name'],
                    $row['realname'],
                    $row['firstname']
                );
            }
        }

        return $names;
    }

    /**
     * Noms complets d'une table arborescente (entités, groupes, catégories).
     *
     * @param list<int> $ids
     * @return array<int, string>
     */
    public static function tree(string $table, array $ids): array
    {
        global $DB;

        $names = self::unknown($ids);
        if ($names !== []) {
            $rows = $DB->request([
                'SELECT' => ['id', 'completename'],
                'FROM'   => $table,
                'WHERE'  => ['id' => array_keys($names)],
            ]);
            foreach ($rows as $row) {
                $names[(int) $row['id']] = (string) $row['completename'];
            }
        }

        return $names;
    }

    /**
     * @param list<int> $ids
     * @return array<int, string>
     */
    private static function unknown(array $ids): array
    {
        $names = [];
        foreach ($ids as $id) {
            $names[$id] = sprintf(__('Deleted from GLPI (ID %d)', 'finops'), $id);
        }

        return $names;
    }
}
