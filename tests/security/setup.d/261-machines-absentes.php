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
 * Issue #261 : une machine virtuelle facturée absente du parc dans chaque entité.
 * Fragment de tests/security/setup.php (variables $DB, $ids, $a, $b, $add).
 */

use GlpiPlugin\Finops\Install\CostTables;

foreach (['A' => $a, 'B' => $b] as $suffix => $entity) {
    $where = ['entities_id' => $entity, 'provider' => 'finops-securite-parc'];
    $values = [
        'resource' => 'i-0000026' . ($suffix === 'A' ? '1' : '2'), 'service' => 'AmazonEC2',
        'tags' => json_encode(['name' => 'securite-absente-' . strtolower($suffix)]),
        'itemtype' => null, 'items_id' => 0, 'first_seen' => date('Y-m-d'), 'last_seen' => date('Y-m-d'),
    ];
    // Relancé : la ressource repart non rattachée, sans l'ordinateur créé par la passe précédente.
    $DB->delete('glpi_computers', ['name' => 'securite-absente-' . strtolower($suffix)]);
    $DB->updateOrInsert(CostTables::RESOURCES, $where + $values, $where);
    $row = $DB->request(['FROM' => CostTables::RESOURCES, 'WHERE' => $where])->current();
    $ids['missing_' . $suffix] = (int) $row['id'];
}
