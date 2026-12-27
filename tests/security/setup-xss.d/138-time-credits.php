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
 * Issue #138 : forfait de temps au nom et au commentaire piégés sur le contrat de A, ticket piégé lié
 * à ce contrat avec une tâche marquée « non décomptée » pour un motif piégé. Fragment de
 * tests/security/setup.php xss (variables $DB, $ids, $out, $canary, $insert, $update).
 */

$now = date('Y-m-d H:i:s');
$out['timecredit'] = $insert('timecredits', [
    'entities_id' => $ids['a'], 'contracts_id' => $ids['contract_A'], 'name' => $canary,
    'begin_date' => date('Y-01-01'), 'end_date' => date('Y-12-31'), 'unit' => 'hour', 'quantity' => '2.00',
    'hours_per_day' => '8.00', 'rounding' => 0, 'carry_over' => 0, 'hourly_rate' => '50.0000', 'currency' => 'EUR',
    'warning_threshold' => 80, 'critical_threshold' => 100, 'notify' => 0, 'is_active' => 1, 'comment' => $canary,
    'date_creation' => $now,
]);
$ticket = new Ticket();
$out['timecredit_ticket'] = (int) $ticket->add(['name' => $canary, 'content' => $canary, 'entities_id' => $ids['a']]);
(new Ticket_Contract())->add(['tickets_id' => $out['timecredit_ticket'], 'contracts_id' => $ids['contract_A']]);
$task = (int) (new TicketTask())->add([
    'tickets_id' => $out['timecredit_ticket'], 'content' => $canary, 'actiontime' => 3600,
    'date' => date('Y-m-d 10:00:00'),
]);
$insert('timecreditexclusions', [
    'tickettasks_id' => $task, 'tickets_id' => $out['timecredit_ticket'], 'users_id' => 0, 'reason' => $canary,
    'date_creation' => $now,
]);
$insert('timecreditalerts', [
    'plugin_finops_timecredits_id' => $out['timecredit'], 'entities_id' => $ids['a'], 'level' => 'warning',
    'available' => '2.00', 'consumed' => '1.80', 'ratio' => 90, 'date_creation' => $now,
]);
