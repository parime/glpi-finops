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
 * Issue #261 : machine absente du parc dont le nom, le compte et le fournisseur sont piégés.
 * Fragment de tests/security/setup.php xss ($insert, $canary, $ids, $out).
 */

$out['missing_machine'] = $insert('resources', [
    'entities_id' => $ids['a'], 'provider' => mb_substr($canary, 0, 64), 'resource' => $canary . '/i-00000263',
    'account' => $canary, 'service' => $canary, 'items_id' => 0, 'tags' => json_encode(['name' => $canary]),
    'first_seen' => date('Y-m-d'), 'last_seen' => date('Y-m-d'),
]);
