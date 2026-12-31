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

// Issue #170 : un changement estimé par entité, comparé à un budget de cette entité ; la configuration active les
// estimations, pas la recherche de prix publics (aucun appel sortant). Les trois profils lisent les changements, seul
// le gestionnaire les modifie. Fragment de tests/security/setup.php ($DB, $ids, $a, $b, $add, $profileId, $all).

use GlpiPlugin\Finops\Config as FinopsEstimateConfig;
use GlpiPlugin\Finops\EstimateStore;

FinopsEstimateConfig::saveEstimates(['estimates' => 1]);
$profileId('FinOps securite - gestionnaire A', ['change' => Change::READALL | UPDATE]);
$profileId('FinOps securite - lecteur A', ['change' => Change::READALL]);
$profileId('FinOps securite - sans droit', ['change' => Change::READALL]);
foreach (['A' => $a, 'B' => $b] as $suffix => $entity) {
    $change = new Change();
    if (!$change->getFromDBByCrit(['name' => 'Changement estime ' . $suffix])) {
        $budget = $add(new Budget(), [
            'name' => 'Enveloppe estimation securite ' . $suffix, 'entities_id' => $entity, 'value' => 1000,
            'begin_date' => date('Y-01-01'), 'end_date' => date('Y-12-31'),
        ]);
        $add($change, ['name' => 'Changement estime ' . $suffix, 'content' => 'x', 'entities_id' => $entity]);
        $change->getFromDB($change->getID());
        EstimateStore::saveLine($change, [
            'name' => 'Ressource securite ' . $suffix, 'unit_price' => '10', 'price_unit' => 'month',
            'currency' => 'EUR',
        ]);
        EstimateStore::setBudget($change, 'core_' . $budget);
    }
    $ids['estimate_' . $suffix] = (int) $change->getID();
}
