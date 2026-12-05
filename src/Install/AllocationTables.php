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

use GlpiPlugin\Finops\ChargebackRule;
use Migration;

/**
 * Règles de refacturation (issue #7) : axe de répartition, coûts partagés et règle qui les répartit.
 * Données de gestion saisies dans Gestion > FinOps > Répartition ; aucune écriture comptable.
 * Découverte par FeatureTablesRegistry.
 */
final class AllocationTables implements FeatureTables
{
    public const RULES = 'glpi_plugin_finops_chargebackrules';

    public static function install(string $keySign, string $charset, string $collation): void
    {
        global $DB;

        if ($DB->tableExists(self::RULES)) {
            return;
        }
        $options = "ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation} ROW_FORMAT=DYNAMIC";
        $DB->doQuery("CREATE TABLE `" . self::RULES . "` (
            `id` int {$keySign} NOT NULL AUTO_INCREMENT,
            `entities_id` int {$keySign} NOT NULL DEFAULT '0',
            `is_recursive` tinyint NOT NULL DEFAULT '0',
            `name` varchar(255) NOT NULL DEFAULT '',
            `dimension` varchar(32) NOT NULL DEFAULT 'cost_center',
            `tag_key` varchar(255) NOT NULL DEFAULT '',
            `shared_scope` varchar(32) NOT NULL DEFAULT 'none',
            `shared_value` varchar(255) NOT NULL DEFAULT '',
            `method` varchar(32) NOT NULL DEFAULT 'proportional',
            `allocation_keys` text,
            `is_active` tinyint NOT NULL DEFAULT '1',
            `comment` text,
            `date_creation` timestamp NULL DEFAULT NULL,
            `date_mod` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            KEY `entities_id` (`entities_id`),
            KEY `is_active` (`is_active`)
        ) {$options}");
    }

    public static function migrate(Migration $migration): void
    {
    }

    public static function uninstall(Migration $migration): void
    {
        $migration->dropTable(self::RULES);
    }

    public static function pluginClasses(): array
    {
        return [ChargebackRule::class];
    }
}
