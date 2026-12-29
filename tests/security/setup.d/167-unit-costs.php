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
 * Issue #167 : une métrique manuelle par entité (A et B) avec la valeur du mois précédent.
 * Fragment de tests/security/setup.php (variables $DB, $ids, $a, $b, $add).
 */

use GlpiPlugin\Finops\BusinessMetric;
use GlpiPlugin\Finops\Install\UnitCostTables;

foreach (['A' => $a, 'B' => $b] as $suffix => $entity) {
    $name = 'Metrique securite ' . $suffix;
    $metric = $DB->request(['FROM' => UnitCostTables::METRICS, 'WHERE' => ['name' => $name], 'LIMIT' => 1])->current();
    $ids['metric_' . $suffix] = $metric !== null ? (int) $metric['id'] : $add(new BusinessMetric(), [
        'entities_id' => $entity, 'name' => $name, 'unit' => 'poste', 'source' => 'manual',
        'scope_type' => 'entity', 'currency' => 'EUR',
    ]);
}
