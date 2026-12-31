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
use GlpiPlugin\Finops\BudgetAlert;
use GlpiPlugin\Finops\BudgetMonitor;
use GlpiPlugin\Finops\BudgetTicket;
use GlpiPlugin\Finops\CostBudget;
use GlpiPlugin\Finops\NotificationTargetCostBudget;
use Migration;
use Notification;
use NotificationTemplateTranslation;

/**
 * Budgets et alertes de surcoût (issue #9) : budgets par période et par portée, historique des
 * alertes envoyées, tâche automatique de surveillance et notification GLPI (modèle réglable dans
 * Configuration > Notifications). Découverte par FeatureTablesRegistry.
 */
final class BudgetTables implements FeatureTables
{
    public const BUDGETS = 'glpi_plugin_finops_costbudgets';
    public const ALERTS = 'glpi_plugin_finops_budgetalerts';
    public const TICKETS = 'glpi_plugin_finops_budgettickets';

    private const TARGETS = [Notification::GLOBAL_ADMINISTRATOR, NotificationTargetCostBudget::TARGET_OWNER];

    /** Texte du modèle de notification, autour de la ligne du montant engagé (issue #140). */
    private const CONTENT_BEFORE = "##budget.action##\n\n"
        . "Budget: ##budget.name## (##budget.scope##, ##budget.periodlabel## ##budget.period##)\n"
        . "Entity: ##budget.entity##\n"
        . "Amount: ##budget.amount## ##budget.currency##\n"
        . "Consumed: ##budget.consumed## ##budget.currency## (##budget.ratio## %)\n";
    private const CONTENT_COMMITTED = "Ordered, not invoiced yet: ##budget.committed## ##budget.currency##\n";
    private const CONTENT_AFTER = "Projection at the end of the period: ##budget.projected## ##budget.currency##\n\n"
        . "Open the budgets: ##budget.url##";

    public static function install(string $keySign, string $charset, string $collation): void
    {
        global $DB;

        $options = "ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation} ROW_FORMAT=DYNAMIC";
        $tables = [
            self::BUDGETS => "
                `id` int {$keySign} NOT NULL AUTO_INCREMENT,
                `entities_id` int {$keySign} NOT NULL DEFAULT '0',
                `is_recursive` tinyint NOT NULL DEFAULT '0',
                `name` varchar(255) NOT NULL DEFAULT '',
                `scope_type` varchar(32) NOT NULL DEFAULT 'entity',
                `scope_value` varchar(255) NOT NULL DEFAULT '',
                `period` varchar(16) NOT NULL DEFAULT 'month',
                `amount` decimal(20,4) NOT NULL DEFAULT '0.0000',
                `currency` char(3) NOT NULL DEFAULT 'EUR',
                `warning_threshold` int NOT NULL DEFAULT '80',
                `critical_threshold` int NOT NULL DEFAULT '100',
                `alert_projection` tinyint NOT NULL DEFAULT '1',
                `budgets_id` int {$keySign} NOT NULL DEFAULT '0',
                `users_id` int {$keySign} NOT NULL DEFAULT '0',
                `is_active` tinyint NOT NULL DEFAULT '1',
                `comment` text,
                `last_status` varchar(16) NOT NULL DEFAULT '',
                `last_check` timestamp NULL DEFAULT NULL,
                `date_creation` timestamp NULL DEFAULT NULL,
                `date_mod` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `entities_id` (`entities_id`),
                KEY `budgets_id` (`budgets_id`),
                KEY `users_id` (`users_id`),
                KEY `is_active` (`is_active`)",
            self::ALERTS => "
                `id` int {$keySign} NOT NULL AUTO_INCREMENT,
                `plugin_finops_costbudgets_id` int {$keySign} NOT NULL DEFAULT '0',
                `entities_id` int {$keySign} NOT NULL DEFAULT '0',
                `period_key` varchar(10) NOT NULL DEFAULT '',
                `level` varchar(16) NOT NULL DEFAULT '',
                `amount` decimal(20,4) NOT NULL DEFAULT '0.0000',
                `consumed` decimal(20,4) NOT NULL DEFAULT '0.0000',
                `projected` decimal(20,4) NOT NULL DEFAULT '0.0000',
                `ratio` int NOT NULL DEFAULT '0',
                `currency` char(3) NOT NULL DEFAULT 'EUR',
                `date_creation` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `unicity` (`plugin_finops_costbudgets_id`, `period_key`, `level`),
                KEY `entities_id` (`entities_id`),
                KEY `date_creation` (`date_creation`)",
            // Tickets proposés pour un budget et créés par l'utilisateur (lien budget - ticket).
            self::TICKETS => "
                `id` int {$keySign} NOT NULL AUTO_INCREMENT,
                `plugin_finops_costbudgets_id` int {$keySign} NOT NULL DEFAULT '0',
                `plugin_finops_budgetalerts_id` int {$keySign} NOT NULL DEFAULT '0',
                `tickets_id` int {$keySign} NOT NULL DEFAULT '0',
                `entities_id` int {$keySign} NOT NULL DEFAULT '0',
                `period_key` varchar(10) NOT NULL DEFAULT '',
                `level` varchar(16) NOT NULL DEFAULT '',
                `users_id` int {$keySign} NOT NULL DEFAULT '0',
                `date_creation` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `unicity` (`plugin_finops_costbudgets_id`, `tickets_id`),
                KEY `tickets_id` (`tickets_id`),
                KEY `entities_id` (`entities_id`)",
        ];
        foreach ($tables as $table => $columns) {
            if (!$DB->tableExists($table)) {
                $DB->doQuery("CREATE TABLE `{$table}` ({$columns}) {$options}");
            }
        }

        // Notification GLPI créée une seule fois : l'administrateur règle ensuite le modèle et les
        // destinataires dans Configuration > Notifications. Tâche automatique quotidienne : déclarée
        // dans CronTasks, enregistrée par hook.php après l'installation.
        self::seedNotification();
    }

    /**
     * Modèle de notification et notification « Budget FinOps », pour chaque événement (seuil
     * d'alerte atteint, budget dépassé par le réalisé ou par les commandes, projection au-dessus du
     * budget). Destinataires par défaut : l'administrateur de GLPI et le responsable du budget. Rien n'est
     * recréé si la notification existe déjà (modifiée ou non par l'administrateur).
     */
    private static function seedNotification(): void
    {
        $events = [];
        foreach (BudgetMonitor::EVENTS as $event) {
            $events[$event] = 'FinOps - ' . BudgetMonitor::eventName($event);
        }
        NotificationSeeder::seed(CostBudget::class, [
            'name'    => 'FinOps - Budget alert',
            'comment' => 'Sent by the FinOps budget monitoring task when a budget reaches its warning threshold,'
                . ' is exceeded, or when the projection at the end of the period is above the budget.',
            'subject' => '##budget.action## : ##budget.name##',
            'content' => self::CONTENT_BEFORE . self::CONTENT_COMMITTED . self::CONTENT_AFTER,
        ], $events, self::TARGETS);
    }

    /**
     * Mise à jour depuis une version sans commandes (issue #140) : ajoute la notification du dépassement par les
     * commandes, et le montant engagé au modèle si l'administrateur ne l'a pas modifié.
     */
    public static function addCommittedAlert(): void
    {
        global $DB;

        $event = BudgetMonitor::EVENT_COMMITTED;
        NotificationSeeder::addEvent(
            CostBudget::class,
            $event,
            'FinOps - ' . BudgetMonitor::eventName($event),
            self::TARGETS
        );
        $DB->update(
            NotificationTemplateTranslation::getTable(),
            ['content_text' => self::CONTENT_BEFORE . self::CONTENT_COMMITTED . self::CONTENT_AFTER],
            ['content_text' => self::CONTENT_BEFORE . self::CONTENT_AFTER]
        );
    }

    public static function migrate(Migration $migration): void
    {
    }

    public static function uninstall(Migration $migration): void
    {
        CronTask::unregister('finops');
        // Notifications, modèles, cibles et traductions du plugin.
        NotificationSeeder::remove(CostBudget::class);
        foreach ([self::TICKETS, self::ALERTS, self::BUDGETS] as $table) {
            $migration->dropTable($table);
        }
    }

    public static function pluginClasses(): array
    {
        return [CostBudget::class, BudgetAlert::class, BudgetTicket::class];
    }
}
