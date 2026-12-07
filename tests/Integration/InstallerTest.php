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

use GlpiPlugin\Finops\BudgetMath;
use GlpiPlugin\Finops\Config;
use GlpiPlugin\Finops\Install\FeatureTables;
use GlpiPlugin\Finops\Install\FeatureTablesRegistry;
use GlpiPlugin\Finops\Menu;
use PHPUnit\Framework\TestCase;

/**
 * Plugin installé et activé dans une vraie instance GLPI (CI officielle GLPI, job GLPI 12).
 */
final class InstallerTest extends TestCase
{
    public function testRightIsGrantedToTheSuperAdministrator(): void
    {
        global $DB;

        $row = $DB->request([
            'FROM'  => 'glpi_profilerights',
            'WHERE' => ['profiles_id' => 4, 'name' => Menu::RIGHTNAME],
        ])->current();
        $this->assertNotNull($row);
        $this->assertSame(READ | CREATE | UPDATE | PURGE, (int) $row['rights'] & (READ | CREATE | UPDATE | PURGE));
    }

    public function testEveryDiscoveredTablesClassImplementsTheInterface(): void
    {
        global $DB;

        $this->assertContainsOnly('string', FeatureTablesRegistry::classes());
        foreach (FeatureTablesRegistry::classes() as $class) {
            $this->assertTrue(is_subclass_of($class, FeatureTables::class));
            foreach ($class::pluginClasses() as $itemtype) {
                $this->assertTrue($DB->tableExists($itemtype::getTable()), $itemtype);
            }
        }
    }

    public function testSettingsAreValidatedAndBounded(): void
    {
        $before = Config::load();
        try {
            $saved = Config::save(['default_currency' => 'usd', 'max_upload_mb' => '999', 'version_check' => '1']);
            $this->assertSame([
                'default_currency' => 'USD',
                'max_upload_mb'    => (string) Config::MAX_UPLOAD_MB,
                'version_check'    => '1',
                // Champs absents : valeurs gardées.
                'mandatory_tags'   => $before['mandatory_tags'],
                'owner_tag'        => $before['owner_tag'],
                'match_rules'      => $before['match_rules'],
                'budget_warning'   => $before['budget_warning'],
                'budget_critical'  => $before['budget_critical'],
                'cost_center_tag'  => $before['cost_center_tag'],
                'allocation_method' => $before['allocation_method'],
                'underused_cpu'     => $before['underused_cpu'],
                'underused_days'    => $before['underused_days'],
                'underused_rightsizing' => $before['underused_rightsizing'],
                'csv_separator'     => $before['csv_separator'],
                'csv_decimal'       => $before['csv_decimal'],
                'csv_encoding'      => $before['csv_encoding'],
            ], $saved);
            $this->assertSame(Config::MAX_UPLOAD_MB * 1024 * 1024, Config::maxUploadBytes());

            // Export comptable (issue #22) : valeurs connues seulement, jamais virgule et virgule.
            $saved = Config::save([
                'csv_separator' => 'comma', 'csv_decimal' => 'comma', 'csv_encoding' => 'UTF-16',
            ]);
            $this->assertSame(['comma', 'point', 'utf-8-bom'], [
                $saved['csv_separator'], $saved['csv_decimal'], $saved['csv_encoding'],
            ]);
            Config::save(['csv_separator' => 'tab', 'csv_decimal' => 'comma', 'csv_encoding' => 'windows-1252']);
            $this->assertSame(
                ['separator' => 'tab', 'decimal' => 'comma', 'encoding' => 'windows-1252'],
                Config::csvSettings()
            );

            $saved = Config::save(['default_currency' => '<b>', 'max_upload_mb' => '-3']);
            $this->assertSame('EUR', $saved['default_currency']);
            $this->assertSame((string) Config::MIN_UPLOAD_MB, $saved['max_upload_mb']);
            // Case décochée : le formulaire n'envoie rien, la vérification des versions est coupée.
            $this->assertSame('0', $saved['version_check']);

            // Étiquettes (issue #19) : liste nettoyée, une seule étiquette de propriétaire.
            $saved = Config::save(['mandatory_tags' => " env;Env, team
", 'owner_tag' => 'owner, team']);
            $this->assertSame('env, team', $saved['mandatory_tags']);
            $this->assertSame('owner', $saved['owner_tag']);

            // Budgets (issue #9) : seuils bornés, étiquette du centre de coût nettoyée.
            $saved = Config::save(['budget_warning' => '75', 'budget_critical' => '9999',
                'cost_center_tag' => ' CostCenter, other ']);
            $this->assertSame('75', $saved['budget_warning']);
            $this->assertSame((string) BudgetMath::MAX_THRESHOLD, $saved['budget_critical']);
            $this->assertSame('CostCenter', $saved['cost_center_tag']);
            $saved = Config::save(['budget_warning' => 'abc', 'cost_center_tag' => '']);
            $this->assertSame(Config::DEFAULTS['budget_warning'], $saved['budget_warning']);
            $this->assertSame(Config::DEFAULTS['cost_center_tag'], $saved['cost_center_tag']);

            // Répartition (issue #7) : règle connue seulement.
            $this->assertSame('even', Config::save(['allocation_method' => 'even'])['allocation_method']);
            $saved = Config::save(['allocation_method' => 'bogus']);
            $this->assertSame(Config::DEFAULTS['allocation_method'], $saved['allocation_method']);
        } finally {
            Config::save($before);
        }
    }
}
