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

declare(strict_types=1);

namespace GlpiPlugin\Finops\Install;

use GlpiPlugin\Finops\PurchaseOrder;
use Migration;

/**
 * Commandes imputées aux budgets (issue #140) : commandes, lignes, réceptions, factures, et matériels créés à la
 * réception. Les documents joints et l'historique sont ceux de GLPI.
 */
final class PurchaseTables implements FeatureTables
{
    public const ORDERS = 'glpi_plugin_finops_purchaseorders';
    public const LINES = 'glpi_plugin_finops_purchaselines';
    public const RECEIPTS = 'glpi_plugin_finops_purchasereceipts';
    public const INVOICES = 'glpi_plugin_finops_purchaseinvoices';
    public const ITEMS = 'glpi_plugin_finops_purchaseitems';

    public static function install(string $keySign, string $charset, string $collation): void
    {
        global $DB;

        $options = "ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation} ROW_FORMAT=DYNAMIC";
        $tables = [
            self::ORDERS => "
                `id` int {$keySign} NOT NULL AUTO_INCREMENT,
                `entities_id` int {$keySign} NOT NULL DEFAULT '0',
                `name` varchar(255) NOT NULL DEFAULT '',
                `number` varchar(100) NOT NULL DEFAULT '',
                `state` varchar(16) NOT NULL DEFAULT 'draft',
                `suppliers_id` int {$keySign} NOT NULL DEFAULT '0',
                `budgets_id` int {$keySign} NOT NULL DEFAULT '0',
                `plugin_finops_costbudgets_id` int {$keySign} NOT NULL DEFAULT '0',
                `currency` char(3) NOT NULL DEFAULT 'EUR',
                `is_imported` tinyint NOT NULL DEFAULT '0',
                `order_date` date DEFAULT NULL,
                `expected_date` date DEFAULT NULL,
                `users_id` int {$keySign} NOT NULL DEFAULT '0',
                `tickets_id` int {$keySign} NOT NULL DEFAULT '0',
                `request_amount` decimal(20,2) NOT NULL DEFAULT '0.00',
                `comment` text,
                `date_creation` timestamp NULL DEFAULT NULL,
                `date_mod` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `entities_id` (`entities_id`),
                KEY `state` (`state`),
                KEY `suppliers_id` (`suppliers_id`),
                KEY `budgets_id` (`budgets_id`),
                KEY `plugin_finops_costbudgets_id` (`plugin_finops_costbudgets_id`),
                KEY `users_id` (`users_id`),
                KEY `tickets_id` (`tickets_id`)",
            self::LINES => "
                `id` int {$keySign} NOT NULL AUTO_INCREMENT,
                `plugin_finops_purchaseorders_id` int {$keySign} NOT NULL DEFAULT '0',
                `name` varchar(255) NOT NULL DEFAULT '',
                `reference` varchar(100) NOT NULL DEFAULT '',
                `itemtype` varchar(100) NOT NULL DEFAULT '',
                `quantity` int NOT NULL DEFAULT '1',
                `unit_price` decimal(20,4) NOT NULL DEFAULT '0.0000',
                `tax_rate` decimal(7,3) NOT NULL DEFAULT '0.000',
                PRIMARY KEY (`id`),
                KEY `plugin_finops_purchaseorders_id` (`plugin_finops_purchaseorders_id`)",
            self::RECEIPTS => "
                `id` int {$keySign} NOT NULL AUTO_INCREMENT,
                `plugin_finops_purchaseorders_id` int {$keySign} NOT NULL DEFAULT '0',
                `plugin_finops_purchaselines_id` int {$keySign} NOT NULL DEFAULT '0',
                `quantity` int NOT NULL DEFAULT '0',
                `receipt_date` date DEFAULT NULL,
                `delivery_number` varchar(100) NOT NULL DEFAULT '',
                `users_id` int {$keySign} NOT NULL DEFAULT '0',
                `date_creation` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `plugin_finops_purchaseorders_id` (`plugin_finops_purchaseorders_id`),
                KEY `plugin_finops_purchaselines_id` (`plugin_finops_purchaselines_id`),
                KEY `users_id` (`users_id`)",
            self::INVOICES => "
                `id` int {$keySign} NOT NULL AUTO_INCREMENT,
                `plugin_finops_purchaseorders_id` int {$keySign} NOT NULL DEFAULT '0',
                `number` varchar(100) NOT NULL DEFAULT '',
                `invoice_date` date DEFAULT NULL,
                `net` decimal(20,2) NOT NULL DEFAULT '0.00',
                `tax` decimal(20,2) NOT NULL DEFAULT '0.00',
                `users_id` int {$keySign} NOT NULL DEFAULT '0',
                `date_creation` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `plugin_finops_purchaseorders_id` (`plugin_finops_purchaseorders_id`),
                KEY `invoice_date` (`invoice_date`),
                KEY `users_id` (`users_id`)",
            self::ITEMS => "
                `id` int {$keySign} NOT NULL AUTO_INCREMENT,
                `plugin_finops_purchaseorders_id` int {$keySign} NOT NULL DEFAULT '0',
                `plugin_finops_purchasereceipts_id` int {$keySign} NOT NULL DEFAULT '0',
                `itemtype` varchar(100) NOT NULL DEFAULT '',
                `items_id` int {$keySign} NOT NULL DEFAULT '0',
                PRIMARY KEY (`id`),
                UNIQUE KEY `unicity` (`itemtype`, `items_id`),
                KEY `plugin_finops_purchaseorders_id` (`plugin_finops_purchaseorders_id`),
                KEY `plugin_finops_purchasereceipts_id` (`plugin_finops_purchasereceipts_id`)",
        ];
        $new = !$DB->tableExists(self::ORDERS);
        foreach ($tables as $table => $columns) {
            if (!$DB->tableExists($table)) {
                $DB->doQuery("CREATE TABLE `{$table}` ({$columns}) {$options}");
            }
        }
        if ($new) {
            // Mise à jour : l'alerte sur l'engagé rejoint les notifications des budgets, une seule fois.
            BudgetTables::addCommittedAlert();
        }
    }

    public static function migrate(Migration $migration): void
    {
        // Tables nouvelles : rien à migrer.
    }

    public static function uninstall(Migration $migration): void
    {
        foreach ([self::ITEMS, self::INVOICES, self::RECEIPTS, self::LINES, self::ORDERS] as $table) {
            $migration->dropTable($table);
        }
    }

    public static function pluginClasses(): array
    {
        return [PurchaseOrder::class];
    }
}
