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

// Issue #15 : nom d'un contrat et d'une licence de GLPI piégés, dans l'entité A. Fragment de
// tests/security/setup.php xss ($canary, $ids, $out).

$out['native_contract'] = (int) (new Contract())->add([
    'name' => $canary, 'entities_id' => $ids['a'], 'begin_date' => date('Y-01-01'), 'duration' => 12,
]);
$software = (int) (new Software())->add(['name' => $canary, 'entities_id' => $ids['a']]);
$out['native_license'] = (int) (new SoftwareLicense())->add([
    'name' => $canary, 'softwares_id' => $software, 'entities_id' => $ids['a'],
]);
