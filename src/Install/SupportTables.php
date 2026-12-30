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
 * Tables des coûts du support (issue #166) : tarifs horaires des techniciens, relevés mensuels clos
 * par entité, leurs lignes, leurs soldes de forfaits figés et les frais forfaitaires (issue #156). Les
 * tâches restent dans GLPI, lues et jamais modifiées. Découvertes par FeatureTablesRegistry.
 */
final class SupportTables implements FeatureTables
{
    public const RATES = 'glpi_plugin_finops_supportrates';
    public const STATEMENTS = 'glpi_plugin_finops_supportstatements';
    public const LINES = 'glpi_plugin_finops_supportstatementlines';
    public const CREDITS = 'glpi_plugin_finops_supportstatementcredits';
    public const FEES = 'glpi_plugin_finops_supportfees';

    public static function install(string $keySign, string $charset, string $collation): void
    {
        global $DB;

        $options = "ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation} ROW_FORMAT=DYNAMIC";
        $tables = [
            self::RATES => "
                `id` int {$keySign} NOT NULL AUTO_INCREMENT,
                `users_id` int {$keySign} NOT NULL DEFAULT '0',
                `hourly_rate` decimal(20,4) NOT NULL DEFAULT '0.0000',
                `currency` char(3) NOT NULL DEFAULT 'EUR',
                `date_mod` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `users_id` (`users_id`)",
            self::STATEMENTS => "
                `id` int {$keySign} NOT NULL AUTO_INCREMENT,
                `entities_id` int {$keySign} NOT NULL DEFAULT '0',
                `month` char(7) NOT NULL DEFAULT '',
                `entity` text,
                `users_id` int {$keySign} NOT NULL DEFAULT '0',
                `date_creation` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `unicity` (`entities_id`, `month`),
                KEY `month` (`month`),
                KEY `users_id` (`users_id`)",
            self::LINES => "
                `id` int {$keySign} NOT NULL AUTO_INCREMENT,
                `plugin_finops_supportstatements_id` int {$keySign} NOT NULL DEFAULT '0',
                `tickettasks_id` int {$keySign} NOT NULL DEFAULT '0',
                `tickets_id` int {$keySign} NOT NULL DEFAULT '0',
                `ticket` varchar(255) NOT NULL DEFAULT '',
                `task_date` timestamp NULL DEFAULT NULL,
                `users_id_tech` int {$keySign} NOT NULL DEFAULT '0',
                `technician` varchar(255) NOT NULL DEFAULT '',
                `taskcategories_id` int {$keySign} NOT NULL DEFAULT '0',
                `category` text,
                `seconds` int NOT NULL DEFAULT '0',
                `status` varchar(16) NOT NULL DEFAULT '',
                `cost_center` varchar(255) NOT NULL DEFAULT '',
                `hourly_rate` decimal(20,4) DEFAULT NULL,
                `currency` char(3) NOT NULL DEFAULT '',
                `amount` decimal(20,4) DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `plugin_finops_supportstatements_id` (`plugin_finops_supportstatements_id`),
                KEY `tickettasks_id` (`tickettasks_id`),
                KEY `tickets_id` (`tickets_id`),
                KEY `users_id_tech` (`users_id_tech`),
                KEY `taskcategories_id` (`taskcategories_id`)",
            // Solde de chaque forfait de temps à la fin du mois clos, dans l'unité du forfait.
            self::CREDITS => "
                `id` int {$keySign} NOT NULL AUTO_INCREMENT,
                `plugin_finops_supportstatements_id` int {$keySign} NOT NULL DEFAULT '0',
                `plugin_finops_timecredits_id` int {$keySign} NOT NULL DEFAULT '0',
                `name` varchar(255) NOT NULL DEFAULT '',
                `begin_date` date DEFAULT NULL,
                `end_date` date DEFAULT NULL,
                `unit` varchar(8) NOT NULL DEFAULT 'hour',
                `available` decimal(12,2) NOT NULL DEFAULT '0.00',
                `month_consumed` decimal(12,2) NOT NULL DEFAULT '0.00',
                `consumed` decimal(12,2) NOT NULL DEFAULT '0.00',
                `remaining` decimal(12,2) NOT NULL DEFAULT '0.00',
                PRIMARY KEY (`id`),
                KEY `plugin_finops_supportstatements_id` (`plugin_finops_supportstatements_id`),
                KEY `plugin_finops_timecredits_id` (`plugin_finops_timecredits_id`)",
            // Frais forfaitaire d'un client. Relevé 0 : mois ouvert ; sinon frais figé dans ce relevé clos,
            // avec le titre du ticket et le centre de coût du moment.
            self::FEES => "
                `id` int {$keySign} NOT NULL AUTO_INCREMENT,
                `entities_id` int {$keySign} NOT NULL DEFAULT '0',
                `plugin_finops_supportstatements_id` int {$keySign} NOT NULL DEFAULT '0',
                `fee_date` date DEFAULT NULL,
                `type` varchar(16) NOT NULL DEFAULT '',
                `name` varchar(255) NOT NULL DEFAULT '',
                `tickets_id` int {$keySign} NOT NULL DEFAULT '0',
                `ticket` varchar(255) NOT NULL DEFAULT '',
                `cost_center` varchar(255) NOT NULL DEFAULT '',
                `amount` decimal(20,4) NOT NULL DEFAULT '0.0000',
                `currency` char(3) NOT NULL DEFAULT 'EUR',
                `users_id` int {$keySign} NOT NULL DEFAULT '0',
                `date_creation` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `entity_date` (`entities_id`, `fee_date`),
                KEY `plugin_finops_supportstatements_id` (`plugin_finops_supportstatements_id`),
                KEY `tickets_id` (`tickets_id`),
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
        global $DB;

        // Issue #156 : nom du client gardé à la clôture ; vide pour les mois clos avant cette version,
        // dont les soldes de forfaits n'ont pas été gardés non plus.
        if (!$DB->fieldExists(self::STATEMENTS, 'entity')) {
            $migration->addField(self::STATEMENTS, 'entity', 'text', ['after' => 'month']);
            $migration->migrationOneTable(self::STATEMENTS);
        }
    }

    public static function uninstall(Migration $migration): void
    {
        foreach ([self::FEES, self::CREDITS, self::LINES, self::STATEMENTS, self::RATES] as $table) {
            $migration->dropTable($table);
        }
    }

    public static function pluginClasses(): array
    {
        return [];
    }
}
