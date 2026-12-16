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
 * Issue #22 : export comptable. Coûts de mars 2026 dans les entités A et B (centres de coût
 * CC-COMPTA-A et CC-COMPTA-B, et dans A un centre de coût qui ressemble à une formule), importés
 * par l'import CSV sans colonne ressource (aucune ressource créée : les identifiants des ressources
 * des fragments suivants, que le parcours des pages ouvre, restent ceux de dev), et un mois
 * (février 2026) déjà clos dans B seulement : un gestionnaire de A ne le voit pas et ne peut pas le
 * rouvrir. Les clôtures de mars laissées par une exécution précédente sont retirées. Fragment de
 * tests/security/setup.php ($DB, $ids, $a, $b).
 */

use GlpiPlugin\Finops\Import\CostImporter;
use GlpiPlugin\Finops\Import\CsvCostParser;
use GlpiPlugin\Finops\Install\AccountingExportTables;
use GlpiPlugin\Finops\Install\CostTables;

$DB->delete(AccountingExportTables::CLOSED_MONTHS, ['usage_month' => '2026-03', 'entities_id' => [$a, $b]]);
foreach (['A' => $a, 'B' => $b] as $suffix => $entity) {
    $lower = strtolower($suffix);
    $filename = 'comptabilite-securite-' . $lower . '.csv';
    $import = $DB->request([
        'FROM'  => CostTables::IMPORTS,
        'WHERE' => ['filename' => $filename, 'entities_id' => $entity],
        'LIMIT' => 1,
    ])->current();
    if ($import === null) {
        $csv = "date,provider,account,service,resource,cost,currency,tags\n"
            . "2026-03-10,finops-compta-$lower,compte-$lower,Compute,,25,EUR,"
            . "cost-center=CC-COMPTA-$suffix\n";
        if ($suffix === 'A') {
            $csv .= "2026-03-11,finops-compta-a,compte-a,Storage,,5,EUR,cost-center=@SUM(1)\n";
        }
        $parsed = (new CsvCostParser('EUR', 1048576))->parseString($csv);
        $ids['accounting_import_' . $suffix] = (new CostImporter())->import($parsed, $entity, $filename)['import'];
    } else {
        $ids['accounting_import_' . $suffix] = (int) $import['id'];
    }
}
$closedB = $DB->request([
    'FROM'  => AccountingExportTables::CLOSED_MONTHS,
    'WHERE' => ['usage_month' => '2026-02', 'entities_id' => $b],
])->current();
if ($closedB === null) {
    $DB->insert(AccountingExportTables::CLOSED_MONTHS, [
        'entities_id' => $b, 'usage_month' => '2026-02', 'users_id' => 0, 'date_creation' => date('Y-m-d H:i:s'),
    ]);
}
