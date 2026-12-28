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
 * Issue #132 : recommandation piégée (tous les textes venus du fournisseur et le motif portent la
 * charge $canary). Fragment de tests/security/setup.php xss.
 */

$out['recommendation'] = $insert('providerrecommendations', [
    'entities_id' => $ids['a'], 'source' => 'aws_coh', 'source_id' => 0,
    'external_key' => hash('sha256', 'xss-reco-' . microtime()), 'external_id' => $canary,
    'provider' => 'aws', 'account' => $canary, 'region' => $canary, 'resource' => $canary,
    'resource_type' => $canary, 'action' => $canary, 'summary' => $canary, 'target' => $canary,
    'effort' => substr($canary, 0, 32), 'monthly_savings' => '3.0000', 'currency' => 'EUR',
    'provider_status' => substr($canary, 0, 32), 'is_active' => 1, 'status' => 'dismissed',
    'status_reason' => $canary, 'date_creation' => date('Y-m-d H:i:s'),
]);
