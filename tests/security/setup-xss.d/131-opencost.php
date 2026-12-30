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

// Issue #131 : cluster OpenCost piégé (nom, coûts des nœuds, namespace, charge de travail, motif d'échec).
$out['opencost'] = $insert('opencostclusters', [
    'entities_id' => $ids['a'], 'name' => $canary, 'url' => 'https://opencost.example.test', 'token' => '',
    'currency' => 'EUR', 'billed_scope' => 'account', 'billed_value' => $canary, 'read_until' => '2019-02-01',
    'last_read' => date('Y-m-d H:i:s'), 'last_success' => date('Y-m-d H:i:s'), 'last_status' => 'error',
    'last_message' => $canary,
]);
$opencostMonth = $insert('opencostmonths', [
    'plugin_finops_opencostclusters_id' => $out['opencost'], 'entities_id' => $ids['a'], 'usage_month' => '2019-01',
    'days' => 31, 'billed_scope' => 'account', 'billed_value' => $canary, 'currency' => 'EUR',
]);
$insert('opencostallocations', [
    'plugin_finops_opencostmonths_id' => $opencostMonth, 'alloc_key' => 'xss', 'cluster' => $canary,
    'namespace' => $canary, 'controller_kind' => $canary, 'controller' => $canary, 'cost' => 10,
]);
