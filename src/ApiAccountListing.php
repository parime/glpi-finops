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
 * Liste commune des comptes lus par une API (Scaleway, OUTSCALE) : ceux des entités de la session, sans
 * leurs clés, avec le message du dernier échec.
 */
trait ApiAccountListing
{
    /**
     * @param list<string>             $columns Colonnes propres au compte, à afficher.
     * @param list<string>             $secrets Colonnes chiffrées : seule leur présence est donnée (keys_set).
     * @param \Closure(string): string $failure Message traduit d'un motif d'échec.
     * @return list<array<string, mixed>>
     */
    private static function accountRows(array $columns, array $secrets, \Closure $failure): array
    {
        global $DB;

        $rows = [];
        $table = self::getTable();
        $iterator = $DB->request([
            'SELECT' => array_merge(['id', 'name', 'entities_id', 'months', 'last_read', 'last_success',
                'last_status AS status', 'last_message'], $columns, $secrets),
            'FROM'   => $table,
            'WHERE'  => (new DbUtils())->getEntitiesRestrictCriteria($table, '', '', false),
            'ORDER'  => 'name',
        ]);
        foreach ($iterator as $row) {
            $row['keys_set'] = true;
            foreach ($secrets as $secret) {
                $row['keys_set'] = $row['keys_set'] && (string) $row[$secret] !== '';
                unset($row[$secret]);
            }
            $row['entity'] = \Dropdown::getDropdownName('glpi_entities', (int) $row['entities_id']);
            $row['failure'] = $row['status'] === OvhAccount::STATUS_ERROR
                ? $failure((string) $row['last_message'])
                : '';
            unset($row['last_message']);
            $rows[] = $row;
        }

        return $rows;
    }
}
