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

// Issue #140 : une commande approuvée par entité, imputée à un budget GLPI de cette entité, avec une ligne,
// une réception et une facture ; la configuration active les commandes. Fragment de
// tests/security/setup.php ($DB, $ids, $a, $b, $add, $profileId).

use GlpiPlugin\Finops\Config as FinopsConfig;
use GlpiPlugin\Finops\PurchaseEntries;
use GlpiPlugin\Finops\PurchaseOrder;

FinopsConfig::savePurchases(['purchase_orders' => 1]);
$profileId('FinOps securite - gestionnaire A', ['budget' => READ]);
foreach (['A' => $a, 'B' => $b] as $suffix => $entity) {
    $order = new PurchaseOrder();
    if (!$order->getFromDBByCrit(['name' => 'Commande securite ' . $suffix])) {
        $budget = $add(new Budget(), [
            'name' => 'Enveloppe commandes securite ' . $suffix, 'entities_id' => $entity, 'value' => 1000,
            'begin_date' => date('Y-01-01'), 'end_date' => date('Y-12-31'),
        ]);
        $add($order, [
            'name' => 'Commande securite ' . $suffix, 'entities_id' => $entity, 'currency' => 'EUR',
            'number' => 'BC-SECURITE-' . $suffix, 'target' => 'core_' . $budget,
        ]);
        $order->getFromDB($order->getID());
        PurchaseEntries::saveLine($order, [
            'name' => 'Ligne securite ' . $suffix, 'quantity' => 2, 'unit_price' => '100', 'tax_rate' => '20',
        ]);
        $order->apply('approve');
        $line = $DB->request([
            'FROM'  => 'glpi_plugin_finops_purchaselines',
            'WHERE' => ['plugin_finops_purchaseorders_id' => $order->getID()],
        ])->current();
        PurchaseEntries::receive($order, ['quantity' => [$line['id'] => 1], 'receipt_date' => date('Y-m-d')]);
        PurchaseEntries::invoice($order, [
            'number' => 'F-SECURITE-' . $suffix, 'invoice_date' => date('Y-m-d'), 'net' => '100', 'tax' => '20',
        ]);
    }
    $ids['purchase_' . $suffix] = (int) $order->getID();
}
