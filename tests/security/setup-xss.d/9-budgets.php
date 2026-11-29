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
 * Issue #9 : budget piégé dans l'entité A (nom, valeur de portée, commentaire écrits sans passer par
 * la validation), avec une alerte dans son historique. Fragment de tests/security/setup.php xss
 * ($insert, $canary, $ids, $out).
 */

$out['budget'] = $insert('costbudgets', [
    'entities_id' => $ids['a'], 'name' => $canary, 'scope_type' => 'provider', 'scope_value' => $canary,
    'period' => 'month', 'amount' => '10.0000', 'currency' => 'EUR', 'warning_threshold' => 80,
    'critical_threshold' => 100, 'alert_projection' => 1, 'is_active' => 1, 'comment' => $canary,
    'last_status' => 'exceeded', 'date_creation' => date('Y-m-d H:i:s'),
]);
$insert('budgetalerts', [
    'plugin_finops_costbudgets_id' => $out['budget'], 'entities_id' => $ids['a'], 'period_key' => date('Y-m'),
    'level' => 'warning', 'amount' => '10.0000', 'consumed' => '42.5000', 'projected' => '60.0000', 'ratio' => 425,
    'currency' => 'EUR', 'date_creation' => date('Y-m-d H:i:s'),
]);
