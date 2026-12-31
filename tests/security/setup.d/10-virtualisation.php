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

// Issue #10 : une plateforme de virtualisation par entité, avec une machine d'inventaire. Aucune lecture réelle.

use GlpiPlugin\Finops\Install\VirtualTables;

foreach (['A' => $a, 'B' => $b] as $suffix => $entity) {
    $name = 'finops-virt-securite-' . strtolower($suffix);
    $row = $DB->request(['FROM' => VirtualTables::PLATFORMS, 'WHERE' => ['name' => $name], 'LIMIT' => 1])->current();
    if ($row === null) {
        $key = new GLPIKey();
        $DB->insert(VirtualTables::PLATFORMS, [
            'entities_id'  => $entity,
            'kind'         => 'proxmox',
            'name'         => $name,
            'url'          => 'https://pve-' . strtolower($suffix) . '.example.test:8006',
            'login'        => $key->encrypt('securiteVirtLogin' . $suffix),
            'secret'       => $key->encrypt('securiteVirtSecret' . $suffix),
            'currency'     => 'EUR',
            'last_read'    => date('Y-m-d H:i:s'),
            'last_success' => date('Y-m-d H:i:s'),
            'last_status'  => 'ok',
        ]);
        $ids['virt_' . $suffix] = (int) $DB->insertId();
        $DB->insert(VirtualTables::VMS, [
            VirtualTables::FOREIGN_KEY => $ids['virt_' . $suffix],
            'entities_id'              => $entity,
            'ref'                      => 'qemu/100',
            'resource'                 => 'vm-virt-securite-' . strtolower($suffix),
            'name'                     => 'vm-virt-securite-' . strtolower($suffix),
            'type'                     => 'vm',
            'power'                    => 'on',
            'usage_date'               => date('Y-m-d'),
        ]);
        $ids['virtvm_' . $suffix] = (int) $DB->insertId();
    } else {
        $ids['virt_' . $suffix] = (int) $row['id'];
        $vm = $DB->request([
            'FROM'  => VirtualTables::VMS,
            'WHERE' => [VirtualTables::FOREIGN_KEY => (int) $row['id']],
            'LIMIT' => 1,
        ])->current();
        $ids['virtvm_' . $suffix] = (int) ($vm['id'] ?? 0);
    }
}
