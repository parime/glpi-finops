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
 * Issue #9 : un budget mensuel par entité (A et B), sur le fournisseur des coûts importés par
 * setup.d/2-cost-import.php, assez bas pour être dépassé quel que soit le jour (une ligne de coût
 * datée d'aujourd'hui est importée). Fragment de tests/security/setup.php (variables $DB, $ids, $a,
 * $b, $add).
 */

use GlpiPlugin\Finops\CostBudget;
use GlpiPlugin\Finops\Import\CostImporter;
use GlpiPlugin\Finops\Import\CsvCostParser;
use GlpiPlugin\Finops\Install\BudgetTables;

foreach (['A' => $a, 'B' => $b] as $suffix => $entity) {
    $lower = strtolower($suffix);
    // Coût du jour : la ligne existe déjà si le script a tourné aujourd'hui (clé d'unicité).
    $parsed = (new CsvCostParser('EUR', 1048576))->parseString(
        "date,provider,account,service,resource,cost,currency\n"
        . date('Y-m-d') . ",finops-securite-$lower,compte-$lower,Compute,securite-vm-$lower,25,EUR\n"
    );
    (new CostImporter())->import($parsed, $entity, 'budget-securite-' . $lower . '.csv');

    $name = 'Budget securite ' . $suffix;
    $budget = $DB->request(['FROM' => BudgetTables::BUDGETS, 'WHERE' => ['name' => $name], 'LIMIT' => 1])->current();
    if ($budget === null) {
        $ids['budget_' . $suffix] = $add(new CostBudget(), [
            'entities_id' => $entity, 'name' => $name, 'scope_type' => CostBudget::SCOPE_PROVIDER,
            'scope_value' => 'finops-securite-' . strtolower($suffix), 'period' => 'month', 'amount' => 10,
            'currency' => 'EUR', 'warning_threshold' => 80, 'critical_threshold' => 100,
        ]);
    } else {
        $ids['budget_' . $suffix] = (int) $budget['id'];
    }
}
