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

use GlpiPlugin\Finops\ProviderRecommendation;
use Migration;

/**
 * Recommandations d'économies des fournisseurs (issue #132) : une ligne par recommandation d'Azure
 * Advisor, d'AWS Cost Optimization Hub ou de Google Cloud Recommender (issue #263), avec son suivi dans GLPI (statut, motif, ticket proposé).
 * Les comptes AWS, abonnements Azure et connexions Google Cloud reçoivent la case « lire les recommandations » et l'état de
 * la dernière lecture (colonnes ajoutées par migrate(), après la création de leurs tables : les
 * fichiers *Tables.php sont traités dans l'ordre alphabétique).
 */
final class RecommendationTables implements FeatureTables
{
    public const RECOMMENDATIONS = 'glpi_plugin_finops_providerrecommendations';

    /** Colonnes ajoutées aux tables des comptes AWS, abonnements Azure et connexions Google Cloud. */
    public const SOURCE_COLUMNS = [
        'read_recommendations' => ['bool', ['value' => 0]],
        'reco_last_read'       => ['timestamp', []],
        'reco_status'          => ['string', ['value' => '']],
        'reco_message'         => ['string', ['value' => '']],
        'reco_count'           => ['integer', ['value' => 0]],
    ];

    public static function install(string $keySign, string $charset, string $collation): void
    {
        global $DB;

        if (!$DB->tableExists(self::RECOMMENDATIONS)) {
            $DB->doQuery("CREATE TABLE `" . self::RECOMMENDATIONS . "` (
                `id` int {$keySign} NOT NULL AUTO_INCREMENT,
                `entities_id` int {$keySign} NOT NULL DEFAULT '0',
                `source` varchar(32) NOT NULL DEFAULT '',
                `source_id` int {$keySign} NOT NULL DEFAULT '0',
                `external_key` char(64) NOT NULL DEFAULT '',
                `external_id` text,
                `provider` varchar(64) NOT NULL DEFAULT '',
                `account` varchar(64) NOT NULL DEFAULT '',
                `region` varchar(64) NOT NULL DEFAULT '',
                `resource` varchar(255) NOT NULL DEFAULT '',
                `resource_type` varchar(128) NOT NULL DEFAULT '',
                `action` varchar(128) NOT NULL DEFAULT '',
                `summary` text,
                `target` text,
                `effort` varchar(32) NOT NULL DEFAULT '',
                `monthly_savings` decimal(20,4) DEFAULT NULL,
                `currency` varchar(3) NOT NULL DEFAULT '',
                `provider_status` varchar(32) NOT NULL DEFAULT '',
                `refreshed` timestamp NULL DEFAULT NULL,
                `is_active` tinyint NOT NULL DEFAULT '1',
                `first_seen` timestamp NULL DEFAULT NULL,
                `last_seen` timestamp NULL DEFAULT NULL,
                `plugin_finops_resources_id` int {$keySign} NOT NULL DEFAULT '0',
                `status` varchar(16) NOT NULL DEFAULT 'review',
                `status_reason` text,
                `users_id` int {$keySign} NOT NULL DEFAULT '0',
                `status_date` timestamp NULL DEFAULT NULL,
                `tickets_id` int {$keySign} NOT NULL DEFAULT '0',
                `date_creation` timestamp NULL DEFAULT NULL,
                `date_mod` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `unicity` (`source`, `source_id`, `external_key`),
                KEY `entities_id` (`entities_id`),
                KEY `status` (`status`),
                KEY `is_active` (`is_active`),
                KEY `plugin_finops_resources_id` (`plugin_finops_resources_id`),
                KEY `users_id` (`users_id`),
                KEY `tickets_id` (`tickets_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation} ROW_FORMAT=DYNAMIC");
        }
    }

    public static function migrate(Migration $migration): void
    {
        global $DB;

        foreach ([AwsTables::ACCOUNTS, AzureTables::SUBSCRIPTIONS, GcpTables::ACCOUNTS] as $table) {
            if (!$DB->tableExists($table)) {
                continue;
            }
            $added = false;
            foreach (self::SOURCE_COLUMNS as $column => [$type, $options]) {
                if (!$DB->fieldExists($table, $column)) {
                    $migration->addField($table, $column, $type, $options);
                    $added = true;
                }
            }
            if ($added) {
                $migration->migrationOneTable($table);
            }
        }
    }

    public static function uninstall(Migration $migration): void
    {
        $migration->dropTable(self::RECOMMENDATIONS);
    }

    public static function pluginClasses(): array
    {
        return [ProviderRecommendation::class];
    }
}
