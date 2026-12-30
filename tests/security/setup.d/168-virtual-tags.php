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
 * Issue #168 : une étiquette virtuelle par entité (A, B), sur les coûts de setup.d/7-allocation.php.
 * Fragment de tests/security/setup.php ($DB, $ids, $a, $b, $add).
 */

use GlpiPlugin\Finops\Install\VirtualTagTables;
use GlpiPlugin\Finops\VirtualTag;

foreach (['A' => $a, 'B' => $b] as $suffix => $entity) {
    $name = 'secu-virtuelle-' . strtolower($suffix);
    $tag = $DB->request(['FROM' => VirtualTagTables::TAGS, 'WHERE' => ['name' => $name], 'LIMIT' => 1])->current();
    $ids['virtual_' . $suffix] = $tag !== null ? (int) $tag['id'] : $add(new VirtualTag(), [
        'entities_id' => $entity, 'name' => $name,
        'rows'        => [[
            'conditions' => [['field' => 'service', 'operator' => 'is', 'value' => 'Compute']],
            'value'      => 'VALEUR-SECU-' . $suffix,
        ]],
    ]);
}
