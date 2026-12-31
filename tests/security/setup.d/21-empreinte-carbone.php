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
 * Issue #21 : empreinte carbone activée, une ligne d'émissions et son import dans l'entité A et dans l'entité B.
 * Fragment de tests/security/setup.php (variables $DB, $ids, $a, $b, $add).
 */

use GlpiPlugin\Finops\Carbon\FactorSets;
use GlpiPlugin\Finops\Config;
use GlpiPlugin\Finops\Install\CarbonTables;

Config::saveCarbon(['carbon_enabled' => 1, 'carbon_factor_set' => FactorSets::BUILTIN]);
foreach (['A' => $a, 'B' => $b] as $suffix => $entity) {
    $file = 'carbone-securite-' . strtolower($suffix) . '.csv';
    $import = $DB->request([
        'FROM' => CarbonTables::IMPORTS, 'WHERE' => ['filename' => $file], 'LIMIT' => 1,
    ])->current();
    if ($import === null) {
        $DB->insert(CarbonTables::IMPORTS, [
            'entities_id' => $entity, 'filename' => $file, 'source' => 'aws', 'lines_created' => 1,
            'date_creation' => date('Y-m-d H:i:s'),
        ]);
        $import = ['id' => $DB->insertId()];
        $DB->insert(CarbonTables::EMISSIONS, [
            'entities_id'   => $entity, 'plugin_finops_carbonimports_id' => (int) $import['id'],
            'provider'      => 'carbone-securite-' . strtolower($suffix), 'account' => 'compte', 'service' => 'Compute',
            'region'        => 'region', 'kg_market' => 1, 'kg_location' => 2,
            'usage_month'   => date('Y-m', strtotime('first day of last month')),
            'model_version' => 'v1', 'source_key' => hash('sha256', 'carbone-securite-' . $suffix),
        ]);
    }
    $ids['carbonimport_' . $suffix] = (int) $import['id'];
}
