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
use GlpiPlugin\Finops\CostImport;
use GlpiPlugin\Finops\Menu;
use GlpiPlugin\Finops\Profile;
use PHPUnit\Framework\TestCase;

/**
 * Entrée de menu, barres d'onglets et onglet des profils selon le droit plugin_finops de la session :
 * sans READ, ni menu ni onglet ; sans CREATE, pas d'écran d'import. Le droit de la session est rendu
 * tel qu'il était à la fin de chaque test. Aucun texte traduit comparé.
 */
final class MenuAndProfileTest extends TestCase
{
    private const ALL = READ | CREATE | UPDATE | PURGE;

    private mixed $right = null;

    protected function setUp(): void
    {
        $this->right = $_SESSION['glpiactiveprofile'][Menu::RIGHTNAME] ?? null;
    }

    protected function tearDown(): void
    {
        if ($this->right === null) {
            unset($_SESSION['glpiactiveprofile'][Menu::RIGHTNAME]);
        } else {
            $_SESSION['glpiactiveprofile'][Menu::RIGHTNAME] = $this->right;
        }
    }

    private function grant(int $rights): void
    {
        $_SESSION['glpiactiveprofile'][Menu::RIGHTNAME] = $rights;
    }

    public function testUrlsArePluginPagesWithEncodedParameters(): void
    {
        global $CFG_GLPI;

        $this->assertSame('/plugins/finops/front/resource.php', Menu::url(Menu::TAB_RESOURCES, [], false));
        $this->assertSame(
            '/plugins/finops/front/allocation.php?rule=3&q=a+b%26c',
            Menu::url(Menu::TAB_ALLOCATION, ['rule' => 3, 'q' => 'a b&c'], false)
        );
        $this->assertSame(
            (string) $CFG_GLPI['root_doc'] . '/plugins/finops/front/budget.php',
            Menu::url(Menu::TAB_BUDGETS)
        );
        // Les liens génériques de GLPI vers un import ouvrent la page Import.
        $this->assertSame(Menu::url(Menu::TAB_IMPORT, [], false), CostImport::getFormURL(false));
    }

    public function testMenuFollowsTheRightOfTheSession(): void
    {
        $this->grant(self::ALL);
        $menu = Menu::getMenuContent();
        $this->assertIsArray($menu);
        $this->assertSame(Menu::url(Menu::TAB_OVERVIEW, [], false), $menu['page']);
        $this->assertSame(Menu::getIcon(), $menu['icon']);
        $this->assertSame([
            Menu::TAB_OVERVIEW, Menu::TAB_RESOURCES, Menu::TAB_BUDGETS, Menu::TAB_ANOMALIES, Menu::TAB_ALLOCATION,
            Menu::TAB_OPTIMIZATION, Menu::TAB_IMPORT,
        ], array_keys($menu['options']));
        foreach ($menu['options'] as $key => $option) {
            $this->assertSame(Menu::url($key, [], false), $option['page']);
            $this->assertNotSame('', $option['title']);
            $this->assertStringStartsWith('ti ti-', $option['icon']);
        }
        $this->assertTrue(Menu::canView());
        $this->assertFalse(Menu::canCreate());

        // Lecture seule : pas d'écran d'import, ni import ni modification d'un import.
        $this->grant(READ);
        $menu = Menu::getMenuContent();
        $this->assertIsArray($menu);
        $this->assertArrayNotHasKey(Menu::TAB_IMPORT, $menu['options']);
        $this->assertFalse(CostImport::canCreate());
        $this->assertFalse(CostImport::canUpdate());
        $this->assertFalse(CostImport::canPurge());

        // Sans droit : aucune entrée.
        $this->grant(0);
        $this->assertFalse(Menu::canView());
        $this->assertFalse(Menu::getMenuContent());
    }

    public function testSectionTabsMarkOnlyTheActiveScreen(): void
    {
        global $CFG_GLPI;

        $this->grant(self::ALL);
        $tabs = Menu::tabs(Menu::TAB_BUDGETS);
        $this->assertCount(7, $tabs);
        $active = array_values(array_filter($tabs, static fn (array $tab): bool => $tab['active']));
        $this->assertCount(1, $active);
        $this->assertSame(
            (string) $CFG_GLPI['root_doc'] . Menu::url(Menu::TAB_BUDGETS, [], false),
            $active[0]['url']
        );

        $this->grant(READ | UPDATE);
        $this->assertCount(6, Menu::tabs('unknown'));
        $this->assertSame([], array_filter(array_column(Menu::tabs('unknown'), 'active')));
    }

    public function testConfigurationTabsAcceptOnlyKnownTabs(): void
    {
        $this->assertSame(ConfigPage::TAB_ABOUT, ConfigPage::tab(ConfigPage::TAB_ABOUT));
        $this->assertSame(ConfigPage::TAB_GENERAL, ConfigPage::tab('../../config'));
        $this->assertSame(ConfigPage::TAB_GENERAL, ConfigPage::tab(''));
        $this->assertSame(Menu::url('config'), ConfigPage::url());
        $this->assertSame(
            Menu::url('config', ['tab' => ConfigPage::TAB_SOURCES]),
            ConfigPage::url(ConfigPage::TAB_SOURCES)
        );
        $this->assertSame(
            ConfigPage::url(ConfigPage::TAB_SOURCES) . '#finops-source-aws',
            ConfigPage::sourceUrl('aws')
        );

        $tabs = ConfigPage::tabs(ConfigPage::TAB_SOURCES);
        $this->assertSame(
            array_map(static fn (string $tab): string => ConfigPage::url($tab), ConfigPage::TABS),
            array_column($tabs, 'url')
        );
        $this->assertSame(
            array_map(static fn (string $tab): bool => $tab === ConfigPage::TAB_SOURCES, ConfigPage::TABS),
            array_column($tabs, 'active')
        );
    }

    public function testProfileTabNeedsTheProfileAndPluginRights(): void
    {
        $superAdmin = new \Profile();
        $this->assertTrue($superAdmin->getFromDB(4));
        $tab = new Profile();

        $this->grant(self::ALL);
        $this->assertNotSame('', $tab->getTabNameForItem($superAdmin));
        // Profil pas encore enregistré, ou objet qui n'est pas un profil : pas d'onglet.
        $this->assertSame('', $tab->getTabNameForItem(new \Profile()));
        $this->assertSame('', $tab->getTabNameForItem(new \Computer()));

        ob_start();
        try {
            $shown = Profile::displayTabContentForItem($superAdmin);
        } finally {
            $html = (string) ob_get_clean();
        }
        $this->assertTrue($shown);
        $this->assertStringContainsString(Menu::RIGHTNAME, $html);

        // Sans accès au plugin, on ne délègue pas son droit, même par l'adresse directe de l'onglet.
        $this->grant(0);
        $this->assertSame('', $tab->getTabNameForItem($superAdmin));
        ob_start();
        try {
            $shown = Profile::displayTabContentForItem($superAdmin);
        } finally {
            $html = (string) ob_get_clean();
        }
        $this->assertFalse($shown);
        $this->assertSame('', $html);
    }
}
