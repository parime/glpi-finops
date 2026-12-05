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
 * Issue #8 : une machine virtuelle arrêtée mais facturée dans chaque entité (A et B), coût daté
 * d'aujourd'hui pour rester « encore facturée » quel que soit le jour du test. Fournisseur propre à
 * ce fragment (les budgets de setup.d/9-budgets.php n'en dépendent pas). Fragment de
 * tests/security/setup.php (variables $DB, $ids, $a, $b, $add).
 */

use GlpiPlugin\Finops\Import\CostImporter;
use GlpiPlugin\Finops\Import\CsvCostParser;
use GlpiPlugin\Finops\Install\CostTables;

foreach (['A' => $a, 'B' => $b] as $suffix => $entity) {
    $lower = strtolower($suffix);
    // La ligne du jour existe déjà si le script a tourné aujourd'hui (clé d'unicité).
    $parsed = (new CsvCostParser('EUR', 1048576))->parseString(
        "date,provider,account,service,resource,cost,currency,tags\n"
        . date('Y-m-d') . ",finops-zombie-$lower,compte-$lower,Compute,securite-zombie-$lower,7,EUR,power=off\n"
    );
    (new CostImporter())->import($parsed, $entity, 'zombie-securite-' . $lower . '.csv');
    $resource = $DB->request([
        'FROM'  => CostTables::RESOURCES,
        'WHERE' => ['entities_id' => $entity, 'resource' => 'securite-zombie-' . $lower],
    ])->current();
    $ids['zombie_' . $suffix] = (int) ($resource['id'] ?? 0);
}
