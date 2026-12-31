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

// Issue #170 : un projet estimé par entité ; celui de A est lié à un ticket de A et à un ticket de B, estimés tous les
// deux. Tous les profils lisent les projets et les tickets de leurs entités, seul le gestionnaire modifie les projets.
// Fragment de tests/security/setup.php ($ids, $a, $b, $add, $profileId).

use GlpiPlugin\Finops\EstimateStore as FinopsProjectEstimate;

$reading = ['project' => Project::READALL, 'ticket' => Ticket::READALL];
$profileId('FinOps securite - gestionnaire A', ['project' => Project::READALL | UPDATE] + $reading);
$profileId('FinOps securite - lecteur A', $reading);
$profileId('FinOps securite - sans droit', $reading);
$estimated = static function (CommonDBTM $item, string $name, int $entity, string $price) use ($add): CommonDBTM {
    $add($item, ['name' => $name, 'content' => 'x', 'entities_id' => $entity]);
    $item->getFromDB($item->getID());
    FinopsProjectEstimate::saveLine($item, [
        'name' => $name, 'unit_price' => $price, 'price_unit' => 'month', 'currency' => 'EUR',
    ]);

    return $item;
};
foreach (['A' => $a, 'B' => $b] as $suffix => $entity) {
    $project = new Project();
    if (!$project->getFromDBByCrit(['name' => 'Projet estime ' . $suffix])) {
        $estimated($project, 'Projet estime ' . $suffix, $entity, '10');
        foreach ($suffix === 'A' ? ['A' => $a, 'B' => $b] : [] as $side => $place) {
            $ticket = $estimated(new Ticket(), 'Ticket de projet ' . $side, $place, $side === 'A' ? '20' : '4321');
            $add(new Itil_Project(), [
                'projects_id' => $project->getID(), 'itemtype' => Ticket::class, 'items_id' => $ticket->getID(),
            ]);
        }
    }
    $ids['project_' . $suffix] = (int) $project->getID();
}
