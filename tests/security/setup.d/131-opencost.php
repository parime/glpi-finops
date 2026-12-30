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

// Issue #131 : un cluster OpenCost par entité, avec un mois lu. Aucune lecture réelle.

use GlpiPlugin\Finops\Install\CostTables;
use GlpiPlugin\Finops\Install\OpenCostTables;

foreach (['A' => $a, 'B' => $b] as $suffix => $entity) {
    $name = 'finops-opencost-securite-' . strtolower($suffix);
    $namespace = 'namespace-securite-' . strtolower($suffix);
    $row = $DB->request(['FROM' => OpenCostTables::CLUSTERS, 'WHERE' => ['name' => $name], 'LIMIT' => 1])->current();
    if ($row !== null) {
        $ids['opencost_' . $suffix] = (int) $row['id'];
        continue;
    }
    $DB->insert(OpenCostTables::CLUSTERS, [
        'entities_id'  => $entity,
        'name'         => $name,
        'url'          => 'https://opencost-' . strtolower($suffix) . '.example.test',
        'token'        => (new GLPIKey())->encrypt('securiteOpenCostToken' . $suffix),
        'currency'     => 'EUR',
        'read_until'   => '2019-02-01',
        'last_read'    => date('Y-m-d H:i:s'),
        'last_success' => date('Y-m-d H:i:s'),
        'last_status'  => 'ok',
    ]);
    $id = (int) $DB->insertId();
    $ids['opencost_' . $suffix] = $id;
    $DB->insert(OpenCostTables::MONTHS, [
        'plugin_finops_opencostclusters_id' => $id, 'entities_id' => $entity, 'usage_month' => '2019-01', 'days' => 31,
    ]);
    $DB->insert(OpenCostTables::ALLOCATIONS, [
        'plugin_finops_opencostmonths_id' => (int) $DB->insertId(), 'alloc_key' => 'securite', 'cluster' => 'c',
        'namespace' => $namespace, 'controller_kind' => 'deployment', 'controller' => 'web', 'cost' => 10,
    ]);
    $DB->insert(CostTables::RESOURCES, [
        'entities_id' => $entity, 'provider' => 'opencost', 'account' => $name, 'service' => $namespace,
        'resource' => 'opencost-' . $id . '/c/' . $namespace,
    ]);
}
