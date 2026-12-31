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

use Entity;
use GlpiPlugin\Finops\CostImport;
use GlpiPlugin\Finops\DashboardCards;
use GlpiPlugin\Finops\Display;
use GlpiPlugin\Finops\Import\CostImporter;
use GlpiPlugin\Finops\Import\CsvCostParser;
use GlpiPlugin\Finops\Install\CostTables;
use GlpiPlugin\Finops\Install\OvhTables;
use GlpiPlugin\Finops\Install\SangforTables;
use GlpiPlugin\Finops\Menu;
use GlpiPlugin\Finops\OvhAccount;
use PHPUnit\Framework\TestCase;
use Session;

/**
 * Cartes FinOps du tableau de bord (issue #23) sur des coûts importés dans une entité de test :
 * proposées et calculées seulement avec le droit de lecture du plugin, limitées aux entités de la
 * session, jamais additionnées entre devises. Données fictives, supprimées à la fin. Aucun texte
 * traduit comparé.
 */
final class DashboardCardsTest extends TestCase
{
    private const PROVIDER = 'finops-test-dashboard';

    private mixed $right = null;
    private int $entity = 0;
    private int $other = 0;
    /** @var list<int> */
    private array $imports = [];
    /** @var list<array{0: string, 1: int}> */
    private array $accounts = [];

    protected function setUp(): void
    {
        global $DB;

        $this->right = $_SESSION['glpiactiveprofile'][Menu::RIGHTNAME] ?? null;
        $_SESSION['glpiactiveprofile'][Menu::RIGHTNAME] = READ;
        Session::changeActiveEntities(0, true);
        $suffix = bin2hex(random_bytes(3));
        $this->entity = (int) (new Entity())->add(['name' => 'FinOps dashboard ' . $suffix, 'entities_id' => 0]);
        $this->other = (int) (new Entity())->add(['name' => 'FinOps dashboard other ' . $suffix,
            'entities_id' => 0]);
        $this->assertGreaterThan(0, $this->other);
        Session::changeActiveEntities(0, true);

        // Février : 100 EUR ; mars : 125 EUR (compute 80 sur p-a, storage 30 sur p-b, network 15 sur
        // p-a) et 500 USD, une autre devise jamais additionnée aux euros.
        $p = self::PROVIDER;
        $csv = "date,provider,account,service,resource,cost,currency\n"
            . "2026-02-10,$p-a,acct-1,Compute,vm-1,100,EUR\n"
            . "2026-03-01,$p-a,acct-1,Compute,vm-1,80,EUR\n"
            . "2026-03-02,$p-b,acct-2,Storage,disk-1,30,EUR\n"
            . "2026-03-03,$p-a,acct-1,Network,lb-1,15,EUR\n"
            . "2026-03-04,$p-c,acct-3,Compute,vm-usd,50,USD\n";
        $parsed = (new CsvCostParser('EUR', 1048576))->parseString($csv);
        $this->imports[] = (new CostImporter())->import($parsed, $this->entity, 'dashboard.csv')['import'];

        // Une autre entité, avec un mois plus récent et un gros montant : hors de la session.
        $parsed = (new CsvCostParser('EUR', 1048576))->parseString(
            "date,provider,account,service,resource,cost,currency\n2026-05-01,$p-z,acct-z,Compute,vm-z,9999,EUR\n"
        );
        $this->imports[] = (new CostImporter())->import($parsed, $this->other, 'dashboard-other.csv')['import'];

        foreach ([[OvhTables::ACCOUNTS, $this->entity], [SangforTables::ACCOUNTS, $this->other]] as [$table, $entity]) {
            $DB->insert($table, [
                'entities_id' => $entity,
                'name'        => 'Compte fictif tableau de bord',
                'last_status' => OvhAccount::STATUS_ERROR,
            ]);
            $this->accounts[] = [$table, (int) $DB->insertId()];
        }
        $DB->insert(OvhTables::ACCOUNTS, [
            'entities_id' => $this->entity,
            'name'        => 'Compte fictif sans erreur',
            'last_status' => OvhAccount::STATUS_OK,
        ]);
        $this->accounts[] = [OvhTables::ACCOUNTS, (int) $DB->insertId()];

        Session::changeActiveEntities($this->entity, false);
    }

    protected function tearDown(): void
    {
        global $DB;

        Session::changeActiveEntities(0, true);
        foreach ($this->imports as $import) {
            (new CostImport())->delete(['id' => $import], true);
        }
        $p = self::PROVIDER;
        $DB->delete(CostTables::LINES, ['provider' => ["$p-a", "$p-b", "$p-c", "$p-z"]]);
        $DB->delete(CostTables::RESOURCES, ['provider' => ["$p-a", "$p-b", "$p-c", "$p-z"]]);
        foreach ($this->accounts as [$table, $id]) {
            $DB->delete($table, ['id' => $id]);
        }
        foreach ([$this->entity, $this->other] as $entity) {
            if ($entity > 0) {
                (new Entity())->delete(['id' => $entity], true);
            }
        }
        if ($this->right === null) {
            unset($_SESSION['glpiactiveprofile'][Menu::RIGHTNAME]);
        } else {
            $_SESSION['glpiactiveprofile'][Menu::RIGHTNAME] = $this->right;
        }
    }

    /**
     * @return list<string>
     */
    private static function providers(): array
    {
        return ['monthCost', 'monthTrend', 'topProviders', 'topServices', 'unlinkedResources', 'budgetStatus',
            'sourcesInError', 'costAnomalies', 'monthEndForecast', 'costForecast', 'providerSavings', 'unitCosts'];
    }

    public function testWithoutTheReadRightNoCardIsOfferedAndNoProviderReturnsData(): void
    {
        $_SESSION['glpiactiveprofile'][Menu::RIGHTNAME] = 0;
        $others = ['core_card' => ['label' => 'x']];

        $this->assertSame($others, DashboardCards::cards($others));
        $this->assertSame([], DashboardCards::cards(null));
        foreach (self::providers() as $provider) {
            $this->assertSame([], DashboardCards::$provider(['label' => 'x']), $provider);
        }
    }

    public function testCardsAreAddedToThoseOfOtherPluginsAndPointToCallableProviders(): void
    {
        $cards = DashboardCards::cards(['core_card' => ['label' => 'x']]);

        $this->assertArrayHasKey('core_card', $cards);
        $own = array_filter(
            $cards,
            static fn (string $key): bool => str_starts_with($key, DashboardCards::PREFIX),
            ARRAY_FILTER_USE_KEY
        );
        $this->assertCount(count(self::providers()), $own);
        foreach ($own as $key => $card) {
            $this->assertTrue(is_callable($card['provider']), $key);
            $this->assertNotSame([], $card['widgettype'], $key);
            $this->assertFalse($card['cache'], $key);
        }
    }

    public function testAmountsAreThoseOfTheSessionEntitiesInTheMainCurrency(): void
    {
        $cost = DashboardCards::monthCost();
        $this->assertSame(125.0, $cost['number']);
        $this->assertStringContainsString(Display::month('2026-03'), $cost['label']);
        $this->assertStringContainsString('EUR', $cost['label']);
        $this->assertStringContainsString('/plugins/finops/', DashboardCards::unlinkedResources()['url']);

        $this->assertSame(25, DashboardCards::monthTrend()['number']);

        $providers = DashboardCards::topProviders(['label' => 'L']);
        $p = self::PROVIDER;
        $this->assertSame([["$p-a", 95.0], ["$p-b", 30.0]], array_map(
            static fn (array $row): array => [$row['label'], $row['number']],
            $providers['data']
        ));
        $this->assertStringContainsString(Display::month('2026-03'), $providers['label']);

        $services = DashboardCards::topServices(['label' => 'L']);
        $this->assertSame([['Compute', 80.0], ['Storage', 30.0], ['Network', 15.0]], array_map(
            static fn (array $row): array => [$row['label'], $row['number']],
            $services['data']
        ));
    }

    public function testCountsAreThoseOfTheSessionEntities(): void
    {
        // Ressources importées dans l'entité de la session, aucune rattachée à un actif.
        $this->assertSame(4, DashboardCards::unlinkedResources()['number']);
        // Le compte en erreur de l'autre entité n'est pas compté.
        $this->assertSame(1, DashboardCards::sourcesInError()['number']);
        // Aucun budget dans l'entité de test.
        $this->assertSame(['nodata' => true], DashboardCards::budgetStatus(['label' => 'L'])['data']);
    }

    public function testEmptyEntityGivesZeroAndNoData(): void
    {
        Session::changeActiveEntities($this->other, false);
        global $DB;
        $DB->delete(CostTables::LINES, ['entities_id' => $this->other]);

        $this->assertSame(0, DashboardCards::monthCost()['number']);
        $this->assertSame(0, DashboardCards::monthTrend()['number']);
        $this->assertSame(['nodata' => true], DashboardCards::topProviders(['label' => 'L'])['data']);
    }
}
