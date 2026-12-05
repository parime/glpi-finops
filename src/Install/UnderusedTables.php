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

use GlpiPlugin\Finops\UnderusedReview;
use GlpiPlugin\Finops\UnderusedTicket;
use Migration;

/**
 * Ressources sous-utilisées (issue #8) : constats marqués « justifiés » (commentaire et date de
 * revue) et tickets proposés reliés à une ressource. Les constats eux-mêmes ne sont pas enregistrés :
 * ils sont recalculés à chaque affichage depuis les coûts importés. Découvertes par
 * FeatureTablesRegistry.
 */
final class UnderusedTables implements FeatureTables
{
    public const REVIEWS = 'glpi_plugin_finops_underusedreviews';
    public const TICKETS = 'glpi_plugin_finops_underusedtickets';

    public static function install(string $keySign, string $charset, string $collation): void
    {
        global $DB;

        $options = "ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation} ROW_FORMAT=DYNAMIC";
        $tables = [
            self::REVIEWS => "
                `id` int {$keySign} NOT NULL AUTO_INCREMENT,
                `entities_id` int {$keySign} NOT NULL DEFAULT '0',
                `plugin_finops_resources_id` int {$keySign} NOT NULL DEFAULT '0',
                `detection` varchar(32) NOT NULL DEFAULT '',
                `comment` text,
                `review_date` date DEFAULT NULL,
                `users_id` int {$keySign} NOT NULL DEFAULT '0',
                `date_creation` timestamp NULL DEFAULT NULL,
                `date_mod` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `unicity` (`plugin_finops_resources_id`, `detection`),
                KEY `entities_id` (`entities_id`),
                KEY `users_id` (`users_id`),
                KEY `review_date` (`review_date`)",
            self::TICKETS => "
                `id` int {$keySign} NOT NULL AUTO_INCREMENT,
                `entities_id` int {$keySign} NOT NULL DEFAULT '0',
                `plugin_finops_resources_id` int {$keySign} NOT NULL DEFAULT '0',
                `detection` varchar(32) NOT NULL DEFAULT '',
                `tickets_id` int {$keySign} NOT NULL DEFAULT '0',
                `users_id` int {$keySign} NOT NULL DEFAULT '0',
                `date_creation` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `unicity` (`plugin_finops_resources_id`, `tickets_id`),
                KEY `entities_id` (`entities_id`),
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
    }

    public static function uninstall(Migration $migration): void
    {
        $migration->dropTable(self::TICKETS);
        $migration->dropTable(self::REVIEWS);
    }

    public static function pluginClasses(): array
    {
        return [UnderusedReview::class, UnderusedTicket::class];
    }
}
