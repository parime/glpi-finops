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
 * Issue #21 : émissions, import et jeu de facteurs piégés (écrits sans passer par la validation).
 * Fragment de tests/security/setup.php xss ($insert, $canary, $ids, $out).
 */

use GlpiPlugin\Finops\Carbon\FactorSets;
use GlpiPlugin\Finops\Config;

Config::saveCarbon(['carbon_enabled' => 1, 'carbon_factor_set' => FactorSets::BUILTIN]);
$out['carbonimport'] = $insert('carbonimports', [
    'entities_id' => $ids['a'], 'filename' => $canary, 'source' => 'aws', 'lines_created' => 1,
    'date_creation' => date('Y-m-d H:i:s'),
]);
$insert('carbonemissions', [
    'entities_id'   => $ids['a'], 'plugin_finops_carbonimports_id' => $out['carbonimport'],
    'provider'      => substr($canary, 0, 64), 'account' => $canary, 'service' => $canary, 'region' => $canary,
    'usage_month'   => date('Y-m', strtotime('first day of last month')),
    'kg_market'     => 1, 'kg_location' => 2, 'model_version' => substr($canary, 0, 32),
    'source_key'    => hash('sha256', 'carbone-xss'),
]);
$insert('carbonfactorsets', [
    'name' => $canary, 'version' => '1', 'published_on' => '2018-01-01', 'source' => $canary, 'license' => $canary,
    'date_creation' => date('Y-m-d H:i:s'),
]);
