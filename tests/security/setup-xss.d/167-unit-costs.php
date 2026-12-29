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
 * Issue #167 : métrique piégée dans l'entité A (nom, unité, portée, commentaire écrits sans passer
 * par la validation). Fragment de tests/security/setup.php xss ($insert, $canary, $ids, $out).
 */

$out['metric'] = $insert('businessmetrics', [
    'entities_id' => $ids['a'], 'name' => $canary, 'unit' => $canary, 'source' => 'manual',
    'scope_type' => 'provider', 'scope_value' => $canary, 'currency' => 'EUR', 'is_active' => 1,
    'comment' => $canary, 'date_creation' => date('Y-m-d H:i:s'),
]);
$insert('metricalerts', [
    'plugin_finops_businessmetrics_id' => $out['metric'], 'entities_id' => $ids['a'], 'month' => date('Y-m'),
    'level' => 'threshold', 'unit_cost' => '2.000000', 'cost' => '20.0000', 'quantity' => '10.0000',
    'currency' => 'EUR', 'date_creation' => date('Y-m-d H:i:s'),
]);
