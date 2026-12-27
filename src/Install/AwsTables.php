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
use GlpiPlugin\Finops\AwsAccount;
use Migration;

/**
 * Comptes AWS lus par l'API Cost Explorer (issue #3, seconde phase). L'identifiant de clé d'accès
 * et la clé secrète sont chiffrés par GLPI (GLPIKey). La tâche planifiée de lecture est créée
 * désactivée : chaque appel à Cost Explorer est facturé par AWS.
 */
final class AwsTables implements FeatureTables
{
    public const ACCOUNTS = 'glpi_plugin_finops_awsaccounts';

    public static function install(string $keySign, string $charset, string $collation): void
    {
        global $DB;

        if (!$DB->tableExists(self::ACCOUNTS)) {
            $DB->doQuery("CREATE TABLE `" . self::ACCOUNTS . "` (
                `id` int {$keySign} NOT NULL AUTO_INCREMENT,
                `entities_id` int {$keySign} NOT NULL DEFAULT '0',
                `name` varchar(255) NOT NULL DEFAULT '',
                `access_key_id` text,
                `secret_access_key` text,
                `months` int NOT NULL DEFAULT '3',
                `max_calls` int NOT NULL DEFAULT '5',
                `is_scheduled` tinyint NOT NULL DEFAULT '0',
                `read_until` date NULL DEFAULT NULL,
                `last_read` timestamp NULL DEFAULT NULL,
                `last_success` timestamp NULL DEFAULT NULL,
                `last_status` varchar(16) NOT NULL DEFAULT '',
                `last_message` varchar(255) NOT NULL DEFAULT '',
                `last_calls` int NOT NULL DEFAULT '0',
                `plugin_finops_costimports_id` int {$keySign} NOT NULL DEFAULT '0',
                `date_creation` timestamp NULL DEFAULT NULL,
                `date_mod` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `entities_id` (`entities_id`),
                KEY `is_scheduled` (`is_scheduled`),
                KEY `plugin_finops_costimports_id` (`plugin_finops_costimports_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation} ROW_FORMAT=DYNAMIC");
        }

        // Tâche planifiée facultative, désactivée : l'administrateur l'active dans Configuration >
        // Actions automatiques, et coche les comptes à lire.
        self::registerCronTasks();
    }

    /**
     * Tâche automatique de la fonctionnalité, enregistrée si absente (une tâche existante garde ses
     * réglages). Appelée aussi quand la désinstallation est refusée faute de sauvegarde : le cœur
     * retire les tâches du plugin avant d'appeler sa désinstallation (Installer::registerCronTasks()).
     */
    public static function registerCronTasks(): void
    {
        CronTask::register(AwsAccount::class, AwsAccount::CRON_NAME, WEEK_TIMESTAMP, [
            'comment' => 'Reads the AWS costs of the accounts marked for the scheduled read (paid calls)',
            'mode'    => CronTask::MODE_INTERNAL,
            'state'   => CronTask::STATE_DISABLE,
        ]);
    }

    public static function migrate(Migration $migration): void
    {
    }

    public static function uninstall(Migration $migration): void
    {
        CronTask::unregister('finops');
        $migration->dropTable(self::ACCOUNTS);
    }

    public static function pluginClasses(): array
    {
        return [AwsAccount::class];
    }
}
