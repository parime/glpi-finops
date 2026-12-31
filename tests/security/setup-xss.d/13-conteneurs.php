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

// Issue #13 : service, pile et hôte au nom piégé, si l'Inventaire Docker est installé. Fragment de
// tests/security/setup.php xss ($DB, $canary, $ids).

use GlpiPlugin\Finops\DockerBridge;

if ((new DockerBridge())->isSupported()) {
    $DB->insert(DockerBridge::CONNECTIONS, ['name' => $canary, 'entities_id' => $ids['a'], 'is_active' => 0]);
    $source = ['plugin_dockerinventory_connections_id' => (int) $DB->insertId(), 'endpoint_uid' => 1];
    $DB->insert(DockerBridge::NODES, $source + ['node_uid' => 'xss-13', 'hostname' => $canary, 'role' => 'standalone']);
    $DB->insert(DockerBridge::SERVICES, $source + [
        'service_uid' => 'xss-13', 'name' => $canary, 'stack_name' => $canary, 'entities_id' => $ids['a'],
    ]);
}
