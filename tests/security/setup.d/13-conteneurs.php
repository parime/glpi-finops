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

// Issue #13 : un hôte de conteneurs et un service par entité, si l'Inventaire Docker est installé (il ne l'est pas
// dans la CI : la page dit alors ce qui manque). Fragment de tests/security/setup.php ($DB, $ids, $a, $b).

use GlpiPlugin\Finops\DockerBridge;
use GlpiPlugin\Finops\Install\CostTables;

if ((new DockerBridge())->isSupported()) {
    $month = (new DateTimeImmutable('first day of last month'))->format('Y-m');
    foreach (['A' => $a, 'B' => $b] as $suffix => $entity) {
        $computer = $ids['computer_' . $suffix];
        $DB->updateOrInsert(DockerBridge::CONNECTIONS, ['entities_id' => $entity, 'is_active' => 0], [
            'name' => 'Conteneurs securite ' . $suffix,
        ]);
        $connection = (int) $DB->request([
            'SELECT' => 'id', 'FROM' => DockerBridge::CONNECTIONS,
            'WHERE'  => ['name' => 'Conteneurs securite ' . $suffix],
        ])->current()['id'];
        $source = ['plugin_dockerinventory_connections_id' => $connection];
        $DB->updateOrInsert(DockerBridge::NODES, [
            'hostname' => 'hote-' . $suffix, 'role' => 'standalone', 'endpoint_uid' => 1, 'computers_id' => $computer,
        ], $source + ['node_uid' => 'securite-13']);
        $DB->updateOrInsert(DockerBridge::SERVICES, [
            'name' => 'Conteneur securite ' . $suffix, 'entities_id' => $entity, 'endpoint_uid' => 1,
            'running_replicas' => 1, 'kind' => 'compose',
            'resources' => '{"cpu_request":1000000,"mem_request":1073741824}',
        ], $source + ['service_uid' => 'securite-13']);
        $link = ['itemtype' => 'Computer', 'items_id' => $computer];
        $DB->updateOrInsert('glpi_items_deviceprocessors', ['nbcores' => 2], $link);
        $DB->updateOrInsert('glpi_items_devicememories', ['size' => 4096], $link);
        $resource = ['entities_id' => $entity, 'provider' => 'conteneurs', 'resource' => 'securite-13-' . $suffix];
        $DB->updateOrInsert(CostTables::RESOURCES, $link, $resource);
        $DB->updateOrInsert(CostTables::LINES, $resource + [
            'usage_month' => $month, 'usage_date' => $month . '-01', 'cost' => 731.6, 'currency' => 'EUR',
        ], ['entities_id' => $entity, 'source_key' => 'securite-13-' . $suffix]);
    }
}
