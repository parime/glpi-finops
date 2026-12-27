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
 * Issue #3 : un compte AWS Cost Explorer par entité, aux clés fictives (jamais utilisées : aucune
 * requête vers AWS pendant les tests). Fragment de tests/security/setup.php ($DB, $ids, $a, $b).
 */

use GlpiPlugin\Finops\Install\AwsTables;

foreach (['A' => $a, 'B' => $b] as $suffix => $entity) {
    $name = 'finops-aws-securite-' . strtolower($suffix);
    $row = $DB->request(['FROM' => AwsTables::ACCOUNTS, 'WHERE' => ['name' => $name], 'LIMIT' => 1])->current();
    if ($row === null) {
        $key = new GLPIKey();
        $DB->insert(AwsTables::ACCOUNTS, [
            'entities_id'       => $entity,
            'name'              => $name,
            'access_key_id'     => $key->encrypt('AKIASECURITE000000' . $suffix),
            'secret_access_key' => $key->encrypt('securiteAwsSecret/' . $suffix . '000000000000000'),
            'months'            => 3,
            'max_calls'         => 5,
        ]);
        $ids['aws_' . $suffix] = (int) $DB->insertId();
    } else {
        $ids['aws_' . $suffix] = (int) $row['id'];
    }
}
