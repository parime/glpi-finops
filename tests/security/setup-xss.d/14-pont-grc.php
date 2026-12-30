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

// Issue #14 : fournisseur de coûts et fournisseur de GLPI au nom piégé, reliés, dans l'entité A. Fragment de
// tests/security/setup.php xss ($canary, $ids, $out, $insert).

$out['dependency_supplier'] = (int) (new Supplier())->add(['name' => $canary, 'entities_id' => $ids['a']]);
$month = (new DateTimeImmutable('first day of last month'))->format('Y-m');
$insert('costlines', [
    'entities_id' => $ids['a'], 'provider' => $canary, 'account' => $canary, 'usage_month' => $month,
    'usage_date' => $month . '-01', 'cost' => 10, 'currency' => 'EUR', 'source_key' => uniqid('xss-14-'),
]);
$insert('providersuppliers', ['provider' => $canary, 'suppliers_id' => $out['dependency_supplier']]);
