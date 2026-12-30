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
 * Issue #169 : vue piégée dans l'entité A (nom et filtres écrits sans passer par la validation).
 * Fragment de tests/security/setup.php xss ($insert, $canary, $ids, $out).
 */

$out['view'] = $insert('costviews', [
    'entities_id' => $ids['a'], 'name' => $canary, 'users_id' => (int) Session::getLoginUserID(),
    'group_by' => 'service', 'period' => 'last_12_months', 'frequency' => 'weekly',
    'date_creation' => date('Y-m-d H:i:s'),
]);
$out['view_filter'] = $insert('costviews', [
    'entities_id' => $ids['a'], 'name' => $canary, 'users_id' => (int) Session::getLoginUserID(),
    'group_by' => 'resource', 'period' => 'last_12_months', 'provider' => $canary, 'account' => $canary,
    'service' => $canary, 'date_creation' => date('Y-m-d H:i:s'),
]);
$insert('costviewsendings', [
    'plugin_finops_costviews_id' => $out['view'], 'users_id' => (int) Session::getLoginUserID(),
    'period_key' => '2026-W01', 'status' => 'queued', 'date_creation' => date('Y-m-d H:i:s'),
]);
