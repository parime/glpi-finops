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

use GlpiPlugin\Finops\CostView;
use GlpiPlugin\Finops\CostViewSender;
use GlpiPlugin\Finops\NotificationTargetCostView;
use Migration;

/**
 * Vues de coûts enregistrées (issue #169) : les vues, leurs destinataires (utilisateurs et groupes de
 * GLPI, jamais une adresse libre) et le journal des envois. L'index unique du journal (vue,
 * utilisateur, période) empêche d'envoyer deux fois la même période à la même personne.
 */
final class CostViewTables implements FeatureTables
{
    public const VIEWS = 'glpi_plugin_finops_costviews';
    public const RECIPIENTS = 'glpi_plugin_finops_costviewrecipients';
    public const SENDINGS = 'glpi_plugin_finops_costviewsendings';

    public static function install(string $keySign, string $charset, string $collation): void
    {
        global $DB;

        $options = "ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation} ROW_FORMAT=DYNAMIC";
        $tables = [
            self::VIEWS => "
                `id` int {$keySign} NOT NULL AUTO_INCREMENT,
                `entities_id` int {$keySign} NOT NULL DEFAULT '0',
                `is_recursive` tinyint NOT NULL DEFAULT '0',
                `name` varchar(255) NOT NULL DEFAULT '',
                `users_id` int {$keySign} NOT NULL DEFAULT '0',
                `groups_id` int {$keySign} NOT NULL DEFAULT '0',
                `group_by` varchar(16) NOT NULL DEFAULT 'provider',
                `period` varchar(16) NOT NULL DEFAULT 'previous_month',
                `provider` varchar(64) NOT NULL DEFAULT '',
                `account` varchar(255) NOT NULL DEFAULT '',
                `service` varchar(255) NOT NULL DEFAULT '',
                `frequency` varchar(16) NOT NULL DEFAULT 'none',
                `date_creation` timestamp NULL DEFAULT NULL,
                `date_mod` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `entities_id` (`entities_id`),
                KEY `users_id` (`users_id`),
                KEY `groups_id` (`groups_id`),
                KEY `frequency` (`frequency`)",
            self::RECIPIENTS => "
                `id` int {$keySign} NOT NULL AUTO_INCREMENT,
                `plugin_finops_costviews_id` int {$keySign} NOT NULL DEFAULT '0',
                `itemtype` varchar(100) NOT NULL DEFAULT '',
                `items_id` int {$keySign} NOT NULL DEFAULT '0',
                PRIMARY KEY (`id`),
                UNIQUE KEY `unicity` (`plugin_finops_costviews_id`, `itemtype`, `items_id`),
                KEY `item` (`itemtype`, `items_id`)",
            self::SENDINGS => "
                `id` int {$keySign} NOT NULL AUTO_INCREMENT,
                `plugin_finops_costviews_id` int {$keySign} NOT NULL DEFAULT '0',
                `users_id` int {$keySign} NOT NULL DEFAULT '0',
                `period_key` varchar(16) NOT NULL DEFAULT '',
                `status` varchar(16) NOT NULL DEFAULT '',
                `date_creation` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `unicity` (`plugin_finops_costviews_id`, `users_id`, `period_key`),
                KEY `users_id` (`users_id`),
                KEY `date_creation` (`date_creation`)",
        ];
        foreach ($tables as $table => $columns) {
            if (!$DB->tableExists($table)) {
                $DB->doQuery("CREATE TABLE `{$table}` ({$columns}) {$options}");
            }
        }

        // Libellés en balises ##lang...## : chaque destinataire les reçoit dans sa langue.
        NotificationSeeder::seed(CostView::class, [
            'name'    => 'FinOps - Cost view report',
            'comment' => 'Sent by the FinOps cost view task to each recipient of a saved view, with the costs this'
                . ' person may read.',
            'subject' => '##costview.action## : ##costview.name## (##costview.from## - ##costview.to##)',
            'content' => "##costview.name##\n\n"
                . "##lang.costview.entity##: ##costview.entity##\n"
                . "##lang.costview.from##: ##costview.from##\n"
                . "##lang.costview.to##: ##costview.to##\n"
                . "##lang.costview.total##: ##costview.total##\n\n"
                . "##lang.costview.grouping##: ##costview.grouping##\n"
                . "##FOREACHrows##- ##row.label##: ##row.amount## ##row.currency##\n##ENDFOREACHrows##\n"
                . "##lang.costview.more##: ##costview.more##\n\n"
                . "##lang.costview.url##: ##costview.url##",
        ], [
            CostViewSender::EVENT => 'FinOps - Cost view report',
        ], [NotificationTargetCostView::TARGET_RECIPIENT]);
    }

    public static function migrate(Migration $migration): void
    {
    }

    public static function uninstall(Migration $migration): void
    {
        NotificationSeeder::remove(CostView::class);
        foreach ([self::SENDINGS, self::RECIPIENTS, self::VIEWS] as $table) {
            $migration->dropTable($table);
        }
    }

    public static function pluginClasses(): array
    {
        return [CostView::class];
    }
}
