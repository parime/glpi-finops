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

use CronTask;
use GlpiPlugin\Finops\BusinessMetric;
use GlpiPlugin\Finops\UnitCostMonitor;
use Migration;
use Notification;

/**
 * Tables des coûts unitaires (issue #167) : métriques métier, leurs valeurs mensuelles et les
 * alertes déjà envoyées. Découvertes par FeatureTablesRegistry.
 */
final class UnitCostTables implements FeatureTables
{
    public const METRICS = 'glpi_plugin_finops_businessmetrics';
    public const VALUES = 'glpi_plugin_finops_metricvalues';
    public const ALERTS = 'glpi_plugin_finops_metricalerts';

    public static function install(string $keySign, string $charset, string $collation): void
    {
        global $DB;

        $options = "ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation} ROW_FORMAT=DYNAMIC";
        $tables = [
            self::METRICS => "
                `id` int {$keySign} NOT NULL AUTO_INCREMENT,
                `entities_id` int {$keySign} NOT NULL DEFAULT '0',
                `is_recursive` tinyint NOT NULL DEFAULT '0',
                `name` varchar(255) NOT NULL DEFAULT '',
                `unit` varchar(64) NOT NULL DEFAULT '',
                `source` varchar(16) NOT NULL DEFAULT 'manual',
                `savedsearches_id` int {$keySign} NOT NULL DEFAULT '0',
                `scope_type` varchar(32) NOT NULL DEFAULT 'entity',
                `scope_value` varchar(255) NOT NULL DEFAULT '',
                `currency` char(3) NOT NULL DEFAULT 'EUR',
                `threshold` decimal(20,4) NOT NULL DEFAULT '0.0000',
                `increase_threshold` int NOT NULL DEFAULT '0',
                `is_active` tinyint NOT NULL DEFAULT '1',
                `comment` text,
                `last_check` timestamp NULL DEFAULT NULL,
                `date_creation` timestamp NULL DEFAULT NULL,
                `date_mod` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `entities_id` (`entities_id`),
                KEY `savedsearches_id` (`savedsearches_id`),
                KEY `is_active` (`is_active`)",
            self::VALUES => "
                `id` int {$keySign} NOT NULL AUTO_INCREMENT,
                `plugin_finops_businessmetrics_id` int {$keySign} NOT NULL DEFAULT '0',
                `month` char(7) NOT NULL DEFAULT '',
                `value` decimal(20,4) NOT NULL DEFAULT '0.0000',
                `origin` varchar(16) NOT NULL DEFAULT 'manual',
                `users_id` int {$keySign} NOT NULL DEFAULT '0',
                `date_creation` timestamp NULL DEFAULT NULL,
                `date_mod` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `unicity` (`plugin_finops_businessmetrics_id`, `month`),
                KEY `users_id` (`users_id`)",
            self::ALERTS => "
                `id` int {$keySign} NOT NULL AUTO_INCREMENT,
                `plugin_finops_businessmetrics_id` int {$keySign} NOT NULL DEFAULT '0',
                `entities_id` int {$keySign} NOT NULL DEFAULT '0',
                `month` char(7) NOT NULL DEFAULT '',
                `level` varchar(16) NOT NULL DEFAULT '',
                `unit_cost` decimal(20,6) NOT NULL DEFAULT '0.000000',
                `cost` decimal(20,4) NOT NULL DEFAULT '0.0000',
                `quantity` decimal(20,4) NOT NULL DEFAULT '0.0000',
                `change_pct` decimal(20,1) DEFAULT NULL,
                `currency` char(3) NOT NULL DEFAULT 'EUR',
                `date_creation` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `unicity` (`plugin_finops_businessmetrics_id`, `month`, `level`),
                KEY `entities_id` (`entities_id`)",
        ];
        foreach ($tables as $table => $columns) {
            if (!$DB->tableExists($table)) {
                $DB->doQuery("CREATE TABLE `{$table}` ({$columns}) {$options}");
            }
        }

        $events = [];
        foreach (UnitCostMonitor::EVENTS as $event) {
            $events[$event] = 'FinOps - ' . UnitCostMonitor::eventName($event);
        }
        NotificationSeeder::seed(BusinessMetric::class, [
            'name'    => 'FinOps - Unit cost alert',
            'comment' => 'Sent by the FinOps unit cost task when the unit cost of the last complete month is above'
                . ' its threshold or has increased too much.',
            'subject' => '##unitcost.action## : ##unitcost.name##',
            'content' => "##unitcost.action##\n\n"
                . "Metric: ##unitcost.name## (##unitcost.entity##), month ##unitcost.month##\n"
                . "Unit cost: ##unitcost.value## ##unitcost.currency## per ##unitcost.unit##\n"
                . "Cost: ##unitcost.cost## ##unitcost.currency##, metric value: ##unitcost.quantity##\n"
                . "Change from the previous month: ##unitcost.change##\n\n"
                . "Open the unit costs: ##unitcost.url##",
        ], $events, [Notification::GLOBAL_ADMINISTRATOR]);
    }

    public static function migrate(Migration $migration): void
    {
    }

    public static function uninstall(Migration $migration): void
    {
        CronTask::unregister('finops');
        NotificationSeeder::remove(BusinessMetric::class);
        foreach ([self::ALERTS, self::VALUES, self::METRICS] as $table) {
            $migration->dropTable($table);
        }
    }

    public static function pluginClasses(): array
    {
        return [BusinessMetric::class];
    }
}
