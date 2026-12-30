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
 * Issue #166 : un ticket par entité (A et B) avec un coût saisi et une tâche de deux heures datée du
 * mois précédent (mois par défaut du relevé). Fragment de tests/security/setup.php (variables $DB,
 * $ids, $a, $b, $add).
 */

$supportDay = date('Y-m-15', (int) strtotime('first day of last month'));
foreach (['A' => $a, 'B' => $b] as $suffix => $entity) {
    $name = 'Ticket support securite ' . $suffix;
    $ticket = $DB->request([
        'FROM'  => 'glpi_tickets',
        'WHERE' => ['name' => $name, 'is_deleted' => 0],
        'LIMIT' => 1,
    ])->current();
    if ($ticket !== null) {
        $ids['support_ticket_' . $suffix] = (int) $ticket['id'];
        continue;
    }
    $ids['support_ticket_' . $suffix] = $add(new Ticket(), [
        'name' => $name, 'content' => 'Intervention fictive', 'entities_id' => $entity,
    ]);
    $add(new TicketCost(), [
        'tickets_id' => $ids['support_ticket_' . $suffix], 'name' => 'Cout fictif', 'begin_date' => $supportDay,
        'cost_fixed' => 40,
    ]);
    $add(new TicketTask(), [
        'tickets_id' => $ids['support_ticket_' . $suffix], 'content' => 'Tache fictive', 'actiontime' => 7200,
        'date' => $supportDay . ' 09:00:00',
    ]);
}
