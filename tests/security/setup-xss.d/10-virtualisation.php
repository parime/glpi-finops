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

// Issue #10 : plateforme de virtualisation, prix et machine piégés (nom, hôte, cluster, identifiant).
$out['virt'] = $insert('virtplatforms', [
    'entities_id' => $ids['a'], 'kind' => 'proxmox', 'name' => $canary, 'url' => 'https://pve.example.test:8006',
    'currency' => 'EUR', 'login' => '', 'secret' => '', 'last_read' => date('Y-m-d H:i:s'),
    'last_success' => date('Y-m-d H:i:s'), 'last_status' => 'error', 'last_message' => $canary,
]);
$insert('virtprices', [
    'plugin_finops_virtplatforms_id' => $out['virt'], 'scope' => 'host', 'name' => $canary, 'price_vcpu' => 1,
]);
$insert('virtvms', [
    'plugin_finops_virtplatforms_id' => $out['virt'], 'entities_id' => $ids['a'], 'ref' => $canary,
    'resource' => $canary, 'name' => $canary, 'type' => 'vm', 'power' => 'on', 'host' => $canary,
    'cluster' => $canary, 'usage_date' => date('Y-m-d'),
]);
