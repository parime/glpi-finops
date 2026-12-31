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

// Issue #170 : estimation piégée sur un changement de l'entité A (ligne, détail, origine, budget), écrite sans passer
// par la validation. Fragment de tests/security/setup.php xss ($ids, $out, $canary, $insert).

$change = (int) (new Change())->add(['name' => $canary, 'content' => $canary, 'entities_id' => $ids['a']]);
$budget = (int) (new Budget())->add(['name' => $canary, 'entities_id' => $ids['a'], 'value' => 100]);
$estimate = $insert('estimates', ['itemtype' => Change::class, 'items_id' => $change, 'budgets_id' => $budget]);
foreach (['manual', 'azure', $canary] as $source) {
    $insert('estimatelines', [
        'plugin_finops_estimates_id' => $estimate, 'source' => substr($source, 0, 10), 'name' => $canary,
        'detail' => $canary, 'quantity' => 2, 'price_unit' => 'month', 'unit_price' => '3.5', 'currency' => 'EUR',
    ]);
}
$out['estimate'] = $change;
