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
use GlpiPlugin\Finops\NotificationTargetTimeCredit;
use GlpiPlugin\Finops\TimeCredit;
use GlpiPlugin\Finops\TimeCreditMonitor;
use Migration;
use Notification;

/**
 * Forfaits de temps (issue #138) : périodes de crédit posées sur un contrat GLPI, tâches marquées
 * « non décomptées », historique des alertes ; tâche automatique quotidienne et notification GLPI.
 * Tarifs d'un forfait par catégorie de tâche, chacun à partir d'une date, et repères des coûts de ticket
 * écrits par le plugin (issue #156).
 * Le temps consommé n'est jamais recopié : il est lu à chaque fois dans la durée des tâches des
 * tickets liés au contrat (glpi_tickettasks, glpi_tickets_contracts).
 */
final class TimeCreditTables implements FeatureTables
{
    public const CREDITS = 'glpi_plugin_finops_timecredits';
    public const EXCLUSIONS = 'glpi_plugin_finops_timecreditexclusions';
    public const ALERTS = 'glpi_plugin_finops_timecreditalerts';
    public const RATES = 'glpi_plugin_finops_timecreditrates';
    public const COSTS = 'glpi_plugin_finops_timecreditcosts';

    public static function install(string $keySign, string $charset, string $collation): void
    {
        global $DB;

        $options = "ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation} ROW_FORMAT=DYNAMIC";
        $tables = [
            self::CREDITS => "
                `id` int {$keySign} NOT NULL AUTO_INCREMENT,
                `entities_id` int {$keySign} NOT NULL DEFAULT '0',
                `is_recursive` tinyint NOT NULL DEFAULT '0',
                `contracts_id` int {$keySign} NOT NULL DEFAULT '0',
                `name` varchar(255) NOT NULL DEFAULT '',
                `begin_date` date DEFAULT NULL,
                `end_date` date DEFAULT NULL,
                `unit` varchar(8) NOT NULL DEFAULT 'hour',
                `quantity` decimal(12,2) NOT NULL DEFAULT '0.00',
                `hours_per_day` decimal(5,2) NOT NULL DEFAULT '8.00',
                `rounding` int NOT NULL DEFAULT '0',
                `carry_over` tinyint NOT NULL DEFAULT '0',
                `hourly_rate` decimal(20,4) NOT NULL DEFAULT '0.0000',
                `currency` char(3) NOT NULL DEFAULT 'EUR',
                `warning_threshold` int NOT NULL DEFAULT '80',
                `critical_threshold` int NOT NULL DEFAULT '100',
                `notify` tinyint NOT NULL DEFAULT '1',
                `users_id` int {$keySign} NOT NULL DEFAULT '0',
                `is_active` tinyint NOT NULL DEFAULT '1',
                `comment` text,
                `last_status` varchar(16) NOT NULL DEFAULT '',
                `last_check` timestamp NULL DEFAULT NULL,
                `date_creation` timestamp NULL DEFAULT NULL,
                `date_mod` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `entities_id` (`entities_id`),
                KEY `contracts_id` (`contracts_id`),
                KEY `users_id` (`users_id`),
                KEY `period` (`begin_date`, `end_date`),
                KEY `is_active` (`is_active`)",
            // Tâche de ticket marquée « non décomptée » (geste commercial, garantie) : la tâche reste
            // dans GLPI, seul le décompte des forfaits l'ignore.
            self::EXCLUSIONS => "
                `id` int {$keySign} NOT NULL AUTO_INCREMENT,
                `tickettasks_id` int {$keySign} NOT NULL DEFAULT '0',
                `tickets_id` int {$keySign} NOT NULL DEFAULT '0',
                `users_id` int {$keySign} NOT NULL DEFAULT '0',
                `reason` varchar(255) NOT NULL DEFAULT '',
                `date_creation` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `tickettasks_id` (`tickettasks_id`),
                KEY `tickets_id` (`tickets_id`)",
            self::ALERTS => "
                `id` int {$keySign} NOT NULL AUTO_INCREMENT,
                `plugin_finops_timecredits_id` int {$keySign} NOT NULL DEFAULT '0',
                `entities_id` int {$keySign} NOT NULL DEFAULT '0',
                `level` varchar(16) NOT NULL DEFAULT '',
                `available` decimal(12,2) NOT NULL DEFAULT '0.00',
                `consumed` decimal(12,2) NOT NULL DEFAULT '0.00',
                `ratio` int NOT NULL DEFAULT '0',
                `date_creation` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `unicity` (`plugin_finops_timecredits_id`, `level`),
                KEY `entities_id` (`entities_id`)",
            // Catégorie 0 : toutes les catégories sans tarif propre.
            self::RATES => "
                `id` int {$keySign} NOT NULL AUTO_INCREMENT,
                `plugin_finops_timecredits_id` int {$keySign} NOT NULL DEFAULT '0',
                `taskcategories_id` int {$keySign} NOT NULL DEFAULT '0',
                `begin_date` date DEFAULT NULL,
                `hourly_rate` decimal(20,4) NOT NULL DEFAULT '0.0000',
                `date_mod` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `unicity` (`plugin_finops_timecredits_id`, `taskcategories_id`, `begin_date`),
                KEY `taskcategories_id` (`taskcategories_id`)",
            // Coûts de ticket de GLPI écrits par le plugin (TimeCreditCosts), avec l'empreinte de leur
            // contenu : un coût changé à la main depuis ne la porte plus et n'est plus touché.
            self::COSTS => "
                `id` int {$keySign} NOT NULL AUTO_INCREMENT,
                `ticketcosts_id` int {$keySign} NOT NULL DEFAULT '0',
                `tickets_id` int {$keySign} NOT NULL DEFAULT '0',
                `plugin_finops_timecredits_id` int {$keySign} NOT NULL DEFAULT '0',
                `contracts_id` int {$keySign} NOT NULL DEFAULT '0',
                `month` char(7) NOT NULL DEFAULT '',
                `hourly_rate` decimal(20,4) NOT NULL DEFAULT '0.0000',
                `fingerprint` char(64) NOT NULL DEFAULT '',
                `date_mod` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `ticketcosts_id` (`ticketcosts_id`),
                UNIQUE KEY `unicity` (`tickets_id`, `plugin_finops_timecredits_id`, `month`, `hourly_rate`),
                KEY `plugin_finops_timecredits_id` (`plugin_finops_timecredits_id`),
                KEY `contracts_id` (`contracts_id`)",
        ];
        foreach ($tables as $table => $columns) {
            if (!$DB->tableExists($table)) {
                $DB->doQuery("CREATE TABLE `{$table}` ({$columns}) {$options}");
            }
        }

        // Tâche automatique : déclarée dans CronTasks, enregistrée par hook.php après l'installation.
        $events = [];
        foreach (TimeCreditMonitor::EVENTS as $event) {
            $events[$event] = 'FinOps - ' . TimeCreditMonitor::eventName($event);
        }
        NotificationSeeder::seed(TimeCredit::class, [
            'name'    => 'FinOps - Time credit alert',
            'comment' => 'Sent by the FinOps time credit task when a time credit reaches its warning threshold'
                . ' or is used up, for the credits whose notification is turned on.',
            'subject' => '##timecredit.action## : ##timecredit.name##',
            'content' => "##timecredit.action##\n\n"
                . "Time credit: ##timecredit.name## (##timecredit.begin## - ##timecredit.end##)\n"
                . "Contract: ##timecredit.contract##\n"
                . "Entity: ##timecredit.entity##\n"
                . "Available: ##timecredit.available## ##timecredit.unit##\n"
                . "Consumed: ##timecredit.consumed## ##timecredit.unit## (##timecredit.ratio## %)\n"
                . "Remaining: ##timecredit.remaining## ##timecredit.unit##\n\n"
                . "Open the time credit: ##timecredit.url##",
        ], $events, [Notification::GLOBAL_ADMINISTRATOR, NotificationTargetTimeCredit::TARGET_MANAGER]);
    }

    public static function migrate(Migration $migration): void
    {
    }

    public static function uninstall(Migration $migration): void
    {
        CronTask::unregister('finops');
        NotificationSeeder::remove(TimeCredit::class);
        foreach ([self::COSTS, self::RATES, self::ALERTS, self::EXCLUSIONS, self::CREDITS] as $table) {
            $migration->dropTable($table);
        }
    }

    public static function pluginClasses(): array
    {
        return [TimeCredit::class];
    }
}
