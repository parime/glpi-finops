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
 * Issue #166 : catégories, ticket, coût et tâche piégés dans A pour le mois en cours, et relevé clos
 * du mois d'avant le précédent aux textes copiés piégés. Fragment de tests/security/setup.php xss
 * (variables $DB, $ids, $out, $canary, $insert, $update).
 */

$DB->insert('glpi_taskcategories', [
    'name' => $canary, 'completename' => $canary, 'entities_id' => 0, 'is_recursive' => 1, 'is_active' => 1,
]);
$taskCategory = (int) $DB->insertId();
$DB->insert('glpi_itilcategories', [
    'name' => $canary, 'completename' => $canary, 'entities_id' => 0, 'is_recursive' => 1,
]);
$itilCategory = (int) $DB->insertId();
$ticket = new Ticket();
$out['support_ticket'] = (int) $ticket->add([
    'name' => $canary, 'content' => $canary, 'entities_id' => $ids['a'], 'itilcategories_id' => $itilCategory,
]);
(new TicketCost())->add([
    'tickets_id' => $out['support_ticket'], 'name' => $canary, 'begin_date' => date('Y-m-d'), 'cost_fixed' => 10,
]);
(new TicketTask())->add([
    'tickets_id' => $out['support_ticket'], 'content' => $canary, 'actiontime' => 3600,
    'taskcategories_id' => $taskCategory, 'date' => date('Y-m-d 10:00:00'),
]);
Config::setConfigurationValues('plugin:finops', ['support_free_categories' => (string) $taskCategory]);

$out['support_month'] = date('Y-m', (int) strtotime('first day of -2 months'));
$statement = $insert('supportstatements', [
    'entities_id' => $ids['a'], 'month' => $out['support_month'], 'users_id' => 0,
    'date_creation' => date('Y-m-d H:i:s'),
]);
$insert('supportstatementlines', [
    'plugin_finops_supportstatements_id' => $statement, 'tickettasks_id' => 0, 'tickets_id' => $out['support_ticket'],
    'ticket' => $canary, 'task_date' => $out['support_month'] . '-10 10:00:00', 'technician' => $canary,
    'category' => $canary, 'seconds' => 3600, 'status' => 'billable', 'cost_center' => $canary,
    'hourly_rate' => '50.0000', 'currency' => 'EUR', 'amount' => '50.0000',
]);
