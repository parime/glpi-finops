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

use GlpiPlugin\Finops\CarbonImport;
use Migration;

/**
 * Empreinte carbone (issue #21) : journal des fichiers importés, chiffres des fournisseurs, jeux de facteurs
 * d'émission de l'administrateur et, pour un mois clos, le jeu en vigueur à la clôture.
 */
final class CarbonTables implements FeatureTables
{
    public const IMPORTS = 'glpi_plugin_finops_carbonimports';
    public const EMISSIONS = 'glpi_plugin_finops_carbonemissions';
    public const SETS = 'glpi_plugin_finops_carbonfactorsets';
    public const FACTORS = 'glpi_plugin_finops_carbonfactors';
    public const FROZEN = 'glpi_plugin_finops_carbonfrozensets';

    public static function install(string $keySign, string $charset, string $collation): void
    {
        global $DB;

        $options = "ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation} ROW_FORMAT=DYNAMIC";
        $tables = [
            self::IMPORTS => "
                `id` int {$keySign} NOT NULL AUTO_INCREMENT,
                `entities_id` int {$keySign} NOT NULL DEFAULT '0',
                `users_id` int {$keySign} NOT NULL DEFAULT '0',
                `source` varchar(64) NOT NULL DEFAULT '',
                `filename` varchar(255) NOT NULL DEFAULT '',
                `lines_created` int NOT NULL DEFAULT '0',
                `lines_updated` int NOT NULL DEFAULT '0',
                `lines_rejected` int NOT NULL DEFAULT '0',
                `date_creation` timestamp NULL DEFAULT NULL,
                `date_mod` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `entities_id` (`entities_id`),
                KEY `users_id` (`users_id`),
                KEY `date_creation` (`date_creation`)",
            self::EMISSIONS => "
                `id` int {$keySign} NOT NULL AUTO_INCREMENT,
                `entities_id` int {$keySign} NOT NULL DEFAULT '0',
                `plugin_finops_carbonimports_id` int {$keySign} NOT NULL DEFAULT '0',
                `usage_month` char(7) NOT NULL DEFAULT '',
                `provider` varchar(64) NOT NULL DEFAULT '',
                `account` varchar(255) NOT NULL DEFAULT '',
                `service` varchar(255) NOT NULL DEFAULT '',
                `region` varchar(255) NOT NULL DEFAULT '',
                `resource` varchar(255) NOT NULL DEFAULT '',
                `kg_market` decimal(20,6) DEFAULT NULL,
                `kg_location` decimal(20,6) DEFAULT NULL,
                `model_version` varchar(64) NOT NULL DEFAULT '',
                `source_key` char(64) NOT NULL DEFAULT '',
                `date_creation` timestamp NULL DEFAULT NULL,
                `date_mod` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `unicity` (`entities_id`, `source_key`),
                KEY `plugin_finops_carbonimports_id` (`plugin_finops_carbonimports_id`),
                KEY `usage_month` (`usage_month`, `provider`)",
            self::SETS => "
                `id` int {$keySign} NOT NULL AUTO_INCREMENT,
                `name` varchar(255) NOT NULL DEFAULT '',
                `version` varchar(64) NOT NULL DEFAULT '',
                `published_on` date DEFAULT NULL,
                `source` varchar(255) NOT NULL DEFAULT '',
                `license` varchar(255) NOT NULL DEFAULT '',
                `users_id` int {$keySign} NOT NULL DEFAULT '0',
                `date_creation` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `unicity` (`name`, `version`),
                KEY `users_id` (`users_id`)",
            self::FACTORS => "
                `id` int {$keySign} NOT NULL AUTO_INCREMENT,
                `plugin_finops_carbonfactorsets_id` int {$keySign} NOT NULL DEFAULT '0',
                `provider` varchar(64) NOT NULL DEFAULT '',
                `service` varchar(255) NOT NULL DEFAULT '',
                `region` varchar(255) NOT NULL DEFAULT '',
                `currency` char(3) NOT NULL DEFAULT '',
                `kg_per_unit` decimal(20,10) NOT NULL DEFAULT '0.0000000000',
                PRIMARY KEY (`id`),
                KEY `plugin_finops_carbonfactorsets_id` (`plugin_finops_carbonfactorsets_id`)",
            self::FROZEN => "
                `id` int {$keySign} NOT NULL AUTO_INCREMENT,
                `entities_id` int {$keySign} NOT NULL DEFAULT '0',
                `usage_month` char(7) NOT NULL DEFAULT '',
                `factor_set` varchar(32) NOT NULL DEFAULT '',
                `date_creation` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `unicity` (`entities_id`, `usage_month`),
                KEY `factor_set` (`factor_set`)",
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
        foreach ([self::EMISSIONS, self::IMPORTS, self::FACTORS, self::SETS, self::FROZEN] as $table) {
            $migration->dropTable($table);
        }
    }

    public static function pluginClasses(): array
    {
        return [CarbonImport::class];
    }
}
