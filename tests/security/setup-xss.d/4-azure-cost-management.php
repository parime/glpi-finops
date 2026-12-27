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
 * Issue #4 : abonnement Azure piégé dans l'entité A (nom, motif d'échec, rapport en préparation).
 * Fragment de tests/security/setup.php xss ($insert, $canary, $ids, $out).
 */

$out['azure'] = $insert('azuresubscriptions', [
    'entities_id' => $ids['a'], 'name' => $canary, 'months' => 3, 'max_calls' => 20,
    'tenant_id' => $canary, 'client_id' => '', 'client_secret' => '', 'subscription_id' => $canary,
    'read_until' => '2026-09-01', 'pending_month' => '2026-09', 'pending_after' => date('Y-m-d H:i:s'),
    'last_read' => date('Y-m-d H:i:s'), 'last_status' => 'error', 'last_message' => $canary,
]);
