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

use CommonDBTM;
use Computer;
use Entity;
use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Finops\CostApi;
use GlpiPlugin\Finops\DependencyReport;
use GlpiPlugin\Finops\GrcBridge;
use GlpiPlugin\Finops\Install\CostTables;
use GlpiPlugin\Finops\Install\ProviderSupplierTables;
use GlpiPlugin\Finops\Menu;
use GlpiPlugin\Finops\ProviderSupplier;
use GlpiPlugin\Finops\Tests\Fake\FakeGrcProcess;
use GlpiPlugin\Finops\Tests\Fake\FakeGrcRecord;
use GlpiPlugin\Finops\Tests\Fake\FakeGrcRisk;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Plugin;
use Session;
use Supplier;

/**
 * Cost API, supplier links and bridge with GRC Manager (issue #14) in a real GLPI. Two sibling entities,
 * only the first one is active; provider names are unique to each test.
 */
final class DependencyTest extends TestCase
{
    private const TODAY = '2019-06-15';
    private const FAKES = [
        'process' => FakeGrcProcess::class, 'dependency' => FakeGrcProcess::class,
        'risk' => FakeGrcRisk::class, 'tier' => FakeGrcRisk::class,
    ];

    private int $entity;
    private int $other;
    private int $computer;
    private int $supplier;
    private string $cloud;

    /** @var list<CommonDBTM> */
    private array $created = [];

    /** @var array<string, mixed> */
    private array $profile = [];

    protected function setUp(): void
    {
        Session::changeActiveEntities(0, true);
        $this->profile = $_SESSION['glpiactiveprofile'];
        $this->cloud = 'cloud' . uniqid();
        $this->entity = $this->add(new Entity(), ['name' => 'finops dep ' . uniqid(), 'entities_id' => 0]);
        $this->other = $this->add(new Entity(), ['name' => 'finops dep other ' . uniqid(), 'entities_id' => 0]);
        $this->computer = $this->add(new Computer(), ['name' => 'vm', 'entities_id' => $this->entity]);
        $this->supplier = $this->add(new Supplier(), ['name' => 'Cloud Ltd', 'entities_id' => $this->entity]);
        $this->resource($this->entity, 'vm-1', $this->computer);
        $this->line($this->entity, 100.0, '2019-05', resource: 'vm-1');
        $this->line($this->entity, 50.0, '2019-04', resource: 'vm-1');
        $this->line($this->entity, 7.0, '2019-05', 'USD', 'vm-1');
        $this->line($this->entity, 25.0, '2019-05', account: 'second');
        $this->line($this->entity, 999.0, '2019-06', resource: 'vm-1');
        $this->line($this->other, 5000.0, '2019-05', resource: 'vm-1');
        Session::changeActiveEntities($this->entity, false);
    }

    protected function tearDown(): void
    {
        global $DB;

        $_SESSION['glpiactiveprofile'] = $this->profile;
        Session::changeActiveEntities(0, true);
        FakeGrcRecord::$rows = [];
        FakeGrcRecord::$view = true;
        FakeGrcProcess::$links = [];
        FakeGrcRisk::$tiers = [];
        $DB->delete(ProviderSupplierTables::LINKS, ['provider' => $this->cloud]);
        foreach ([CostTables::LINES, CostTables::RESOURCES] as $table) {
            $DB->delete($table, ['entities_id' => [$this->entity, $this->other]]);
        }
        foreach (array_reverse($this->created) as $item) {
            $item->delete(['id' => $item->getID()], true);
        }
        $_SESSION['MESSAGE_AFTER_REDIRECT'] = [];
    }

    /**
     * @param array<string, mixed> $input
     */
    private function add(CommonDBTM $item, array $input): int
    {
        $id = (int) $item->add($input);
        $this->assertGreaterThan(0, $id);
        $this->created[] = $item;

        return $id;
    }

    private function resource(int $entity, string $resource, int $computer): void
    {
        global $DB;

        $DB->insert(CostTables::RESOURCES, [
            'entities_id' => $entity, 'provider' => $this->cloud, 'resource' => $resource,
            'itemtype' => 'Computer', 'items_id' => $computer,
        ]);
    }

    private function line(
        int $entity,
        float $cost,
        string $month,
        string $currency = 'EUR',
        string $resource = '',
        string $account = 'main'
    ): void {
        global $DB;

        $DB->insert(CostTables::LINES, [
            'entities_id' => $entity, 'provider' => $this->cloud, 'account' => $account, 'resource' => $resource,
            'usage_month' => $month, 'usage_date' => $month . '-02', 'cost' => $cost, 'currency' => $currency,
            'source_key' => uniqid('', true),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function cost(string $month, string $currency, float $cost): array
    {
        return ['provider' => $this->cloud, 'month' => $month, 'currency' => $currency, 'cost' => $cost];
    }

    public function testCostsPerProviderAndAccountStayInTheEntitiesAndThePeriod(): void
    {
        $this->assertSame(1, CostApi::VERSION);
        $this->assertTrue(CostApi::isAvailable());
        $this->assertSame([
            $this->cost('2019-04', 'EUR', 50.0),
            $this->cost('2019-05', 'EUR', 125.0),
            $this->cost('2019-05', 'USD', 7.0),
        ], CostApi::byProvider('2019-04', '2019-05'));

        $accounts = CostApi::byAccount('2019-05', '2019-05', $this->cloud);
        $this->assertSame(['main', 'main', 'second'], array_column($accounts, 'account'));
        $this->assertSame([100.0, 7.0, 25.0], array_column($accounts, 'cost'));
        $this->assertCount(3, CostApi::byAccount('2019-05', '2019-05'));
        $this->assertSame([], CostApi::byAccount('2019-05', '2019-05', 'unknown'));
    }

    public function testCostsPerItemNeedTheItemToBeReadable(): void
    {
        $item = ['itemtype' => 'Computer', 'items_id' => $this->computer];
        $may = [
            $item + $this->cost('2019-05', 'EUR', 100.0),
            $item + $this->cost('2019-05', 'USD', 7.0),
        ];
        $ids = [$this->computer, $this->computer, 0, -1, 99999999];
        $this->assertEquals($may, CostApi::forItems('Computer', $ids, '2019-05', '2019-05'));
        $this->assertSame([], CostApi::forItems('User', [2], '2019-05', '2019-05'));
        $this->assertSame([], CostApi::forItems('Computer', [], '2019-05', '2019-05'));

        $_SESSION['glpiactiveprofile']['computer'] = 0;
        $this->assertSame([], CostApi::forItems('Computer', $ids, '2019-05', '2019-05'));
    }

    public function testNothingIsReadWithoutThePluginRight(): void
    {
        $this->assertTrue(ProviderSupplier::add($this->cloud, $this->supplier));
        $_SESSION['glpiactiveprofile'][Menu::RIGHTNAME] = 0;
        $this->assertFalse(CostApi::isAvailable());
        $this->assertSame([], CostApi::byProvider('2019-04', '2019-05'));
        $this->assertSame([], CostApi::byAccount('2019-04', '2019-05'));
        $this->assertSame([], CostApi::forItems('Computer', [$this->computer], '2019-04', '2019-05'));
        $this->assertSame([], CostApi::forSupplier($this->supplier, '2019-04', '2019-05'));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function wrongPeriods(): array
    {
        return [
            'day'      => ['2019-05-01', '2019-06'],
            'month 13' => ['2019-05', '2019-13'],
            'newline'  => ["2019-05\n", '2019-06'],
            'reversed' => ['2019-06', '2019-05'],
        ];
    }

    #[DataProvider('wrongPeriods')]
    public function testAWrongPeriodIsRefused(string $from, string $to): void
    {
        $this->expectException(InvalidArgumentException::class);
        CostApi::forItems('Computer', [], $from, $to);
    }

    public function testASupplierIsLinkedByHandAndFollowsItsRights(): void
    {
        $this->assertSame([], CostApi::forSupplier($this->supplier, '2019-04', '2019-05'));
        $this->assertFalse(ProviderSupplier::add('unknown', $this->supplier));
        $this->assertFalse(ProviderSupplier::add('', $this->supplier));
        $this->assertFalse(ProviderSupplier::add($this->cloud, 0));
        $this->assertTrue(ProviderSupplier::add($this->cloud, $this->supplier));
        $this->assertTrue(ProviderSupplier::add($this->cloud, $this->supplier));
        $link = ProviderSupplier::readable()[$this->cloud];
        $this->assertCount(1, $link);
        $this->assertSame([$this->supplier, 'Cloud Ltd', true], [
            $link[0]['id'], $link[0]['name'], $link[0]['can_edit'],
        ]);
        $this->assertSame(
            [50.0, 125.0, 7.0],
            array_column(CostApi::forSupplier($this->supplier, '2019-04', '2019-05'), 'cost')
        );

        $_SESSION['glpiactiveprofile'][Menu::RIGHTNAME] = READ;
        $this->assertFalse(ProviderSupplier::readable()[$this->cloud][0]['can_edit']);
        $this->assertFalse(ProviderSupplier::remove($this->cloud, $this->supplier));
        $_SESSION['glpiactiveprofile'] = $this->profile;

        // From the other entity, the supplier and its link do not exist.
        Session::changeActiveEntities($this->other, false);
        $this->assertArrayNotHasKey($this->cloud, ProviderSupplier::readable());
        $this->assertFalse(ProviderSupplier::remove($this->cloud, $this->supplier));
        $this->assertFalse(ProviderSupplier::add($this->cloud, $this->supplier));
        $this->assertSame([], CostApi::forSupplier($this->supplier, '2019-04', '2019-05'));

        // Recursive supplier of a parent entity: readable, but its link belongs to the parent entity.
        Session::changeActiveEntities(0, true);
        $parent = $this->add(new Supplier(), ['name' => 'Group', 'entities_id' => 0, 'is_recursive' => 1]);
        $this->assertTrue(ProviderSupplier::add($this->cloud, $parent));
        Session::changeActiveEntities($this->entity, false);
        $links = array_column(ProviderSupplier::readable()[$this->cloud], 'can_edit', 'id');
        $this->assertSame([$this->supplier => true, $parent => false], $links);
        $this->assertFalse(ProviderSupplier::remove($this->cloud, $parent));

        $this->assertTrue(ProviderSupplier::remove($this->cloud, $this->supplier));
        $this->assertSame([], ProviderSupplier::providersOf($this->supplier));
    }

    public function testPurgingASupplierRemovesItsLinks(): void
    {
        $supplier = new Supplier();
        $id = (int) $supplier->add(['name' => 'Gone', 'entities_id' => $this->entity]);
        $this->assertTrue(ProviderSupplier::add($this->cloud, $id));
        $supplier->delete(['id' => $id], true);
        $this->assertSame([], ProviderSupplier::providersOf($id));
    }

    public function testWithoutGrcManagerThePageStillShowsTheShares(): void
    {
        ProviderSupplier::add($this->cloud, $this->supplier);
        $tooOld = [
            'process' => 'No\Such\Process', 'dependency' => 'No\Such\Item',
            'risk' => Computer::class, 'tier' => Computer::class,
        ];
        foreach ([new GrcBridge(false, self::FAKES), new GrcBridge(true, $tooOld)] as $grc) {
            $page = DependencyReport::page(self::TODAY, 3, $grc);
            $this->assertSame(['2019-03', '2019-05'], [$page['from'], $page['to']]);
            $this->assertSame([175.0, 125.0, 100.0], [
                $page['tables'][0]['total'], $page['tables'][0]['providers'][0]['last'],
                $page['tables'][0]['providers'][0]['share'],
            ]);
            $this->assertSame([], $page['processes']);
            $this->assertSame([], $page['supplier_info']);
            $this->assertFalse($page['grc_processes'] || $page['grc_suppliers']);
            $this->assertStringContainsString('Cloud Ltd', self::render($page));
        }
    }

    public function testGrcManagerAddsCriticalityRisksAndProcesses(): void
    {
        ProviderSupplier::add($this->cloud, $this->supplier);
        FakeGrcRisk::$tiers = [$this->supplier => 'critical'];
        $risk = ['suppliers_id' => $this->supplier, 'status' => 'identified'];
        FakeGrcRecord::$rows = [
            FakeGrcRisk::class => [
                ['id' => 1, 'risk_level' => 'high'] + $risk,
                ['id' => 2, 'risk_level' => 'low'] + $risk,
                ['id' => 3, 'risk_level' => 'critical', 'status' => 'closed'] + $risk,
                ['id' => 4, 'risk_level' => 'critical', 'hidden' => true] + $risk,
            ],
            FakeGrcProcess::class => [
                ['id' => 1, 'name' => 'No dependency', 'rto_hours' => 0],
                ['id' => 2, 'name' => 'Payroll <b>', 'rto_hours' => 4],
                ['id' => 3, 'name' => 'Secret', 'rto_hours' => 4, 'hidden' => true],
                ['id' => 4, 'name' => 'Sales', 'rto_hours' => 0],
            ],
        ];
        FakeGrcProcess::$links = [
            2 => [['itemtype' => 'Computer', 'items_id' => $this->computer]],
            4 => [['itemtype' => 'Supplier', 'items_id' => $this->supplier]],
        ];
        $grc = new GrcBridge(true, self::FAKES);
        $page = DependencyReport::page(self::TODAY, 12, $grc);

        $this->assertSame([$this->supplier => [
            'tier' => 'C', 'tier_level' => 'critical', 'risks' => 2, 'risk' => 'H', 'risk_level' => 'high',
        ]], $page['supplier_info']);
        $this->assertSame(['Payroll <b>', 'Sales', 'No dependency'], array_column($page['processes'], 'name'));
        $this->assertSame(['EUR' => 150.0, 'USD' => 7.0], $page['processes'][0]['costs']);
        $this->assertSame('four', $page['processes'][0]['rto']);
        $this->assertSame([[], [$this->cloud], 0], [
            $page['processes'][1]['costs'], $page['processes'][1]['providers'], $page['processes'][1]['assets'],
        ]);
        $this->assertSame(
            ['Payroll <b>', 'Sales'],
            array_column($page['provider_processes'][$this->cloud], 'name')
        );
        $html = self::render($page);
        $this->assertStringContainsString('Payroll &lt;b&gt;', $html);
        $this->assertStringNotContainsString('Secret', $html);

        // Rights of GRC Manager refused: nothing of it is read.
        FakeGrcRecord::$view = false;
        $page = DependencyReport::page(self::TODAY, 12, $grc);
        $this->assertSame([[], []], [$page['processes'], $page['supplier_info']]);
        $this->assertStringNotContainsString('Payroll', self::render($page));
    }

    /** Real classes of GRC Manager, where that plugin is installed next to this one. */
    public function testTheRealGrcManager(): void
    {
        if (!Plugin::isPluginActive(GrcBridge::PLUGIN)) {
            $this->markTestSkipped('GRC Manager is not active on this GLPI.');
        }
        ProviderSupplier::add($this->cloud, $this->supplier);
        $new = static function (string $key): CommonDBTM {
            $item = getItemForItemtype((string) GrcBridge::CLASSES[$key]);
            self::assertInstanceOf(CommonDBTM::class, $item);

            return $item;
        };
        $process = $this->add($new('process'), [
            'name' => 'Real payroll', 'entities_id' => $this->entity, 'rto_hours' => 4,
        ]);
        foreach (['Computer' => $this->computer, 'Supplier' => $this->supplier] as $itemtype => $id) {
            $this->add($new('dependency'), [
                'plugin_grcmanager_businessprocesses_id' => $process, 'itemtype' => $itemtype, 'items_id' => $id,
            ]);
        }
        $this->add($new('risk'), [
            'title' => 'Real risk', 'suppliers_id' => $this->supplier, 'entities_id' => $this->entity,
            'probability' => 'certain', 'impact' => 'critical',
        ]);

        $page = DependencyReport::page(self::TODAY, 12);
        $this->assertTrue($page['grc_active'] && $page['grc_processes'] && $page['grc_suppliers']);
        $real = array_column($page['processes'], null, 'name')['Real payroll'];
        $this->assertSame([['EUR' => 150.0, 'USD' => 7.0], [$this->cloud], 1], [
            $real['costs'], $real['providers'], $real['assets'],
        ]);
        $this->assertNotSame('', $real['rto']);
        $this->assertSame([1, 'critical'], [
            $page['supplier_info'][$this->supplier]['risks'], $page['supplier_info'][$this->supplier]['risk_level'],
        ]);

        Session::changeActiveEntities($this->other, false);
        $this->assertNotContains(
            'Real payroll',
            array_column(DependencyReport::page(self::TODAY, 12)['processes'], 'name')
        );
    }

    /**
     * @param array<string, mixed> $page
     */
    private static function render(array $page): string
    {
        return TemplateRenderer::getInstance()->render('@finops/dependency.html.twig', $page + [
            'tabs' => Menu::tabs(Menu::TAB_OVERVIEW), 'page_url' => Menu::url(Menu::TAB_DEPENDENCY),
            'periods' => [1, 3, 6, 12], 'can_link' => true,
            'entities' => array_values($_SESSION['glpiactiveentities']),
        ]);
    }
}
