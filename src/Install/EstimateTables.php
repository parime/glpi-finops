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

use Migration;

/**
 * Estimations avant déploiement (issue #170) : une par ticket, changement ou projet, ses lignes, et les prix publics
 * déjà lus. Sans entité propre : les droits et l'entité sont ceux de l'élément estimé.
 */
final class EstimateTables implements FeatureTables
{
    public const ESTIMATES = 'glpi_plugin_finops_estimates';
    public const LINES = 'glpi_plugin_finops_estimatelines';
    public const PRICES = 'glpi_plugin_finops_estimateprices';

    /** Clé étrangère vers ESTIMATES. */
    public const FOREIGN_KEY = 'plugin_finops_estimates_id';

    public static function install(string $keySign, string $charset, string $collation): void
    {
        global $DB;

        $options = "ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation} ROW_FORMAT=DYNAMIC";
        $tables = [
            self::ESTIMATES => "
                `id` int {$keySign} NOT NULL AUTO_INCREMENT,
                `itemtype` varchar(100) NOT NULL DEFAULT '',
                `items_id` int {$keySign} NOT NULL DEFAULT '0',
                `budgets_id` int {$keySign} NOT NULL DEFAULT '0',
                `plugin_finops_costbudgets_id` int {$keySign} NOT NULL DEFAULT '0',
                `unpriced` int NOT NULL DEFAULT '0',
                `users_id` int {$keySign} NOT NULL DEFAULT '0',
                `date_creation` timestamp NULL DEFAULT NULL,
                `date_mod` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `unicity` (`itemtype`, `items_id`),
                KEY `budgets_id` (`budgets_id`),
                KEY `plugin_finops_costbudgets_id` (`plugin_finops_costbudgets_id`),
                KEY `users_id` (`users_id`)",
            // unit_price NULL : prix inconnu, jamais un prix nul.
            self::LINES => "
                `id` int {$keySign} NOT NULL AUTO_INCREMENT,
                `plugin_finops_estimates_id` int {$keySign} NOT NULL DEFAULT '0',
                `source` varchar(16) NOT NULL DEFAULT 'manual',
                `name` varchar(255) NOT NULL DEFAULT '',
                `detail` varchar(255) NOT NULL DEFAULT '',
                `quantity` decimal(20,4) NOT NULL DEFAULT '1.0000',
                `price_unit` varchar(8) NOT NULL DEFAULT 'month',
                `unit_price` decimal(20,8) DEFAULT NULL,
                `currency` char(3) NOT NULL DEFAULT 'EUR',
                `hours` decimal(7,2) NOT NULL DEFAULT '730.00',
                `months` int NOT NULL DEFAULT '12',
                `is_partial` tinyint NOT NULL DEFAULT '0',
                `price_date` date DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `plugin_finops_estimates_id` (`plugin_finops_estimates_id`)",
            self::PRICES => "
                `id` int {$keySign} NOT NULL AUTO_INCREMENT,
                `query_hash` char(64) NOT NULL DEFAULT '',
                `offers` longtext,
                `date_creation` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `query_hash` (`query_hash`),
                KEY `date_creation` (`date_creation`)",
        ];
        foreach ($tables as $table => $columns) {
            if (!$DB->tableExists($table)) {
                $DB->doQuery("CREATE TABLE `{$table}` ({$columns}) {$options}");
            }
        }
    }

    public static function migrate(Migration $migration): void
    {
        // Tables nouvelles : rien à migrer.
    }

    public static function uninstall(Migration $migration): void
    {
        foreach ([self::PRICES, self::LINES, self::ESTIMATES] as $table) {
            $migration->dropTable($table);
        }
    }

    public static function pluginClasses(): array
    {
        return [];
    }
}
