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
 * Issue #28 : un compte OUTSCALE par entité, à la clé fictive (jamais lus : aucune requête vers
 * OUTSCALE pendant les tests). Fragment de tests/security/setup.php ($DB, $ids, $a, $b).
 */

use GlpiPlugin\Finops\Install\OutscaleTables;

foreach (['A' => $a, 'B' => $b] as $suffix => $entity) {
    $name = 'finops-outscale-securite-' . strtolower($suffix);
    $row = $DB->request(['FROM' => OutscaleTables::ACCOUNTS, 'WHERE' => ['name' => $name], 'LIMIT' => 1])->current();
    if ($row === null) {
        $key = new GLPIKey();
        $DB->insert(OutscaleTables::ACCOUNTS, [
            'entities_id'  => $entity,
            'name'         => $name,
            'region'       => 'eu-west-2',
            'access_key_id' => $key->encrypt('securiteCleOutscaleId' . $suffix),
            'secret_key'   => $key->encrypt('securiteCleOutscale' . $suffix),
            'months'       => 3,
        ]);
        $ids['outscale_' . $suffix] = (int) $DB->insertId();
    } else {
        $ids['outscale_' . $suffix] = (int) $row['id'];
    }
}
