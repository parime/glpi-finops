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
 * Issue #168 : étiquette virtuelle piégée dans l'entité A, écrite sans passer par la validation.
 * Fragment de tests/security/setup.php xss ($insert, $canary, $ids, $out).
 */

$out['virtual'] = $insert('virtualtags', [
    'entities_id' => $ids['a'], 'name' => mb_substr($canary, 0, 100), 'fallback' => 'default',
    'default_value' => mb_substr($canary, 0, 100), 'comment' => $canary, 'is_active' => 1,
    'rules' => json_encode([
        ['conditions' => [
            ['field' => 'tag', 'key' => $canary, 'operator' => 'contains', 'values' => [$canary]],
            ['field' => 'service', 'key' => '', 'operator' => 'is', 'values' => [$canary]],
        ], 'mode' => 'fixed', 'value' => $canary],
        ['conditions' => [
            ['field' => 'provider', 'key' => '', 'operator' => 'filled', 'values' => []],
        ], 'mode' => 'tag', 'value' => $canary],
    ]),
    'date_creation' => date('Y-m-d H:i:s'),
]);
