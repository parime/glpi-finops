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

// Issue #16 : application, élément et contrat au nom piégé, dans l'entité A. Fragment de
// tests/security/setup.php xss ($canary, $ids, $out).

$out['service_appliance'] = (int) (new Appliance())->add(['name' => $canary, 'entities_id' => $ids['a']]);
$items = [
    'Computer'  => (int) (new Computer())->add(['name' => $canary, 'entities_id' => $ids['a']]),
    'Appliance' => (int) (new Appliance())->add(['name' => $canary, 'entities_id' => $ids['a']]),
];
foreach ($items as $itemtype => $itemId) {
    (new Appliance_Item())->add([
        'appliances_id' => $out['service_appliance'], 'itemtype' => $itemtype, 'items_id' => $itemId,
    ]);
}
(new Contract_Item())->add([
    'contracts_id' => (int) (new Contract())->add(['name' => $canary, 'entities_id' => $ids['a']]),
    'itemtype'     => 'Appliance',
    'items_id'     => $out['service_appliance'],
]);
