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

// Issue #16 : une application par entité, avec un coût du mois dernier. Celle de A contient aussi un
// ordinateur de B, que seul le super-administrateur peut lire. Fragment de tests/security/setup.php
// ($DB, $ids, $a, $b, $add).

use GlpiPlugin\Finops\Install\CostTables;

$month = (new DateTimeImmutable('first day of last month'))->format('Y-m');
foreach (['A' => $a, 'B' => $b] as $suffix => $entity) {
    $name = 'Application cout securite ' . $suffix;
    $appliance = new Appliance();
    if (!$appliance->getFromDBByCrit(['name' => $name])) {
        $add($appliance, ['name' => $name, 'entities_id' => $entity]);
        $add(new Appliance_Item(), [
            'appliances_id' => $appliance->getID(), 'itemtype' => 'Computer', 'items_id' => $ids['computer_B'],
        ]);
    }
    $ids['appliance_cost_' . $suffix] = (int) $appliance->getID();
    $resource = ['entities_id' => $entity, 'provider' => 'service', 'resource' => 'securite-16-' . $suffix];
    $DB->updateOrInsert(
        CostTables::RESOURCES,
        ['itemtype' => 'Appliance', 'items_id' => $appliance->getID()],
        $resource
    );
    $DB->updateOrInsert(CostTables::LINES, $resource + [
        'usage_month' => $month, 'usage_date' => $month . '-01', 'cost' => 321.45, 'currency' => 'EUR',
    ], ['entities_id' => $entity, 'source_key' => 'securite-16-' . $suffix]);
}
