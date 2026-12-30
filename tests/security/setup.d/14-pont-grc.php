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

// Issue #14 : un fournisseur de GLPI et un coût du mois dernier par entité, reliés. Le gestionnaire lit les
// fournisseurs de GLPI, le lecteur non. Fragment de tests/security/setup.php ($DB, $ids, $a, $b, $add,
// $profileId).

use GlpiPlugin\Finops\Install\CostTables;
use GlpiPlugin\Finops\Install\ProviderSupplierTables;

$profileId('FinOps securite - gestionnaire A', ['contact_enterprise' => READ]);
$month = (new DateTimeImmutable('first day of last month'))->format('Y-m');
foreach (['A' => $a, 'B' => $b] as $suffix => $entity) {
    $supplier = new Supplier();
    if (!$supplier->getFromDBByCrit(['name' => 'Fournisseur securite ' . $suffix])) {
        $add($supplier, ['name' => 'Fournisseur securite ' . $suffix, 'entities_id' => $entity]);
    }
    $ids['supplier_' . $suffix] = (int) $supplier->getID();
    $provider = 'dependance-' . $suffix;
    $DB->updateOrInsert(CostTables::LINES, [
        'provider' => $provider, 'account' => 'compte ' . $suffix, 'usage_month' => $month,
        'usage_date' => $month . '-01', 'cost' => 100, 'currency' => 'EUR',
    ], ['entities_id' => $entity, 'source_key' => 'securite-14-' . $suffix]);
    $DB->updateOrInsert(
        ProviderSupplierTables::LINKS,
        ['users_id' => 0],
        ['provider' => $provider, 'suppliers_id' => $supplier->getID()]
    );
}
