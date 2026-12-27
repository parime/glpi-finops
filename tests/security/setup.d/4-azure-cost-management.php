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
 * Issue #4 : un abonnement Azure par entité, au secret fictif (jamais utilisé : aucune requête vers
 * Azure pendant les tests). Fragment de tests/security/setup.php ($DB, $ids, $a, $b).
 */

use GlpiPlugin\Finops\Install\AzureTables;

foreach (['A' => $a, 'B' => $b] as $suffix => $entity) {
    $name = 'finops-azure-securite-' . strtolower($suffix);
    $row = $DB->request(['FROM' => AzureTables::SUBSCRIPTIONS, 'WHERE' => ['name' => $name], 'LIMIT' => 1])->current();
    if ($row === null) {
        $DB->insert(AzureTables::SUBSCRIPTIONS, [
            'entities_id'     => $entity,
            'name'            => $name,
            'tenant_id'       => '00000000-0000-0000-0000-00000000000' . ($suffix === 'A' ? '1' : '2'),
            'client_id'       => '00000000-0000-0000-0000-00000000001' . ($suffix === 'A' ? '1' : '2'),
            'client_secret'   => (new GLPIKey())->encrypt('securiteAzureSecret/' . $suffix . '0000000000'),
            'subscription_id' => '00000000-0000-0000-0000-00000000002' . ($suffix === 'A' ? '1' : '2'),
            'months'          => 3,
            'max_calls'       => 20,
        ]);
        $ids['azure_' . $suffix] = (int) $DB->insertId();
    } else {
        $ids['azure_' . $suffix] = (int) $row['id'];
    }
}
