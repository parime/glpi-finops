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
 * Issue #138 : un contrat par entité (A et B) avec un forfait de temps, et dans A un ticket lié au
 * contrat avec une tâche de 90 minutes datée d'aujourd'hui. Fragment de tests/security/setup.php
 * (variables $DB, $ids, $a, $b, $add).
 */

use GlpiPlugin\Finops\Install\TimeCreditTables;
use GlpiPlugin\Finops\TimeCredit;

foreach (['A' => $a, 'B' => $b] as $suffix => $entity) {
    $name = 'Contrat forfait securite ' . $suffix;
    $contract = $DB->request(['FROM' => 'glpi_contracts', 'WHERE' => ['name' => $name], 'LIMIT' => 1])->current();
    $ids['contract_' . $suffix] = $contract === null
        ? $add(new Contract(), ['name' => $name, 'entities_id' => $entity])
        : (int) $contract['id'];
    $credit = $DB->request([
        'FROM'  => TimeCreditTables::CREDITS,
        'WHERE' => ['name' => 'Forfait securite ' . $suffix],
        'LIMIT' => 1,
    ])->current();
    $ids['timecredit_' . $suffix] = $credit === null
        ? $add(new TimeCredit(), [
            'contracts_id' => $ids['contract_' . $suffix], 'name' => 'Forfait securite ' . $suffix,
            'begin_date' => date('Y-01-01'), 'end_date' => date('Y-12-31'), 'unit' => 'hour', 'quantity' => 1,
            'notify' => 0,
        ])
        : (int) $credit['id'];
}

$ticket = $DB->request([
    'FROM'  => 'glpi_tickets',
    'WHERE' => ['name' => 'Ticket forfait securite A', 'is_deleted' => 0],
    'LIMIT' => 1,
])->current();
if ($ticket === null) {
    $ids['timecredit_ticket'] = $add(new Ticket(), [
        'name' => 'Ticket forfait securite A', 'content' => 'Intervention fictive', 'entities_id' => $a,
    ]);
    $add(new Ticket_Contract(), ['tickets_id' => $ids['timecredit_ticket'], 'contracts_id' => $ids['contract_A']]);
    $ids['timecredit_task'] = $add(new TicketTask(), [
        'tickets_id' => $ids['timecredit_ticket'], 'content' => 'Tache fictive', 'actiontime' => 5400,
        'date' => date('Y-m-d 09:00:00'),
    ]);
} else {
    $ids['timecredit_ticket'] = (int) $ticket['id'];
    $task = $DB->request([
        'FROM'  => 'glpi_tickettasks',
        'WHERE' => ['tickets_id' => $ticket['id']],
        'LIMIT' => 1,
    ])->current();
    $ids['timecredit_task'] = (int) ($task['id'] ?? 0);
}
