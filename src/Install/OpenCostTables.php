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

use GlpiPlugin\Finops\OpenCostCluster;
use Migration;

/**
 * Clusters Kubernetes lus par OpenCost (issue #131) : connexion (jeton chiffré par GLPI), mois lus
 * avec les réglages qui leur sont appliqués, et coût de chaque charge de travail dans le mois.
 */
final class OpenCostTables implements FeatureTables
{
    public const CLUSTERS = 'glpi_plugin_finops_opencostclusters';
    public const MONTHS = 'glpi_plugin_finops_opencostmonths';
    public const ALLOCATIONS = 'glpi_plugin_finops_opencostallocations';

    public static function install(string $keySign, string $charset, string $collation): void
    {
        global $DB;

        $options = "ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation} ROW_FORMAT=DYNAMIC";
        $tables = [
            self::CLUSTERS => "
                `id` int {$keySign} NOT NULL AUTO_INCREMENT,
                `entities_id` int {$keySign} NOT NULL DEFAULT '0',
                `name` varchar(255) NOT NULL DEFAULT '',
                `url` varchar(255) NOT NULL DEFAULT '',
                `token` text,
                `allow_self_signed` tinyint NOT NULL DEFAULT '0',
                `billing_mode` varchar(16) NOT NULL DEFAULT 'split',
                `idle_mode` varchar(16) NOT NULL DEFAULT 'separate',
                `billed_scope` varchar(16) NOT NULL DEFAULT 'none',
                `billed_value` varchar(255) NOT NULL DEFAULT '',
                `currency` char(3) NOT NULL DEFAULT 'EUR',
                `months` int NOT NULL DEFAULT '1',
                `is_scheduled` tinyint NOT NULL DEFAULT '0',
                `read_until` date NULL DEFAULT NULL,
                `last_read` timestamp NULL DEFAULT NULL,
                `last_success` timestamp NULL DEFAULT NULL,
                `last_status` varchar(16) NOT NULL DEFAULT '',
                `last_message` varchar(255) NOT NULL DEFAULT '',
                `date_creation` timestamp NULL DEFAULT NULL,
                `date_mod` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `entities_id` (`entities_id`),
                KEY `is_scheduled` (`is_scheduled`)",
            self::MONTHS => "
                `id` int {$keySign} NOT NULL AUTO_INCREMENT,
                `plugin_finops_opencostclusters_id` int {$keySign} NOT NULL DEFAULT '0',
                `entities_id` int {$keySign} NOT NULL DEFAULT '0',
                `usage_month` char(7) NOT NULL DEFAULT '',
                `days` int NOT NULL DEFAULT '0',
                `billing_mode` varchar(16) NOT NULL DEFAULT 'split',
                `idle_mode` varchar(16) NOT NULL DEFAULT 'separate',
                `billed_scope` varchar(16) NOT NULL DEFAULT 'none',
                `billed_value` varchar(255) NOT NULL DEFAULT '',
                `currency` char(3) NOT NULL DEFAULT 'EUR',
                `date_mod` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `unicity` (`plugin_finops_opencostclusters_id`, `usage_month`),
                KEY `entities_id` (`entities_id`),
                KEY `usage_month` (`usage_month`)",
            self::ALLOCATIONS => "
                `id` int {$keySign} NOT NULL AUTO_INCREMENT,
                `plugin_finops_opencostmonths_id` int {$keySign} NOT NULL DEFAULT '0',
                `alloc_key` char(64) NOT NULL DEFAULT '',
                `kind` varchar(16) NOT NULL DEFAULT 'workload',
                `cluster` varchar(255) NOT NULL DEFAULT '',
                `namespace` varchar(255) NOT NULL DEFAULT '',
                `controller_kind` varchar(64) NOT NULL DEFAULT '',
                `controller` varchar(255) NOT NULL DEFAULT '',
                `cost` decimal(20,6) NOT NULL DEFAULT '0.000000',
                PRIMARY KEY (`id`),
                UNIQUE KEY `unicity` (`plugin_finops_opencostmonths_id`, `alloc_key`)",
        ];
        foreach ($tables as $table => $columns) {
            if (!$DB->tableExists($table)) {
                $DB->doQuery("CREATE TABLE `{$table}` ({$columns}) {$options}");
            }
        }
    }

    public static function migrate(Migration $migration): void
    {
    }

    public static function uninstall(Migration $migration): void
    {
        $migration->dropTable(self::ALLOCATIONS);
        $migration->dropTable(self::MONTHS);
        $migration->dropTable(self::CLUSTERS);
    }

    public static function pluginClasses(): array
    {
        return [OpenCostCluster::class];
    }
}
