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

// Issue #172 : locataire et produit Microsoft 365 piégés dans l'entité A. Fragment de
// tests/security/setup.php xss ($insert, $canary, $ids, $out).

$out['m365'] = $insert('m365tenants', [
    'entities_id' => $ids['a'], 'name' => $canary, 'tenant_id' => $canary, 'client_id' => '',
    'client_secret' => '', 'last_read' => date('Y-m-d H:i:s'), 'last_status' => 'error',
    'last_message' => $canary, 'disabled_status' => 'error', 'disabled_message' => $canary,
]);
$out['m365_license'] = $insert('m365licenses', [
    'plugin_finops_m365tenants_id' => $out['m365'], 'entities_id' => $ids['a'], 'sku_id' => substr($canary, 0, 36),
    'sku_part_number' => $canary, 'applies_to' => 'User', 'capability_status' => substr($canary, 0, 32),
    'enabled' => 10, 'consumed' => 4, 'unit_price' => '2.5000', 'currency' => 'EUR',
]);
