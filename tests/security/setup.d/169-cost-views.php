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
 * Issue #169 : une vue personnelle du super-administrateur et une vue envoyée au lecteur dans
 * l'entité A, une vue envoyée au lecteur dans l'entité B (hors de ses entités).
 * Fragment de tests/security/setup.php (variables $DB, $ids, $a, $b, $add).
 */

use GlpiPlugin\Finops\CostView;
use GlpiPlugin\Finops\Install\CostViewTables;

foreach (['private' => $a, 'A' => $a, 'B' => $b] as $suffix => $entity) {
    $name = 'Vue securite ' . $suffix;
    $view = $DB->request(['FROM' => CostViewTables::VIEWS, 'WHERE' => ['name' => $name], 'LIMIT' => 1])->current();
    $ids['view_' . $suffix] = $view !== null ? (int) $view['id'] : $add(new CostView(), [
        'entities_id' => $entity, 'name' => $name, 'period' => 'last_12_months',
    ]);
    foreach ($suffix === 'private' ? [] : [$ids['reader'], $ids['manager']] as $user) {
        $recipient = [
            'plugin_finops_costviews_id' => $ids['view_' . $suffix], 'itemtype' => User::class, 'items_id' => $user,
        ];
        if (countElementsInTable(CostViewTables::RECIPIENTS, $recipient) === 0) {
            $DB->insert(CostViewTables::RECIPIENTS, $recipient);
        }
    }
}
