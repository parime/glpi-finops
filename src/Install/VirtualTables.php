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

use GlpiPlugin\Finops\VirtPlatform;
use Migration;

/**
 * Plateformes de virtualisation sur site (issue #10 : Proxmox VE, Hyper-V, VMware vSphere), prix propres à
 * un hôte ou à un cluster, dernier inventaire des machines et jours lus. L'identifiant et le secret sont
 * chiffrés par GLPI (GLPIKey). Un prix NULL est un prix absent, jamais un prix nul.
 */
final class VirtualTables implements FeatureTables
{
    public const PLATFORMS = 'glpi_plugin_finops_virtplatforms';
    public const PRICES = 'glpi_plugin_finops_virtprices';
    public const VMS = 'glpi_plugin_finops_virtvms';
    public const DAYS = 'glpi_plugin_finops_virtdays';

    /** Clé étrangère vers PLATFORMS. */
    public const FOREIGN_KEY = 'plugin_finops_virtplatforms_id';

    public static function install(string $keySign, string $charset, string $collation): void
    {
        global $DB;

        $options = "ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation} ROW_FORMAT=DYNAMIC";
        $prices = "`price_vcpu` decimal(20,6) DEFAULT NULL,
                `price_ram_gb` decimal(20,6) DEFAULT NULL,
                `price_disk_gb` decimal(20,6) DEFAULT NULL,";
        if (!$DB->tableExists(self::PLATFORMS)) {
            $DB->doQuery("CREATE TABLE `" . self::PLATFORMS . "` (
                `id` int {$keySign} NOT NULL AUTO_INCREMENT,
                `entities_id` int {$keySign} NOT NULL DEFAULT '0',
                `kind` varchar(16) NOT NULL DEFAULT '',
                `name` varchar(255) NOT NULL DEFAULT '',
                `url` varchar(255) NOT NULL DEFAULT '',
                `login` text,
                `secret` text,
                `allow_self_signed` tinyint NOT NULL DEFAULT '0',
                `is_scheduled` tinyint NOT NULL DEFAULT '0',
                {$prices}
                `currency` char(3) NOT NULL DEFAULT 'EUR',
                `last_read` timestamp NULL DEFAULT NULL,
                `last_success` timestamp NULL DEFAULT NULL,
                `last_status` varchar(16) NOT NULL DEFAULT '',
                `last_message` varchar(255) NOT NULL DEFAULT '',
                `date_creation` timestamp NULL DEFAULT NULL,
                `date_mod` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `entities_id` (`entities_id`)
            ) {$options}");
        }
        if (!$DB->tableExists(self::PRICES)) {
            $DB->doQuery("CREATE TABLE `" . self::PRICES . "` (
                `id` int {$keySign} NOT NULL AUTO_INCREMENT,
                `plugin_finops_virtplatforms_id` int {$keySign} NOT NULL DEFAULT '0',
                `scope` varchar(16) NOT NULL DEFAULT '',
                `name` varchar(255) NOT NULL DEFAULT '',
                {$prices}
                PRIMARY KEY (`id`),
                UNIQUE KEY `unicity` (`plugin_finops_virtplatforms_id`, `scope`, `name`)
            ) {$options}");
        }
        if (!$DB->tableExists(self::VMS)) {
            $DB->doQuery("CREATE TABLE `" . self::VMS . "` (
                `id` int {$keySign} NOT NULL AUTO_INCREMENT,
                `plugin_finops_virtplatforms_id` int {$keySign} NOT NULL DEFAULT '0',
                `entities_id` int {$keySign} NOT NULL DEFAULT '0',
                `ref` varchar(128) NOT NULL DEFAULT '',
                `uuid` varchar(64) NOT NULL DEFAULT '',
                `resource` varchar(255) NOT NULL DEFAULT '',
                `name` varchar(255) NOT NULL DEFAULT '',
                `type` varchar(16) NOT NULL DEFAULT '',
                `power` varchar(16) NOT NULL DEFAULT '',
                `host` varchar(255) NOT NULL DEFAULT '',
                `cluster` varchar(255) NOT NULL DEFAULT '',
                `vcpu` int NOT NULL DEFAULT '0',
                `memory_mb` bigint NOT NULL DEFAULT '0',
                `disk_mb` bigint NOT NULL DEFAULT '0',
                `unknown_disks` int NOT NULL DEFAULT '0',
                `is_readable` tinyint NOT NULL DEFAULT '1',
                `monthly_cost` decimal(20,6) DEFAULT NULL,
                `usage_date` date DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `unicity` (`plugin_finops_virtplatforms_id`, `ref`),
                KEY `entities_id` (`entities_id`),
                KEY `name` (`name`)
            ) {$options}");
        }
        if (!$DB->tableExists(self::DAYS)) {
            $DB->doQuery("CREATE TABLE `" . self::DAYS . "` (
                `id` int {$keySign} NOT NULL AUTO_INCREMENT,
                `plugin_finops_virtplatforms_id` int {$keySign} NOT NULL DEFAULT '0',
                `plugin_finops_costimports_id` int {$keySign} NOT NULL DEFAULT '0',
                `host` varchar(255) NOT NULL DEFAULT '',
                `usage_date` date NOT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `unicity` (`plugin_finops_virtplatforms_id`, `host`, `usage_date`),
                KEY `plugin_finops_costimports_id` (`plugin_finops_costimports_id`)
            ) {$options}");
        }
    }

    public static function migrate(Migration $migration): void
    {
    }

    public static function uninstall(Migration $migration): void
    {
        foreach ([self::DAYS, self::VMS, self::PRICES, self::PLATFORMS] as $table) {
            $migration->dropTable($table);
        }
    }

    public static function pluginClasses(): array
    {
        return [VirtPlatform::class];
    }
}
