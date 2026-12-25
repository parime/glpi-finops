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
 * Issue #3 : compte AWS Cost Explorer piégé dans l'entité A (nom, motif d'échec). Fragment de
 * tests/security/setup.php xss ($insert, $canary, $ids, $out).
 */

$out['aws'] = $insert('awsaccounts', [
    'entities_id' => $ids['a'], 'name' => $canary, 'months' => 3, 'max_calls' => 5,
    'access_key_id' => '', 'secret_access_key' => '', 'read_until' => '2026-09-01',
    'last_read' => date('Y-m-d H:i:s'), 'last_status' => 'error', 'last_message' => $canary,
]);
