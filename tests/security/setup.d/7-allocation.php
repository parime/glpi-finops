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
 * Issue #7 : showback et chargeback. Coûts d'août 2026 portant un centre de coût propre à chaque
 * entité (CC-SECU-A, CC-SECU-B), importés par l'import CSV sur les ressources déjà créées par
 * setup.d/2-cost-import.php (la page Ressources reste inchangée), et une règle de refacturation par
 * entité. Fragment de tests/security/setup.php ($DB, $ids, $a, $b, $add).
 */

use GlpiPlugin\Finops\ChargebackRule;
use GlpiPlugin\Finops\Import\CostImporter;
use GlpiPlugin\Finops\Import\CsvCostParser;
use GlpiPlugin\Finops\Install\AllocationTables;

foreach (['A' => $a, 'B' => $b] as $suffix => $entity) {
    $lower = strtolower($suffix);
    // Lignes déjà présentes si le script a déjà tourné (clé d'unicité).
    $parsed = (new CsvCostParser('EUR', 1048576))->parseString(
        "date,provider,account,service,resource,cost,currency,tags\n"
        . "2026-08-10,finops-securite-$lower,compte-$lower,Compute,securite-vm-$lower,30,EUR,"
        . "cost-center=CC-SECU-$suffix\n"
        . "2026-08-11,finops-securite-$lower,compte-$lower,Network,securite-vm-$lower,12,EUR,\n"
    );
    (new CostImporter())->import($parsed, $entity, 'repartition-securite-' . $lower . '.csv');

    $name = 'Regle securite ' . $suffix;
    $rule = $DB->request(['FROM' => AllocationTables::RULES, 'WHERE' => ['name' => $name], 'LIMIT' => 1])->current();
    $ids['rule_' . $suffix] = $rule === null
        ? $add(new ChargebackRule(), [
            'entities_id' => $entity, 'name' => $name, 'dimension' => 'cost_center',
            'shared_scope' => 'none', 'method' => 'proportional',
        ])
        : (int) $rule['id'];
}
