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

use Migration;

/**
 * Lien entre un fournisseur de coûts importés (« aws »...) et les fournisseurs de GLPI (issue #14),
 * choisi par un utilisateur. L'entité du lien est celle du fournisseur de GLPI, lue sur sa fiche.
 */
final class ProviderSupplierTables implements FeatureTables
{
    public const LINKS = 'glpi_plugin_finops_providersuppliers';

    public static function install(string $keySign, string $charset, string $collation): void
    {
        global $DB;

        if (!$DB->tableExists(self::LINKS)) {
            $DB->doQuery('CREATE TABLE `' . self::LINKS . "` (
                `id` int {$keySign} NOT NULL AUTO_INCREMENT,
                `provider` varchar(64) NOT NULL DEFAULT '',
                `suppliers_id` int {$keySign} NOT NULL DEFAULT '0',
                `users_id` int {$keySign} NOT NULL DEFAULT '0',
                `date_creation` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `unicity` (`provider`, `suppliers_id`),
                KEY `suppliers_id` (`suppliers_id`),
                KEY `users_id` (`users_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation} ROW_FORMAT=DYNAMIC");
        }
    }

    public static function migrate(Migration $migration): void
    {
        // Table nouvelle : rien à migrer.
    }

    public static function uninstall(Migration $migration): void
    {
        $migration->dropTable(self::LINKS);
    }

    public static function pluginClasses(): array
    {
        return [];
    }
}
