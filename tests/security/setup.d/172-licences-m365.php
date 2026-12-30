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

// Issue #172 : un locataire Microsoft 365 et un produit par entité, secret fictif. Aucune lecture réelle.
// Fragment de tests/security/setup.php ($DB, $ids, $a, $b).

use GlpiPlugin\Finops\Install\M365Tables;

foreach (['A' => $a, 'B' => $b] as $suffix => $entity) {
    $name = 'finops-m365-securite-' . strtolower($suffix);
    $row = $DB->request(['FROM' => M365Tables::TENANTS, 'WHERE' => ['name' => $name], 'LIMIT' => 1])->current();
    if ($row === null) {
        $DB->insert(M365Tables::TENANTS, [
            'entities_id'   => $entity,
            'name'          => $name,
            'tenant_id'     => '00000000-0000-0000-0000-00000000000' . ($suffix === 'A' ? '1' : '2'),
            'client_id'     => '00000000-0000-0000-0000-00000000001' . ($suffix === 'A' ? '1' : '2'),
            'client_secret' => (new GLPIKey())->encrypt('securiteM365Secret/' . $suffix . '0000000000'),
        ]);
        $tenantId = (int) $DB->insertId();
        $DB->insert(M365Tables::LICENSES, [
            'plugin_finops_m365tenants_id' => $tenantId, 'entities_id' => $entity,
            'sku_id' => '00000000-0000-0000-0000-000000000099', 'sku_part_number' => 'PRODUIT_' . $suffix,
            'applies_to' => 'User', 'enabled' => 10, 'consumed' => 4,
        ]);
    } else {
        $tenantId = (int) $row['id'];
    }
    $license = $DB->request([
        'FROM' => M365Tables::LICENSES, 'WHERE' => ['plugin_finops_m365tenants_id' => $tenantId], 'LIMIT' => 1,
    ])->current();
    $ids['m365_' . $suffix] = $tenantId;
    $ids['m365_license_' . $suffix] = (int) $license['id'];
}
