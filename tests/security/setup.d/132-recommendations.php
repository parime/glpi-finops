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
 * Issue #132 : une recommandation d'économies fictive par entité (aucun appel aux fournisseurs).
 * Fragment de tests/security/setup.php ($DB, $ids, $a, $b).
 */

use GlpiPlugin\Finops\Install\RecommendationTables;

foreach (['A' => $a, 'B' => $b] as $suffix => $entity) {
    $resource = 'securite-reco-' . strtolower($suffix);
    $row = $DB->request([
        'FROM'  => RecommendationTables::RECOMMENDATIONS,
        'WHERE' => ['resource' => $resource],
        'LIMIT' => 1,
    ])->current();
    if ($row === null) {
        $DB->insert(RecommendationTables::RECOMMENDATIONS, [
            'entities_id'     => $entity,
            'source'          => 'aws_coh',
            'source_id'       => 0,
            'external_key'    => hash('sha256', $resource),
            'external_id'     => $resource,
            'provider'        => 'aws',
            'account'         => '000000000000',
            'resource'        => $resource,
            'resource_type'   => 'Ec2Instance',
            'action'          => 'Rightsize',
            'summary'         => 'm5.xlarge',
            'target'          => 'm5.large',
            'monthly_savings' => '12.5000',
            'currency'        => 'EUR',
            'is_active'       => 1,
            'status'          => 'review',
            'date_creation'   => date('Y-m-d H:i:s'),
        ]);
        $ids['reco_' . $suffix] = (int) $DB->insertId();
    } else {
        $ids['reco_' . $suffix] = (int) $row['id'];
    }
}
