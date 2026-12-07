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

use GlpiPlugin\Finops\AccountingExport;
use Migration;

/**
 * Export comptable (issue #22) : journal des exports et des réouvertures (qui, quand, quel mois,
 * quelle entité, format, montants), et mois clos par entité (aucun import ni suppression de coûts
 * de ce mois dans cette entité tant qu'il n'est pas rouvert).
 */
final class AccountingExportTables implements FeatureTables
{
    public const EXPORTS = 'glpi_plugin_finops_accountingexports';
    public const CLOSED_MONTHS = 'glpi_plugin_finops_closedmonths';

    public static function install(string $keySign, string $charset, string $collation): void
    {
        global $DB;

        $options = "ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation} ROW_FORMAT=DYNAMIC";
        $tables = [
            self::EXPORTS => "
                `id` int {$keySign} NOT NULL AUTO_INCREMENT,
                `entities_id` int {$keySign} NOT NULL DEFAULT '0',
                `is_recursive` tinyint NOT NULL DEFAULT '0',
                `users_id` int {$keySign} NOT NULL DEFAULT '0',
                `action` varchar(16) NOT NULL DEFAULT 'export',
                `usage_month` char(7) NOT NULL DEFAULT '',
                `is_closing` tinyint NOT NULL DEFAULT '0',
                `rows_count` int NOT NULL DEFAULT '0',
                `totals` text,
                `format` varchar(64) NOT NULL DEFAULT '',
                `date_creation` timestamp NULL DEFAULT NULL,
                `date_mod` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `entities_id` (`entities_id`),
                KEY `users_id` (`users_id`),
                KEY `usage_month` (`usage_month`),
                KEY `date_creation` (`date_creation`)",
            self::CLOSED_MONTHS => "
                `id` int {$keySign} NOT NULL AUTO_INCREMENT,
                `entities_id` int {$keySign} NOT NULL DEFAULT '0',
                `usage_month` char(7) NOT NULL DEFAULT '',
                `plugin_finops_accountingexports_id` int {$keySign} NOT NULL DEFAULT '0',
                `users_id` int {$keySign} NOT NULL DEFAULT '0',
                `date_creation` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `unicity` (`entities_id`, `usage_month`),
                KEY `usage_month` (`usage_month`),
                KEY `plugin_finops_accountingexports_id` (`plugin_finops_accountingexports_id`)",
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
        foreach ([self::CLOSED_MONTHS, self::EXPORTS] as $table) {
            $migration->dropTable($table);
        }
    }

    public static function pluginClasses(): array
    {
        return [AccountingExport::class];
    }
}
