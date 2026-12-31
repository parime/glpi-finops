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

// Issue #140 : commande piégée dans l'entité A (nom, numéro, commentaire, ligne, bon de livraison, facture,
// fournisseur, budget et ticket), écrite sans passer par la validation. Fragment de tests/security/setup.php xss
// ($ids, $out, $canary, $insert).

$supplier = (int) (new Supplier())->add(['name' => $canary, 'entities_id' => $ids['a'], 'is_active' => 1]);
$budget = (int) (new Budget())->add(['name' => $canary, 'entities_id' => $ids['a'], 'value' => 100]);
$ticket = (int) (new Ticket())->add(['name' => $canary, 'content' => $canary, 'entities_id' => $ids['a']]);
foreach (['purchase_draft' => 'draft', 'purchase' => 'approved'] as $key => $state) {
    $out[$key] = $insert('purchaseorders', [
        'entities_id' => $ids['a'], 'name' => $canary, 'number' => $canary, 'state' => $state, 'currency' => 'EUR',
        'suppliers_id' => $supplier, 'budgets_id' => $budget, 'tickets_id' => $ticket,
        'order_date' => date('Y-m-d'), 'expected_date' => date('Y-01-01'), 'comment' => $canary,
    ]);
    $line = $insert('purchaselines', [
        'plugin_finops_purchaseorders_id' => $out[$key], 'name' => $canary, 'reference' => $canary,
        'itemtype' => Computer::class, 'quantity' => 2, 'unit_price' => '10.0000', 'tax_rate' => '20.000',
    ]);
}
$insert('purchasereceipts', [
    'plugin_finops_purchaseorders_id' => $out['purchase'], 'plugin_finops_purchaselines_id' => $line, 'quantity' => 1,
    'receipt_date' => date('Y-m-d'), 'delivery_number' => $canary,
]);
$insert('purchaseinvoices', [
    'plugin_finops_purchaseorders_id' => $out['purchase'], 'number' => $canary, 'invoice_date' => date('Y-m-d'),
    'net' => '10.00', 'tax' => '2.00',
]);
$out['purchase_supplier'] = $supplier;
$out['purchase_budget'] = $budget;
