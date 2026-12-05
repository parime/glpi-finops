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
 * Issue #8 : ressources piégées dans l'entité A, arrêtées mais facturées aujourd'hui (fournisseur,
 * compte, service et identifiant piégés), l'une marquée « justifiée » avec un commentaire piégé,
 * l'autre reliée à un ticket au nom piégé (page Optimisation et onglet du ticket). Fragment de
 * tests/security/setup.php xss (variables $DB, $ids, $out, $canary, $insert, $update).
 */

$today = date('Y-m-d');
foreach (['underused', 'underused_justified'] as $key) {
    $resource = $canary . '-' . $key;
    $out[$key] = $insert('resources', [
        'entities_id' => $ids['a'], 'provider' => $canary, 'resource' => $resource, 'account' => $canary,
        'service' => $canary, 'first_seen' => $today, 'last_seen' => $today,
        'tags' => json_encode(['power' => 'off', 'owner' => $canary]),
    ]);
    $insert('costlines', [
        'entities_id' => $ids['a'], 'plugin_finops_costimports_id' => 0, 'usage_date' => $today,
        'usage_month' => substr($today, 0, 7), 'provider' => $canary, 'account' => $canary, 'service' => $canary,
        'resource' => $resource, 'cost' => '3.000000', 'currency' => 'EUR',
        'tags' => json_encode(['power' => 'off', 'owner' => $canary]),
        'source_key' => hash('sha256', 'xss-underused-' . $key . microtime()), 'date_creation' => date('Y-m-d H:i:s'),
    ]);
}
$insert('underusedreviews', [
    'entities_id' => $ids['a'], 'plugin_finops_resources_id' => $out['underused_justified'], 'detection' => 'stopped',
    'comment' => $canary, 'review_date' => date('Y-m-d', strtotime('+30 days')), 'users_id' => 2,
    'date_creation' => date('Y-m-d H:i:s'), 'date_mod' => date('Y-m-d H:i:s'),
]);
$ticket = new Ticket();
$out['underused_ticket'] = (int) $ticket->add([
    'name' => $canary, 'content' => $canary, 'entities_id' => $ids['a'], 'type' => Ticket::DEMAND_TYPE,
]);
$insert('underusedtickets', [
    'entities_id' => $ids['a'], 'plugin_finops_resources_id' => $out['underused'], 'detection' => 'stopped',
    'tickets_id' => $out['underused_ticket'], 'users_id' => 2, 'date_creation' => date('Y-m-d H:i:s'),
]);
