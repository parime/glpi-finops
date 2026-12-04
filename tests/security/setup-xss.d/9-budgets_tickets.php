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
 * Issue #9 : ticket proposé pour le budget piégé de setup-xss.d/9-budgets.php, au nom piégé, relié
 * au budget (fiche du budget et onglet FinOps du ticket). Fragment de tests/security/setup.php xss
 * (variables $DB, $ids, $out, $canary, $insert, $update).
 */

$ticket = new Ticket();
$out['budget_ticket'] = (int) $ticket->add([
    'name' => $canary, 'content' => $canary, 'entities_id' => $ids['a'], 'type' => Ticket::DEMAND_TYPE,
]);
$insert('budgettickets', [
    'plugin_finops_costbudgets_id' => $out['budget'], 'plugin_finops_budgetalerts_id' => 0,
    'tickets_id' => $out['budget_ticket'], 'entities_id' => $ids['a'], 'period_key' => date('Y-m'),
    'level' => 'exceeded', 'users_id' => 0, 'date_creation' => date('Y-m-d H:i:s'),
]);
