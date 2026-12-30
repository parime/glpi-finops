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
 * Taux de change mensuels (issue #25), saisis ou importés par une personne, communs à toutes les entités.
 * rate : nombre d'unités de reference_currency pour une unité de currency. Les taux d'une ancienne devise
 * de référence sont gardés.
 */
final class ExchangeRateTables implements FeatureTables
{
    public const RATES = 'glpi_plugin_finops_exchangerates';

    public static function install(string $keySign, string $charset, string $collation): void
    {
        global $DB;

        if ($DB->tableExists(self::RATES)) {
            return;
        }
        $DB->doQuery('CREATE TABLE `' . self::RATES . "` (
            `id` int {$keySign} NOT NULL AUTO_INCREMENT,
            `usage_month` char(7) NOT NULL DEFAULT '',
            `currency` char(3) NOT NULL DEFAULT '',
            `reference_currency` char(3) NOT NULL DEFAULT '',
            `rate` decimal(20,10) NOT NULL DEFAULT '0.0000000000',
            `users_id` int {$keySign} NOT NULL DEFAULT '0',
            `date_creation` timestamp NULL DEFAULT NULL,
            `date_mod` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `unicity` (`usage_month`, `currency`, `reference_currency`),
            KEY `users_id` (`users_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation} ROW_FORMAT=DYNAMIC");
    }

    public static function migrate(Migration $migration): void
    {
        // Table nouvelle : rien à migrer.
    }

    public static function uninstall(Migration $migration): void
    {
        $migration->dropTable(self::RATES);
    }

    public static function pluginClasses(): array
    {
        return [];
    }
}
