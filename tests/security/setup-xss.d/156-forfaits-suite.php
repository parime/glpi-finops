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
 * Issue #156 : forfait piégé de l'entité racine (entité active du super-administrateur), tarif d'une
 * catégorie piégée, solde figé piégé, et vue client ouverte au super-administrateur. Fragment de
 * tests/security/setup.php xss (variables $DB, $ids, $out, $canary, $insert, $update).
 */

$DB->updateOrInsert('glpi_profilerights', ['rights' => READ], [
    'profiles_id' => 4, 'name' => 'plugin_finops_customer',
]);
$DB->insert('glpi_taskcategories', [
    'name' => $canary, 'completename' => $canary, 'entities_id' => 0, 'is_recursive' => 1, 'is_active' => 1,
]);
$ratedCategory = (int) $DB->insertId();
$out['customer_credit'] = $insert('timecredits', [
    'entities_id' => 0, 'contracts_id' => $ids['contract_A'], 'name' => $canary, 'begin_date' => date('Y-01-01'),
    'end_date' => date('Y-12-31'), 'quantity' => '2.00', 'notify' => 0, 'is_active' => 1, 'comment' => $canary,
]);
$insert('timecreditrates', [
    'plugin_finops_timecredits_id' => $out['customer_credit'], 'taskcategories_id' => $ratedCategory,
    'begin_date' => date('Y-01-01'), 'hourly_rate' => '50.0000',
]);
$out['customer_month'] = date('Y-m', (int) strtotime('first day of -3 months'));
$rootStatement = $insert('supportstatements', [
    'entities_id' => 0, 'month' => $out['customer_month'], 'entity' => $canary, 'users_id' => 0,
    'date_creation' => date('Y-m-d H:i:s'),
]);
$insert('supportstatementcredits', [
    'plugin_finops_supportstatements_id' => $rootStatement, 'name' => $canary,
    'plugin_finops_timecredits_id' => $out['customer_credit'], 'begin_date' => date('Y-01-01'),
    'end_date' => date('Y-12-31'), 'available' => '2.00', 'consumed' => '1.00', 'remaining' => '1.00',
]);
