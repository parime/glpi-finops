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

// Issue #170 : projet de l'entité A, estimé, lié à un ticket estimé dont le nom est piégé. Fragment de
// tests/security/setup.php xss ($ids, $out, $canary, $insert).

$estimatedProject = (int) (new Project())->add(['name' => $canary, 'entities_id' => $ids['a']]);
$estimatedTicket = (int) (new Ticket())->add(['name' => $canary, 'content' => $canary, 'entities_id' => $ids['a']]);
(new Itil_Project())->add([
    'projects_id' => $estimatedProject, 'itemtype' => Ticket::class, 'items_id' => $estimatedTicket,
]);
foreach ([[Project::class, $estimatedProject], [Ticket::class, $estimatedTicket]] as [$type, $target]) {
    $insert('estimatelines', [
        'plugin_finops_estimates_id' => $insert('estimates', ['itemtype' => $type, 'items_id' => $target]),
        'source' => 'manual', 'name' => $canary, 'detail' => $canary, 'quantity' => 1, 'price_unit' => 'month',
        'unit_price' => '3.5', 'currency' => 'EUR',
    ]);
}
$out['estimate_project'] = $estimatedProject;
