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
 * Issue #18 : anomalie de coût piégée dans l'entité A (fournisseur, service et devise piégés), datée
 * de 60 jours pour rester hors des jours recalculés par une détection. Fragment de
 * tests/security/setup.php xss (variables $DB, $ids, $out, $canary, $insert, $update).
 */

$out['anomaly'] = $insert('costanomalies', [
    'entities_id' => $ids['a'], 'provider' => mb_substr($canary, 0, 64), 'service' => $canary,
    'currency' => 'EUR', 'usage_date' => date('Y-m-d', strtotime('-60 days')), 'amount' => '200',
    'baseline' => '20', 'scale' => '2', 'score' => '90', 'date_creation' => date('Y-m-d H:i:s'),
]);
