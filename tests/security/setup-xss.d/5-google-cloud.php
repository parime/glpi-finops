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
 * Issue #5 : connexion Google Cloud piégée dans l'entité A (nom, table, projet,
 * adresse du compte de service, motif d'échec, projets et zones des recommandations, issue #263). Fragment de
 * tests/security/setup.php xss ($insert, $canary, $ids, $out).
 */

$out['gcp'] = $insert('gcpaccounts', [
    'entities_id' => $ids['a'], 'name' => $canary, 'billing_table' => $canary,
    'job_project' => mb_substr($canary, 0, 64), 'client_email' => $canary, 'months' => 2, 'max_gib' => 10,
    'service_key' => '', 'estimated_bytes' => 1, 'date_estimate' => date('Y-m-d H:i:s'),
    'read_recommendations' => 1, 'reco_projects' => $canary, 'reco_zones' => $canary, 'reco_status' => 'error',
    'reco_message' => 'reco_forbidden|' . $canary, 'reco_last_read' => date('Y-m-d H:i:s'),
    'last_read' => date('Y-m-d H:i:s'), 'last_status' => 'error', 'last_message' => $canary,
]);
