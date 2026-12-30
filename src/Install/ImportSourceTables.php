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
use GlpiPlugin\Finops\ImportSource;
use Migration;

/**
 * Import planifié depuis un dossier ou un stockage objet (issue #24) : sources réglées par un administrateur
 * (secrets chiffrés par GLPIKey) et fichiers déjà lus, avec leur empreinte SHA-256 et leur résultat.
 */
final class ImportSourceTables implements FeatureTables
{
    public const SOURCES = 'glpi_plugin_finops_importsources';
    public const FILES = 'glpi_plugin_finops_importfiles';

    public static function install(string $keySign, string $charset, string $collation): void
    {
        global $DB;

        $options = "ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation} ROW_FORMAT=DYNAMIC";
        if (!$DB->tableExists(self::SOURCES)) {
            $DB->doQuery("CREATE TABLE `" . self::SOURCES . "` (
                `id` int {$keySign} NOT NULL AUTO_INCREMENT,
                `entities_id` int {$keySign} NOT NULL DEFAULT '0',
                `name` varchar(255) NOT NULL DEFAULT '',
                `kind` varchar(16) NOT NULL DEFAULT '',
                `folder` varchar(1024) NOT NULL DEFAULT '',
                `url` varchar(255) NOT NULL DEFAULT '',
                `allow_self_signed` tinyint NOT NULL DEFAULT '0',
                `region` varchar(64) NOT NULL DEFAULT '',
                `account` varchar(64) NOT NULL DEFAULT '',
                `bucket` varchar(255) NOT NULL DEFAULT '',
                `prefix` varchar(1024) NOT NULL DEFAULT '',
                `access_key_id` text,
                `secret_access_key` text,
                `tenant_id` varchar(255) NOT NULL DEFAULT '',
                `client_id` varchar(64) NOT NULL DEFAULT '',
                `client_secret` text,
                `is_scheduled` tinyint NOT NULL DEFAULT '0',
                `last_read` timestamp NULL DEFAULT NULL,
                `last_success` timestamp NULL DEFAULT NULL,
                `last_status` varchar(16) NOT NULL DEFAULT '',
                `last_message` varchar(255) NOT NULL DEFAULT '',
                `last_files` int NOT NULL DEFAULT '0',
                `last_lines` int NOT NULL DEFAULT '0',
                `last_waiting` int NOT NULL DEFAULT '0',
                `last_remaining` int NOT NULL DEFAULT '0',
                `date_creation` timestamp NULL DEFAULT NULL,
                `date_mod` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `entities_id` (`entities_id`),
                KEY `is_scheduled` (`is_scheduled`)
            ) {$options}");
        }
        if (!$DB->tableExists(self::FILES)) {
            // path_hash : emplacement et chemin du fichier ; version : ETag, ou taille et dates.
            $DB->doQuery("CREATE TABLE `" . self::FILES . "` (
                `id` int {$keySign} NOT NULL AUTO_INCREMENT,
                `plugin_finops_importsources_id` int {$keySign} NOT NULL DEFAULT '0',
                `name` varchar(255) NOT NULL DEFAULT '',
                `path_hash` char(64) NOT NULL DEFAULT '',
                `version` varchar(255) NOT NULL DEFAULT '',
                `sha256` char(64) NOT NULL DEFAULT '',
                `status` varchar(16) NOT NULL DEFAULT '',
                `reason` varchar(32) NOT NULL DEFAULT '',
                `detail` varchar(255) NOT NULL DEFAULT '',
                `lines_created` int NOT NULL DEFAULT '0',
                `lines_known` int NOT NULL DEFAULT '0',
                `lines_rejected` int NOT NULL DEFAULT '0',
                `lines_frozen` int NOT NULL DEFAULT '0',
                `plugin_finops_costimports_id` int {$keySign} NOT NULL DEFAULT '0',
                `date_creation` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `unicity` (`plugin_finops_importsources_id`,`path_hash`,`sha256`),
                KEY `sha256` (`sha256`),
                KEY `status` (`status`),
                KEY `plugin_finops_costimports_id` (`plugin_finops_costimports_id`)
            ) {$options}");
        }
        // Tâche automatique : déclarée dans CronTasks, enregistrée par hook.php après l'installation.
    }

    public static function migrate(Migration $migration): void
    {
    }

    public static function uninstall(Migration $migration): void
    {
        CronTask::unregister('finops');
        $migration->dropTable(self::FILES);
        $migration->dropTable(self::SOURCES);
    }

    public static function pluginClasses(): array
    {
        return [ImportSource::class];
    }
}
