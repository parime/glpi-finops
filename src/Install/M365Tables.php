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

use GlpiPlugin\Finops\M365License;
use GlpiPlugin\Finops\M365Tenant;
use Migration;

/**
 * Licences Microsoft 365 (issue #172) : locataires (secret client chiffré par GLPI) et, par produit,
 * les nombres d'unités lus dans Microsoft Graph et le prix donné dans GLPI. Aucune personne n'est
 * enregistrée : disabled_consumed est un nombre de comptes, NULL tant qu'il n'est pas vérifié.
 */
final class M365Tables implements FeatureTables
{
    public const TENANTS = 'glpi_plugin_finops_m365tenants';
    public const LICENSES = 'glpi_plugin_finops_m365licenses';

    public static function install(string $keySign, string $charset, string $collation): void
    {
        global $DB;

        $options = "ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation} ROW_FORMAT=DYNAMIC";
        $tables = [
            self::TENANTS => "
                `id` int {$keySign} NOT NULL AUTO_INCREMENT,
                `entities_id` int {$keySign} NOT NULL DEFAULT '0',
                `name` varchar(255) NOT NULL DEFAULT '',
                `tenant_id` varchar(255) NOT NULL DEFAULT '',
                `client_id` varchar(36) NOT NULL DEFAULT '',
                `client_secret` text,
                `read_disabled` tinyint NOT NULL DEFAULT '0',
                `is_scheduled` tinyint NOT NULL DEFAULT '0',
                `last_read` timestamp NULL DEFAULT NULL,
                `last_success` timestamp NULL DEFAULT NULL,
                `last_status` varchar(16) NOT NULL DEFAULT '',
                `last_message` varchar(255) NOT NULL DEFAULT '',
                `disabled_status` varchar(16) NOT NULL DEFAULT '',
                `disabled_message` varchar(255) NOT NULL DEFAULT '',
                `date_creation` timestamp NULL DEFAULT NULL,
                `date_mod` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `entities_id` (`entities_id`),
                KEY `is_scheduled` (`is_scheduled`)",
            self::LICENSES => "
                `id` int {$keySign} NOT NULL AUTO_INCREMENT,
                `plugin_finops_m365tenants_id` int {$keySign} NOT NULL DEFAULT '0',
                `entities_id` int {$keySign} NOT NULL DEFAULT '0',
                `sku_id` varchar(36) NOT NULL DEFAULT '',
                `sku_part_number` varchar(255) NOT NULL DEFAULT '',
                `applies_to` varchar(32) NOT NULL DEFAULT '',
                `capability_status` varchar(32) NOT NULL DEFAULT '',
                `enabled` int DEFAULT NULL,
                `warning` int DEFAULT NULL,
                `suspended` int DEFAULT NULL,
                `locked_out` int DEFAULT NULL,
                `consumed` int DEFAULT NULL,
                `disabled_consumed` int DEFAULT NULL,
                `price_mode` varchar(16) NOT NULL DEFAULT 'manual',
                `unit_price` decimal(20,4) DEFAULT NULL,
                `price_period` varchar(8) NOT NULL DEFAULT 'month',
                `currency` char(3) NOT NULL DEFAULT 'EUR',
                `contracts_id` int {$keySign} NOT NULL DEFAULT '0',
                `is_active` tinyint NOT NULL DEFAULT '1',
                `last_seen` timestamp NULL DEFAULT NULL,
                `date_creation` timestamp NULL DEFAULT NULL,
                `date_mod` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `unicity` (`plugin_finops_m365tenants_id`, `sku_id`),
                KEY `entities_id` (`entities_id`),
                KEY `contracts_id` (`contracts_id`),
                KEY `is_active` (`is_active`)",
        ];
        foreach ($tables as $table => $columns) {
            if (!$DB->tableExists($table)) {
                $DB->doQuery("CREATE TABLE `{$table}` ({$columns}) {$options}");
            }
        }
    }

    public static function migrate(Migration $migration): void
    {
        // Tables nouvelles : rien à migrer.
    }

    public static function uninstall(Migration $migration): void
    {
        $migration->dropTable(self::LICENSES);
        $migration->dropTable(self::TENANTS);
    }

    public static function pluginClasses(): array
    {
        return [M365Tenant::class, M365License::class];
    }
}
