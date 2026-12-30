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

namespace GlpiPlugin\Finops\Tests\Integration;

use GlpiPlugin\Finops\BudgetMonitor;
use GlpiPlugin\Finops\Config;
use GlpiPlugin\Finops\CostBudget;
use GlpiPlugin\Finops\Install\BudgetTables;
use GlpiPlugin\Finops\Install\CostTables;
use GlpiPlugin\Finops\Install\FeatureTablesRegistry;
use GlpiPlugin\Finops\Install\Installer;
use GlpiPlugin\Finops\Menu;
use Migration;
use Notification;
use NotificationTemplate;
use PHPUnit\Framework\TestCase;

/**
 * Cycle de vie du plugin dans une vraie instance GLPI : mise à jour rejouée sans doublon, migration
 * d'une version sans étiquettes de ressource, désinstallation complète puis réinstallation. Chaque
 * test remet le plugin installé, même en cas d'échec.
 */
final class InstallCycleTest extends TestCase
{
    private const PROVIDER = 'finops-install-test';

    protected function setUp(): void
    {
        global $DB;

        parent::setUp();
        // Le cache des tables de GLPI croirait encore présentes les tables supprimées ici, et la
        // réinstallation ne les recréerait pas : tout le cycle lit donc la base elle-même.
        $DB->disableTableCaching();
    }

    private static function migration(): Migration
    {
        return new Migration(PLUGIN_FINOPS_VERSION);
    }

    /**
     * @return array<string, int>
     */
    private static function footprint(): array
    {
        return [
            'rights'        => countElementsInTable('glpi_profilerights', ['name' => Menu::RIGHTNAME]),
            'notifications' => countElementsInTable(Notification::getTable(), ['itemtype' => CostBudget::class]),
            'templates'     => countElementsInTable(
                NotificationTemplate::getTable(),
                ['itemtype' => CostBudget::class]
            ),
            'crontasks'     => countElementsInTable('glpi_crontasks', ['itemtype' => CostBudget::class]),
        ];
    }

    public function testRerunningTheInstallerKeepsTheDataAndCreatesNoDuplicate(): void
    {
        global $DB;

        $before = self::footprint();
        $DB->insert(BudgetTables::BUDGETS, [
            'name'   => self::PROVIDER,
            'amount' => '1250.5000',
            'period' => 'month',
        ]);
        $budgetId = (int) $DB->insertId();
        try {
            $this->assertTrue((new Installer())->install(self::migration()));
            $this->assertTrue((new Installer())->install(self::migration()));

            $this->assertSame($before, self::footprint(), 'mise à jour rejouée sans doublon');
            $row = $DB->request(['FROM' => BudgetTables::BUDGETS, 'WHERE' => ['id' => $budgetId]])->current();
            $this->assertNotNull($row, 'les budgets existants sont gardés');
            $this->assertSame('1250.5000', (string) $row['amount']);
        } finally {
            $DB->delete(BudgetTables::BUDGETS, ['id' => $budgetId]);
        }
    }

    /**
     * Mise à jour depuis une version sans la colonne tags des ressources (issue #19) : la colonne
     * est ajoutée et reprend les étiquettes de la ligne de coût la plus récente de chaque ressource.
     */
    public function testUpgradeWithoutResourceTagsCopiesTheTagsOfTheLatestLine(): void
    {
        global $DB;

        $resource = static function (string $name): int {
            global $DB;

            $DB->insert(CostTables::RESOURCES, [
                'entities_id' => 0,
                'provider'    => self::PROVIDER,
                'resource'    => $name,
                'first_seen'  => '2026-03-01',
                'last_seen'   => '2026-04-30',
            ]);

            return (int) $DB->insertId();
        };
        $line = static function (string $name, string $date, string $tags): void {
            global $DB;

            $DB->insert(CostTables::LINES, [
                'entities_id' => 0,
                'usage_date'  => $date,
                'usage_month' => substr($date, 0, 7),
                'provider'    => self::PROVIDER,
                'resource'    => $name,
                'cost'        => '1.000000',
                'tags'        => $tags,
                'source_key'  => hash('sha256', self::PROVIDER . $name . $date),
            ]);
        };
        try {
            $tagged = $resource('vm-tagged');
            $untagged = $resource('vm-untagged');
            $line('vm-tagged', '2026-03-01', '{"env":"old"}');
            $line('vm-tagged', '2026-04-30', '{"env":"prod"}');
            $line('vm-tagged', '2026-04-02', '{"env":"test"}');
            $line('vm-untagged', '2026-04-30', '');

            $DB->doQuery('ALTER TABLE `' . CostTables::RESOURCES . '` DROP COLUMN `tags`');
            $this->assertFalse($DB->fieldExists(CostTables::RESOURCES, 'tags', false));
            CostTables::migrate(self::migration());

            $this->assertTrue($DB->fieldExists(CostTables::RESOURCES, 'tags', false));
            $tags = array_column(
                getAllDataFromTable(CostTables::RESOURCES, ['id' => [$tagged, $untagged]]),
                'tags',
                'id'
            );
            $this->assertSame('{"env":"prod"}', $tags[$tagged], 'ligne la plus récente');
            $this->assertNull($tags[$untagged], 'aucune étiquette à reprendre');
        } finally {
            CostTables::migrate(self::migration());
            $DB->delete(CostTables::LINES, ['provider' => self::PROVIDER]);
            $DB->delete(CostTables::RESOURCES, ['provider' => self::PROVIDER]);
        }
    }

    public function testUninstallRemovesEverythingAndReinstallRestoresIt(): void
    {
        global $DB;

        $settings = Config::load();
        $before = self::footprint();
        $tables = [];
        foreach (FeatureTablesRegistry::pluginClasses() as $itemtype) {
            $tables[] = $itemtype::getTable();
        }
        $this->assertNotSame([], $tables);
        $DB->insert('glpi_logs', [
            'itemtype'      => CostBudget::class,
            'items_id'      => 1,
            'itemtype_link' => '',
            'user_name'     => 'finops-install-test',
            'date_mod'      => '2026-12-01 10:00:00',
        ]);
        try {
            $this->assertTrue((new Installer())->uninstall(self::migration()));

            foreach ($tables as $table) {
                $this->assertFalse($DB->tableExists($table, false), $table);
            }
            $this->assertSame(
                ['rights' => 0, 'notifications' => 0, 'templates' => 0, 'crontasks' => 0],
                self::footprint()
            );
            $this->assertSame(0, countElementsInTable('glpi_logs', ['itemtype' => CostBudget::class]));
            $this->assertSame([], \Config::getConfigurationValues('plugin:finops', array_keys(Config::DEFAULTS)));
        } finally {
            (new Installer())->install(self::migration());
            // Tous les réglages : Config::save() n'écrit pas ceux des autres onglets (native_currency...).
            \Config::setConfigurationValues('plugin:finops', $settings);
        }

        foreach ($tables as $table) {
            $this->assertTrue($DB->tableExists($table, false), $table);
        }
        $after = self::footprint();
        $this->assertSame($before, $after);
        $this->assertSame(count(BudgetMonitor::EVENTS), $after['notifications'], 'une notification par événement');
        $this->assertSame(1, $after['templates']);
        $this->assertSame(1, $after['crontasks']);
        $right = $DB->request([
            'FROM'  => 'glpi_profilerights',
            'WHERE' => ['profiles_id' => 4, 'name' => Menu::RIGHTNAME],
        ])->current();
        $this->assertSame(READ | CREATE | UPDATE | PURGE, (int) $right['rights'] & (READ | CREATE | UPDATE | PURGE));
        $restored = Config::load();
        ksort($settings);
        ksort($restored);
        $this->assertSame($settings, $restored, 'réglages remis');
    }
}
