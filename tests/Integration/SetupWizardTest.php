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

use GlpiPlugin\Finops\ConfigPage;
use GlpiPlugin\Finops\CostBudget;
use GlpiPlugin\Finops\Menu;
use GlpiPlugin\Finops\SetupWizard;
use PHPUnit\Framework\TestCase;

/**
 * Issue #128: FinOps steps of the setup assistant, computed from the real configuration, and its
 * own state stored in the core configuration then removed at uninstall. The state and the session
 * flag found before each test are put back. No translated text compared.
 */
final class SetupWizardTest extends TestCase
{
    private const STEPS = ['sources', 'currency', 'budgets', 'chargeback', 'timecredits', 'crontasks', 'rights'];

    /** @var array<string, string> */
    private array $saved = [];

    private mixed $right = null;

    protected function setUp(): void
    {
        $this->saved = \Config::getConfigurationValues(
            'plugin:finops',
            [SetupWizard::KEY_FINISHED, SetupWizard::KEY_SKIPPED],
        );
        $this->right = $_SESSION['glpiactiveprofile'][Menu::RIGHTNAME] ?? null;
        $_SESSION['glpiactiveprofile'][Menu::RIGHTNAME] = READ | CREATE | UPDATE | PURGE;
    }

    protected function tearDown(): void
    {
        SetupWizard::uninstall();
        if ($this->saved !== []) {
            \Config::setConfigurationValues('plugin:finops', $this->saved);
        }
        if ($this->right === null) {
            unset($_SESSION['glpiactiveprofile'][Menu::RIGHTNAME]);
        } else {
            $_SESSION['glpiactiveprofile'][Menu::RIGHTNAME] = $this->right;
        }
    }

    public function testStepsOfTheSuperAdministratorLinkToGlpiPages(): void
    {
        global $CFG_GLPI;

        $steps = SetupWizard::forPlugin()->steps();
        $this->assertSame(self::STEPS, array_column($steps, 'key'));
        foreach ($steps as $step) {
            $this->assertContains(
                $step['state'],
                [SetupWizard::STATE_DONE, SetupWizard::STATE_TODO, SetupWizard::STATE_OPTIONAL]
            );
            $this->assertStringStartsWith((string) $CFG_GLPI['root_doc'] . '/', $step['url']);
            $this->assertNotSame('', $step['title']);
            $this->assertNotSame('', $step['path']);
        }
        $urls = array_column($steps, 'url', 'key');
        $this->assertSame(SetupWizard::configUrl(ConfigPage::TAB_SOURCES), $urls['sources']);
        $this->assertStringContainsString('wizard=1', $urls['currency']);
        $this->assertSame(Menu::url(Menu::TAB_BUDGETS), $urls['budgets']);
        // Le forfait de temps reste facultatif tant qu'aucun n'est créé.
        $states = array_column($steps, 'state', 'key');
        $this->assertNotSame(SetupWizard::STATE_TODO, $states['timecredits']);
    }

    public function testPluginStepsAreHiddenWithoutThePluginRight(): void
    {
        $_SESSION['glpiactiveprofile'][Menu::RIGHTNAME] = 0;
        $keys = array_column(SetupWizard::forPlugin()->steps(), 'key');
        $this->assertNotContains('budgets', $keys);
        $this->assertNotContains('chargeback', $keys);
        $this->assertNotContains('timecredits', $keys);
        $this->assertContains('sources', $keys);
    }

    public function testBudgetStepIsDoneOnceABudgetExists(): void
    {
        $state = static fn (): string => array_column(SetupWizard::forPlugin()->steps(), 'state', 'key')['budgets'];
        $before = $state();
        $budget = new CostBudget();
        $id = $budget->add([
            'name'        => 'Wizard test budget',
            'entities_id' => 0,
            'amount'      => 100,
            'currency'    => 'EUR',
            'period'      => 'month',
            'scope_type'  => CostBudget::SCOPE_ENTITY,
        ]);
        try {
            $this->assertGreaterThan(0, (int) $id);
            $this->assertSame(SetupWizard::STATE_DONE, $state());
        } finally {
            $budget->delete(['id' => $id], true);
        }
        if (countElementsInTable(CostBudget::getTable()) === 0) {
            $this->assertSame(SetupWizard::STATE_TODO, $before);
        }
    }

    public function testStateIsStoredThenRemovedAtUninstall(): void
    {
        $wizard = SetupWizard::forPlugin();
        $wizard->handle('skip', 'budgets');
        $wizard->handle('finish');
        $this->assertTrue($wizard->isFinished());
        $this->assertTrue(array_column($wizard->steps(), 'skipped', 'key')['budgets']
            || array_column($wizard->steps(), 'state', 'key')['budgets'] === SetupWizard::STATE_DONE);

        SetupWizard::uninstall();
        $this->assertSame([], \Config::getConfigurationValues(
            'plugin:finops',
            [SetupWizard::KEY_FINISHED, SetupWizard::KEY_SKIPPED],
        ));
        $this->assertFalse(SetupWizard::forPlugin()->isFinished());
    }

    public function testSetupTabOfTheConfigurationPage(): void
    {
        $this->assertSame(ConfigPage::TAB_SETUP, ConfigPage::tab(ConfigPage::TAB_SETUP));
        $this->assertContains(ConfigPage::TAB_SETUP, ConfigPage::TABS);
    }
}
