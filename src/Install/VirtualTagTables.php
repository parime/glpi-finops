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

use GlpiPlugin\Finops\VirtualTag;
use Migration;

/**
 * Étiquettes virtuelles (issue #168) : une étiquette et ses règles ordonnées, et la copie des règles
 * gardée à la clôture d'un mois, pour que ses chiffres ne changent plus. Aucune valeur n'est écrite sur
 * les lignes de coût. Découverte par FeatureTablesRegistry.
 */
final class VirtualTagTables implements FeatureTables
{
    public const TAGS = 'glpi_plugin_finops_virtualtags';
    public const FROZEN = 'glpi_plugin_finops_virtualtagfreezes';

    public static function install(string $keySign, string $charset, string $collation): void
    {
        global $DB;

        $options = "ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation} ROW_FORMAT=DYNAMIC";
        $tables = [
            self::TAGS => "
                `id` int {$keySign} NOT NULL AUTO_INCREMENT,
                `entities_id` int {$keySign} NOT NULL DEFAULT '0',
                `is_recursive` tinyint NOT NULL DEFAULT '0',
                `name` varchar(100) NOT NULL DEFAULT '',
                `rules` mediumtext,
                `fallback` varchar(16) NOT NULL DEFAULT 'none',
                `default_value` varchar(100) NOT NULL DEFAULT '',
                `is_active` tinyint NOT NULL DEFAULT '1',
                `comment` text,
                `date_creation` timestamp NULL DEFAULT NULL,
                `date_mod` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `unicity` (`entities_id`, `name`),
                KEY `is_active` (`is_active`)",
            self::FROZEN => "
                `id` int {$keySign} NOT NULL AUTO_INCREMENT,
                `entities_id` int {$keySign} NOT NULL DEFAULT '0',
                `usage_month` char(7) NOT NULL DEFAULT '',
                `content` longtext,
                `date_creation` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `unicity` (`entities_id`, `usage_month`),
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
    }

    public static function uninstall(Migration $migration): void
    {
        $migration->dropTable(self::FROZEN);
        $migration->dropTable(self::TAGS);
    }

    public static function pluginClasses(): array
    {
        return [VirtualTag::class];
    }
}
