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
 * Issue #27 : un compte Scaleway par entité, à la clé fictive (jamais lus : aucune requête vers
 * Scaleway pendant les tests). Fragment de tests/security/setup.php ($DB, $ids, $a, $b).
 */

use GlpiPlugin\Finops\Install\ScalewayTables;

foreach (['A' => $a, 'B' => $b] as $suffix => $entity) {
    $name = 'finops-scaleway-securite-' . strtolower($suffix);
    $row = $DB->request(['FROM' => ScalewayTables::ACCOUNTS, 'WHERE' => ['name' => $name], 'LIMIT' => 1])->current();
    if ($row === null) {
        $key = new GLPIKey();
        $DB->insert(ScalewayTables::ACCOUNTS, [
            'entities_id'  => $entity,
            'name'         => $name,
            'organization' => '11111111-1111-4111-8111-111111111111',
            'secret_key'   => $key->encrypt('securiteCleScaleway' . $suffix),
            'months'       => 3,
        ]);
        $ids['scaleway_' . $suffix] = (int) $DB->insertId();
    } else {
        $ids['scaleway_' . $suffix] = (int) $row['id'];
    }
}
