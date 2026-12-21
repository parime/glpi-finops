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
 * Issue #18 : une anomalie de coût dans chaque entité (A et B), datée de 60 jours : affichée sur la
 * page Anomalies (90 jours) mais hors des 31 jours recalculés par « Détecter maintenant », qui ne la
 * retire donc pas. Fragment de tests/security/setup.php (variables $DB, $ids, $a, $b, $add).
 */

use GlpiPlugin\Finops\Install\AnomalyTables;

$day = date('Y-m-d', strtotime('-60 days'));
foreach (['a' => $a, 'b' => $b] as $suffix => $entity) {
    $DB->delete(AnomalyTables::ANOMALIES, ['provider' => 'securite-anomalie-' . $suffix]);
    $DB->insert(AnomalyTables::ANOMALIES, [
        'entities_id' => $entity, 'provider' => 'securite-anomalie-' . $suffix, 'service' => 'Compute',
        'currency' => 'EUR', 'usage_date' => $day, 'amount' => '200', 'baseline' => '20', 'scale' => '2',
        'score' => '90', 'date_creation' => date('Y-m-d H:i:s'),
    ]);
}
