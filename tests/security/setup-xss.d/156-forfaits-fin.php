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
/**
 * Issue #156 : frais forfaitaire piégé de A pour le mois en cours, et coûts de ticket activés pour afficher
 * leur carte dans la fiche du forfait piégé de setup-xss.d/156-forfaits-suite.php. Le ticket piégé sans
 * contrat vient de setup-xss.d/166. Fragment de tests/security/setup.php xss (variables $DB, $ids, $out,
 * $canary, $insert, $update).
 */

$insert('supportfees', [
    'entities_id' => $ids['a'], 'fee_date' => date('Y-m-d'), 'type' => 'travel', 'name' => $canary,
    'tickets_id' => 0, 'amount' => '45.0000', 'currency' => 'EUR',
]);
Config::setConfigurationValues('plugin:finops', ['credit_ticket_costs' => '1']);
