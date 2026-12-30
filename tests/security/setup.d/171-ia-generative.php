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
 * Issue #171 : un compte d'IA par entité, à la clé fictive (jamais lues : aucune requête vers
 * un fournisseur d'IA pendant les tests). Fragment de tests/security/setup.php ($DB, $ids, $a, $b).
 */

use GlpiPlugin\Finops\Install\AiTables;

foreach (['A' => $a, 'B' => $b] as $suffix => $entity) {
    $name = 'finops-ia-securite-' . strtolower($suffix);
    $row = $DB->request(['FROM' => AiTables::ACCOUNTS, 'WHERE' => ['name' => $name], 'LIMIT' => 1])->current();
    if ($row === null) {
        $key = new GLPIKey();
        $DB->insert(AiTables::ACCOUNTS, [
            'entities_id' => $entity,
            'name'        => $name,
            'provider'    => 'openai',
            'admin_key'   => $key->encrypt('securiteCleIa' . $suffix),
            'months'      => 3,
        ]);
        $ids['ai_' . $suffix] = (int) $DB->insertId();
    } else {
        $ids['ai_' . $suffix] = (int) $row['id'];
    }
}
