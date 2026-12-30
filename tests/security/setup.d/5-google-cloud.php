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
 * Issue #5 : une connexion Google Cloud par entité, à la clé fictive (jamais lue : aucune requête vers
 * Google pendant les tests). Fragment de tests/security/setup.php ($DB, $ids, $a, $b).
 */

use GlpiPlugin\Finops\Install\GcpTables;

foreach (['A' => $a, 'B' => $b] as $suffix => $entity) {
    $name = 'finops-gcp-securite-' . strtolower($suffix);
    $row = $DB->request(['FROM' => GcpTables::ACCOUNTS, 'WHERE' => ['name' => $name], 'LIMIT' => 1])->current();
    if ($row === null) {
        $key = new GLPIKey();
        $DB->insert(GcpTables::ACCOUNTS, [
            'entities_id'   => $entity,
            'name'          => $name,
            'billing_table' => 'projet-fictif.facturation.gcp_billing_export_v1_0A1B2C_3D4E5F_6A7B8C',
            'client_email'  => 'finops-lecture@projet-fictif.iam.gserviceaccount.com',
            'service_key'   => $key->encrypt('securiteCleGoogle' . $suffix),
            'months'        => 2,
            'max_gib'       => 10,
        ]);
        $ids['gcp_' . $suffix] = (int) $DB->insertId();
    } else {
        $ids['gcp_' . $suffix] = (int) $row['id'];
    }
}
