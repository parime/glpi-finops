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
 * Issue #22 : entrée piégée du journal des exports comptables dans l'entité A (devise des totaux
 * écrite sans passer par l'export). Fragment de tests/security/setup.php xss ($insert, $canary,
 * $ids, $out).
 */

$out['accounting_export'] = $insert('accountingexports', [
    'entities_id' => $ids['a'], 'users_id' => 0, 'action' => 'export', 'usage_month' => '2026-03',
    'rows_count' => 1, 'totals' => json_encode([$canary => 1.5]), 'format' => $canary,
    'date_creation' => date('Y-m-d H:i:s'),
]);
