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

/**
/**
 * Issue #156 : un frais forfaitaire par entité (A et B), daté du mois précédent. Les tickets sans contrat
 * viennent de setup.d/166. Fragment de tests/security/setup.php (variables $DB, $ids, $a, $b, $add).
 */

$feeDay = date('Y-m-10', (int) strtotime('first day of last month'));
foreach (['A' => $a, 'B' => $b] as $suffix => $entity) {
    $feeWhere = ['name' => 'Frais securite ' . $suffix, 'entities_id' => $entity];
    $fee = $DB->request([
        'FROM'  => 'glpi_plugin_finops_supportfees',
        'WHERE' => $feeWhere,
        'LIMIT' => 1,
    ])->current();
    if ($fee === null) {
        $DB->insert('glpi_plugin_finops_supportfees', $feeWhere + [
            'fee_date' => $feeDay, 'type' => 'travel', 'amount' => '45.0000', 'currency' => 'EUR',
        ]);
    }
    $ids['fee_' . $suffix] = $fee === null ? (int) $DB->insertId() : (int) $fee['id'];
}
