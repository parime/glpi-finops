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
 * Issue #24 : source de fichiers piégée dans l'entité A (nom, dossier, motif d'échec) et fichier lu au nom
 * piégé. Fragment de tests/security/setup.php xss ($insert, $canary, $ids, $out).
 */

$out['files'] = $insert('importsources', [
    'entities_id' => $ids['a'], 'name' => $canary, 'kind' => 's3', 'folder' => $canary, 'url' => $canary,
    'region' => $canary, 'bucket' => $canary, 'prefix' => $canary, 'access_key_id' => '',
    'secret_access_key' => '', 'last_read' => date('Y-m-d H:i:s'), 'last_status' => 'error',
    'last_message' => $canary,
]);
$insert('importfiles', [
    'plugin_finops_importsources_id' => $out['files'], 'name' => $canary, 'path_hash' => str_repeat('a', 64),
    'sha256' => str_repeat('b', 64), 'status' => 'refused', 'reason' => 'columns', 'detail' => $canary,
]);
