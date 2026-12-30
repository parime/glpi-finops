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
 * Coûts des contrats et des licences de GLPI (issue #15). Les montants restent dans GLPI : le plugin
 * garde seulement le choix fait pour chaque objet (compté ou non) et, pour un mois clos, le total du
 * moment par entité, afin qu'un mois clos ne change plus.
 */
final class NativeCostTables implements FeatureTables
{
    public const DECISIONS = 'glpi_plugin_finops_nativedecisions';
    public const FROZEN = 'glpi_plugin_finops_nativefrozencosts';

    public static function install(string $keySign, string $charset, string $collation): void
    {
        global $DB;

        $options = "ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation} ROW_FORMAT=DYNAMIC";
        $tables = [
            self::DECISIONS => "
                `id` int {$keySign} NOT NULL AUTO_INCREMENT,
                `itemtype` varchar(100) NOT NULL DEFAULT '',
                `items_id` int {$keySign} NOT NULL DEFAULT '0',
                `decision` varchar(16) NOT NULL DEFAULT '',
                `users_id` int {$keySign} NOT NULL DEFAULT '0',
                `date_mod` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `unicity` (`itemtype`, `items_id`),
                KEY `users_id` (`users_id`)",
            self::FROZEN => "
                `id` int {$keySign} NOT NULL AUTO_INCREMENT,
                `entities_id` int {$keySign} NOT NULL DEFAULT '0',
                `usage_month` char(7) NOT NULL DEFAULT '',
                `itemtype` varchar(100) NOT NULL DEFAULT '',
                `currency` char(3) NOT NULL DEFAULT 'EUR',
                `cost` decimal(20,2) NOT NULL DEFAULT '0.00',
                `date_creation` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `unicity` (`entities_id`, `usage_month`, `itemtype`),
                KEY `usage_month` (`usage_month`)",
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
        $migration->dropTable(self::DECISIONS);
        $migration->dropTable(self::FROZEN);
    }

    public static function pluginClasses(): array
    {
        return [];
    }
}
