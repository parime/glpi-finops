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
 * Issue #24 : une source de fichiers par entité (stockage S3 aux clés fictives, jamais appelé pendant
 * les tests) et un fichier lu dans son journal. Fragment de tests/security/setup.php ($DB, $ids, $a, $b).
 */

use GlpiPlugin\Finops\Install\ImportSourceTables;

foreach (['A' => $a, 'B' => $b] as $suffix => $entity) {
    $name = 'finops-fichiers-securite-' . strtolower($suffix);
    $row = $DB->request(['FROM' => ImportSourceTables::SOURCES, 'WHERE' => ['name' => $name]])->current();
    if ($row === null) {
        $key = new GLPIKey();
        $DB->insert(ImportSourceTables::SOURCES, [
            'entities_id'       => $entity,
            'name'              => $name,
            'kind'              => 's3',
            'region'            => 'eu-west-3',
            'bucket'            => 'exports-fictifs',
            'access_key_id'     => $key->encrypt('identifiantFichiersSecurite' . $suffix),
            'secret_access_key' => $key->encrypt('cle-' . 'fichiersSecurite' . $suffix),
        ]);
        $row = ['id' => $DB->insertId()];
        $DB->insert(ImportSourceTables::FILES, [
            'plugin_finops_importsources_id' => (int) $row['id'],
            'name'      => 'fichier-securite-' . strtolower($suffix) . '.csv',
            'path_hash' => hash('sha256', $name),
            'sha256'    => hash('sha256', $name),
            'status'    => 'refused',
            'reason'    => 'empty',
        ]);
    }
    $ids['files_' . $suffix] = (int) $row['id'];
}
