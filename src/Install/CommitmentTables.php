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
 * Engagements (issue #20) : totaux de chaque import par mois, service et engagement, supprimés avec lui, et
 * contrat GLPI créé par une personne pour un engagement. Les colonnes « gaps » comptent les lignes dont
 * l'export ne donne pas le montant.
 */
final class CommitmentTables implements FeatureTables
{
    public const USAGES = 'glpi_plugin_finops_commitmentusages';
    public const CONTRACTS = 'glpi_plugin_finops_commitmentcontracts';

    public static function install(string $keySign, string $charset, string $collation): void
    {
        global $DB;

        $options = "ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation} ROW_FORMAT=DYNAMIC";
        $tables = [
            self::USAGES => "
                `id` int {$keySign} NOT NULL AUTO_INCREMENT,
                `entities_id` int {$keySign} NOT NULL DEFAULT '0',
                `plugin_finops_costimports_id` int {$keySign} NOT NULL DEFAULT '0',
                `usage_month` char(7) NOT NULL DEFAULT '',
                `provider` varchar(64) NOT NULL DEFAULT '',
                `service` varchar(255) NOT NULL DEFAULT '',
                `currency` char(3) NOT NULL DEFAULT 'EUR',
                `is_commitment` tinyint NOT NULL DEFAULT '0',
                `commitment` varchar(255) NOT NULL DEFAULT '',
                `name` varchar(255) NOT NULL DEFAULT '',
                `type` varchar(100) NOT NULL DEFAULT '',
                `begin_date` date DEFAULT NULL,
                `end_date` date DEFAULT NULL,
                `used` decimal(20,6) NOT NULL DEFAULT '0.000000',
                `unused` decimal(20,6) NOT NULL DEFAULT '0.000000',
                `cost_gaps` int NOT NULL DEFAULT '0',
                `list_cost` decimal(20,6) NOT NULL DEFAULT '0.000000',
                `list_covered` decimal(20,6) NOT NULL DEFAULT '0.000000',
                `list_lines` int NOT NULL DEFAULT '0',
                `list_gaps` int NOT NULL DEFAULT '0',
                `date_creation` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `entities_id` (`entities_id`),
                KEY `plugin_finops_costimports_id` (`plugin_finops_costimports_id`),
                KEY `usage_month` (`usage_month`),
                KEY `end_date` (`end_date`)",
            self::CONTRACTS => "
                `id` int {$keySign} NOT NULL AUTO_INCREMENT,
                `entities_id` int {$keySign} NOT NULL DEFAULT '0',
                `provider` varchar(64) NOT NULL DEFAULT '',
                `commitment` varchar(255) NOT NULL DEFAULT '',
                `contracts_id` int {$keySign} NOT NULL DEFAULT '0',
                `users_id` int {$keySign} NOT NULL DEFAULT '0',
                `date_creation` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `unicity` (`entities_id`, `provider`, `commitment`),
                KEY `contracts_id` (`contracts_id`),
                KEY `users_id` (`users_id`)",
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
        $migration->dropTable(self::USAGES);
        $migration->dropTable(self::CONTRACTS);
    }

    public static function pluginClasses(): array
    {
        return [];
    }
}
