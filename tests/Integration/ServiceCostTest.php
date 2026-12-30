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

use Appliance;
use Appliance_Item;
use CommonDBTM;
use Computer;
use Contract;
use Contract_Item;
use Contract_User;
use ContractCost;
use Entity;
use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Finops\ApplianceCost;
use GlpiPlugin\Finops\Config;
use GlpiPlugin\Finops\CostApi;
use GlpiPlugin\Finops\GrcBridge;
use GlpiPlugin\Finops\Install\CostTables;
use GlpiPlugin\Finops\Install\NativeCostTables;
use GlpiPlugin\Finops\Install\OpenCostTables;
use GlpiPlugin\Finops\ItemLoader;
use GlpiPlugin\Finops\Menu;
use GlpiPlugin\Finops\NativeCost;
use GlpiPlugin\Finops\ServiceCost;
use GlpiPlugin\Finops\Tests\Fake\FakeGrcProcess;
use GlpiPlugin\Finops\Tests\Fake\FakeGrcRecord;
use GlpiPlugin\Finops\Tests\Fake\FakeGrcRisk;
use Group;
use Group_Item;
use Infocom;
use Item_SoftwareLicense;
use Monitor;
use PHPUnit\Framework\TestCase;
use Plugin;
use Session;
use Software;
use SoftwareLicense;

/**
 * Full cost of the GLPI applications (issue #16) in a real GLPI: nothing counted twice, nothing hidden
 * without saying so. Two sibling entities under a parent; the amounts of GLPI use XTS, a test currency.
 */
final class ServiceCostTest extends TestCase
{
    private const TODAY = '2019-06-15';
    private const PERIOD = ['2018-06', '2019-05'];

    private int $entity;
    private int $other;
    private int $app;

    /** @var list<CommonDBTM> */
    private array $created = [];

    /** @var array<string, mixed> */
    private array $profile = [];

    /** @var array<int, int> */
    private array $groups = [];

    /** @var array<string, string> Réglages des contrats et licences, remis à la fin. */
    private array $native = [];

    protected function setUp(): void
    {
        $this->native = array_intersect_key(
            Config::load(),
            array_flip(['native_contracts', 'native_licenses', 'native_currency'])
        );
        Session::changeActiveEntities(0, true);
        $this->profile = $_SESSION['glpiactiveprofile'];
        $this->groups = $_SESSION['glpigroups'] ?? [];
        $this->entity = $this->add(new Entity(), ['name' => 'finops app ' . uniqid(), 'entities_id' => 0]);
        $this->other = $this->add(new Entity(), ['name' => 'finops app other ' . uniqid(), 'entities_id' => 0]);
        $this->app = $this->application('Payroll');
        Session::changeActiveEntities($this->entity, false);
        $this->assertTrue(Config::saveNative([
            'native_contracts' => 1, 'native_licenses' => 1, 'native_currency' => 'XTS',
        ]));
    }

    protected function tearDown(): void
    {
        global $DB;

        $_SESSION['glpiactiveprofile'] = $this->profile;
        $_SESSION['glpigroups'] = $this->groups;
        FakeGrcRecord::$rows = [];
        FakeGrcRecord::$view = true;
        FakeGrcProcess::$links = [];
        Session::changeActiveEntities(0, true);
        $months = array_column(iterator_to_array($DB->request([
            'SELECT' => 'id', 'FROM' => OpenCostTables::MONTHS, 'WHERE' => ['entities_id' => $this->entity],
        ]), false), 'id');
        if ($months !== []) {
            $DB->delete(OpenCostTables::ALLOCATIONS, ['plugin_finops_opencostmonths_id' => $months]);
            $DB->delete(OpenCostTables::MONTHS, ['id' => $months]);
        }
        foreach ([CostTables::LINES, CostTables::RESOURCES] as $table) {
            $DB->delete($table, ['entities_id' => [$this->entity, $this->other]]);
        }
        foreach (array_reverse($this->created) as $item) {
            $DB->delete(NativeCostTables::DECISIONS, ['itemtype' => $item::class, 'items_id' => $item->getID()]);
            $item->delete(['id' => $item->getID()], true);
        }
        \Config::setConfigurationValues('plugin:finops', $this->native);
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

    /**
     * @param list<array{class-string<CommonDBTM>, int}> $items
     */
    private function application(string $name, array $items = []): int
    {
        $id = $this->add(new Appliance(), ['name' => $name, 'entities_id' => $this->entity]);
        foreach ($items as [$itemtype, $itemId]) {
            $this->link($id, $itemtype, $itemId);
        }

        return $id;
    }

    private function link(int $application, string $itemtype, int $itemId): void
    {
        $this->add(new Appliance_Item(), [
            'appliances_id' => $application, 'itemtype' => $itemtype, 'items_id' => $itemId,
        ]);
    }

    private function computer(string $name, ?int $entity = null): int
    {
        return $this->add(new Computer(), ['name' => $name, 'entities_id' => $entity ?? $this->entity]);
    }

    private function resource(
        string $name,
        string $itemtype,
        int $itemId,
        ?int $entity = null,
        string $provider = 'test'
    ): void {
        global $DB;

        $DB->insert(CostTables::RESOURCES, [
            'entities_id' => $entity ?? $this->entity, 'provider' => $provider, 'resource' => $name,
            'itemtype' => $itemtype, 'items_id' => $itemId,
        ]);
    }

    private function line(
        string $resource,
        float $cost,
        string $currency = 'EUR',
        string $month = '2019-05',
        ?int $entity = null,
        string $service = ''
    ): void {
        global $DB;

        $DB->insert(CostTables::LINES, [
            'entities_id' => $entity ?? $this->entity, 'provider' => 'test', 'resource' => $resource,
            'service' => $service, 'usage_month' => $month, 'usage_date' => $month . '-02', 'cost' => $cost,
            'currency' => $currency, 'source_key' => uniqid('', true),
        ]);
    }

    /**
     * Contract of 365 for the year 2019: 151 until the end of May.
     *
     * @param list<array{class-string<CommonDBTM>, int}> $items
     */
    private function contract(string $name, array $items, string $decision = NativeCost::COUNTED): int
    {
        $id = $this->add(new Contract(), [
            'name' => $name, 'entities_id' => $this->entity, 'begin_date' => '2019-01-01', 'duration' => 12,
        ]);
        $this->add(new ContractCost(), [
            'contracts_id' => $id, 'name' => 'year', 'begin_date' => '2019-01-01', 'end_date' => '2019-12-31',
            'cost' => 365, 'entities_id' => $this->entity,
        ]);
        foreach ($items as [$itemtype, $itemId]) {
            $this->add(new Contract_Item(), ['contracts_id' => $id, 'itemtype' => $itemtype, 'items_id' => $itemId]);
        }
        NativeCost::decide(['Contract:' . $id], $decision);

        return $id;
    }

    /**
     * License of 730 for the year 2019: 302 until the end of May.
     *
     * @return array{int, int} License and software.
     */
    private function license(string $name, int $computer = 0): array
    {
        $software = $this->add(new Software(), ['name' => $name, 'entities_id' => $this->entity]);
        $id = $this->add(new SoftwareLicense(), [
            'name' => $name, 'softwares_id' => $software, 'entities_id' => $this->entity, 'expire' => '2019-12-31',
        ]);
        $infocom = new Infocom();
        if (!$infocom->getFromDBforDevice(SoftwareLicense::class, $id)) {
            $this->add($infocom, ['itemtype' => SoftwareLicense::class, 'items_id' => $id]);
        }
        $this->assertTrue($infocom->update([
            'id' => $infocom->getID(), 'buy_date' => '2019-01-01', 'value' => 730,
        ]));
        if ($computer > 0) {
            $this->add(new Item_SoftwareLicense(), [
                'softwarelicenses_id' => $id, 'itemtype' => Computer::class, 'items_id' => $computer,
            ]);
        }
        NativeCost::decide(['SoftwareLicense:' . $id], NativeCost::COUNTED);

        return [$id, $software];
    }

    /**
     * @return array<string, mixed>
     */
    private function tab(int $application, GrcBridge $grc = new GrcBridge(false)): array
    {
        $appliance = new Appliance();
        $this->assertTrue($appliance->getFromDB($application));

        return ApplianceCost::tab($appliance, self::TODAY, $grc);
    }

    /**
     * @param array<string, mixed> $tab
     * @return array<string, float>
     */
    private static function totals(array $tab): array
    {
        return array_map(
            static fn (float $total): float => round($total, 2),
            array_column($tab['tables'], 'total', 'currency')
        );
    }

    /**
     * @param array<string, mixed> $tab
     * @return array<string, string>
     */
    private static function statuses(array $tab): array
    {
        return array_column($tab['rows'], 'status', 'name');
    }

    /**
     * @param array<string, mixed> $tab
     */
    private static function render(array $tab): string
    {
        return TemplateRenderer::getInstance()->render('@finops/appliance_cost_tab.html.twig', $tab);
    }

    /**
     * @param array<string, mixed> $page
     */
    private static function renderPage(array $page): string
    {
        return TemplateRenderer::getInstance()->render('@finops/servicecosts.html.twig', $page + [
            'tabs' => Menu::tabs(Menu::TAB_OVERVIEW), 'page_url' => Menu::url(Menu::TAB_SERVICES),
            'periods' => [1, 3, 6, 12],
        ]);
    }

    public function testAnItemSharedByTwoApplicationsIsCountedOnce(): void
    {
        $shared = $this->computer('shared');
        $own = $this->computer('own');
        $trashed = $this->application('Trashed', [[Computer::class, $shared]]);
        $second = $this->application('Sales', [[Computer::class, $shared]]);
        $this->link($this->app, Computer::class, $shared);
        $this->link($this->app, Computer::class, $own);
        (new Appliance())->delete(['id' => $trashed]);
        $this->resource('r-shared', Computer::class, $shared);
        $this->resource('r-own', Computer::class, $own);
        $this->resource('r-app', Appliance::class, $this->app);
        $this->line('r-shared', 100.0);
        $this->line('r-shared', 60.0, 'USD', '2019-04');
        $this->line('r-own', 7.0);
        $this->line('r-app', 3.0);
        // Current month, and a month before the period.
        $this->line('r-own', 1000.0, 'EUR', '2019-06');
        $this->line('r-own', 1000.0, 'EUR', '2018-05');

        $tab = $this->tab($this->app);
        $this->assertSame(self::PERIOD, [$tab['from'], $tab['to']]);
        $this->assertSame(['EUR' => 60.0, 'USD' => 30.0], self::totals($tab));
        $this->assertSame(['EUR' => 50.0, 'USD' => 30.0], self::totals($this->tab($second)));
        $rows = array_column($tab['rows'], null, 'name');
        $this->assertSame(0.5, $rows['shared']['part']);
        $this->assertSame(['EUR' => 50.0, 'USD' => 30.0], $rows['shared']['costs']);
        $this->assertSame([0, 0, 0], array_values($tab['service']));
        $this->assertSame(60.0, $tab['tables'][0]['rows'][0]['total']);

        $page = ApplianceCost::page(self::TODAY, 12);
        $this->assertSame(['EUR', 'USD'], array_column($page['tables'], 'currency'));
        $this->assertSame([110.0, 60.0], array_column($page['tables'], 'total'));
        $this->assertSame(['Payroll', 'Sales'], array_column($page['tables'][0]['rows'], 'name'));
        $this->assertSame([], $page['unknown']);
        $this->assertCount(1, ApplianceCost::page(self::TODAY, 12, 'Sal')['tables'][0]['rows']);
        $this->assertSame(110.0, ApplianceCost::page(self::TODAY, 1)['tables'][0]['total']);

        // An application in the trash still shows its own cost.
        $this->assertSame(33.33, self::totals($this->tab($trashed))['EUR']);
    }

    public function testAContractIsSharedBetweenWhatItCovers(): void
    {
        $inside = $this->computer('inside');
        $outside = $this->computer('outside');
        $this->link($this->app, Computer::class, $inside);
        $this->contract('Hosting', [[Computer::class, $inside], [Computer::class, $outside]]);
        $this->contract('Direct', [[Appliance::class, $this->app]]);
        $tab = $this->tab($this->app);
        $this->assertSame(['XTS' => 226.5], self::totals($tab));
        $this->assertSame(['imported', 'contracts'], $tab['tables'][0]['natures']);
        $this->assertSame(
            ['Direct' => 'counted', 'Hosting' => 'counted', 'inside' => 'carried'],
            self::statuses($tab)
        );
        $this->assertSame(0, $tab['service']['unknown']);

        // A person who uses the contract takes a share too; an item in the trash does not.
        $contract = $this->contract('Used', [[Appliance::class, $this->app], [Computer::class, $outside]]);
        $this->add(new Contract_User(), ['contracts_id' => $contract, 'users_id' => 2]);
        $this->assertSame(['XTS' => 276.83], self::totals($this->tab($this->app)));
        (new Computer())->delete(['id' => $outside]);
        $this->assertSame(['XTS' => 377.5], self::totals($this->tab($this->app)));
    }

    public function testALicenseCoveredByItsContractIsNotAddedAgain(): void
    {
        $computer = $this->computer('server');
        $this->link($this->app, Computer::class, $computer);
        [$license] = $this->license('Database', $computer);
        $this->assertSame(['XTS' => 302.0], self::totals($this->tab($this->app)));

        $contract = $this->contract('Editor', [[SoftwareLicense::class, $license]]);
        $tab = $this->tab($this->app);
        $this->assertSame(['XTS' => 151.0], self::totals($tab));
        $this->assertSame(
            ['Editor' => 'counted', 'Database' => 'covered', 'server' => 'carried'],
            self::statuses($tab)
        );

        // Invoice already imported: out of the total, and the page says why.
        NativeCost::decide(['Contract:' . $contract], NativeCost::IMPORTED);
        $tab = $this->tab($this->app);
        $this->assertSame([], self::totals($tab));
        $this->assertSame('imported', self::statuses($tab)['Editor']);
        $this->assertSame('unknown', self::statuses($tab)['server']);
    }

    public function testALicenseWithoutEquipmentFollowsItsSoftware(): void
    {
        [$license, $software] = $this->license('Suite');
        $this->link($this->app, Software::class, $software);
        $this->assertSame(['XTS' => 302.0], self::totals($this->tab($this->app)));

        // Assigned to a computer of no application: it leaves the software.
        $this->add(new Item_SoftwareLicense(), [
            'softwarelicenses_id' => $license, 'itemtype' => Computer::class, 'items_id' => $this->computer('desk'),
        ]);
        $tab = $this->tab($this->app);
        $this->assertSame([], self::totals($tab));
        $this->assertSame(['Suite' => 'unknown'], self::statuses($tab));
    }

    public function testWhatHasNoKnownCostIsSaidAndNeverCountedAsZero(): void
    {
        $billed = $this->computer('billed');
        $this->link($this->app, Computer::class, $billed);
        $this->link($this->app, Monitor::class, $this->add(
            new Monitor(),
            ['name' => 'screen', 'entities_id' => $this->entity]
        ));
        $nested = $this->application('Directory <b>');
        $this->link($this->app, Appliance::class, $nested);
        $this->resource('r-nested', Appliance::class, $nested);
        $this->line('r-nested', 500.0);
        $this->resource('r-billed', Computer::class, $billed);
        $this->contract('Undecided', [[Appliance::class, $this->app]], NativeCost::UNDECIDED);
        $empty = $this->add(new Contract(), ['name' => 'Empty', 'entities_id' => $this->entity]);
        $this->add(new Contract_Item(), [
            'contracts_id' => $empty, 'itemtype' => Appliance::class, 'items_id' => $this->app,
        ]);
        NativeCost::decide(['Contract:' . $empty], NativeCost::COUNTED);

        $tab = $this->tab($this->app);
        $this->assertSame([], $tab['tables']);
        $this->assertEqualsCanonicalizing([
            'billed' => 'no_cost', 'screen' => 'unknown', 'Directory <b>' => 'application',
            'Undecided' => 'undecided', 'Empty' => 'undated',
        ], self::statuses($tab));
        $this->assertSame(3, $tab['service']['unknown']);
        $html = self::render($tab);
        $this->assertStringContainsString('Directory &lt;b&gt;', $html);
        $this->assertStringNotContainsString('0.00', $html);

        $page = ApplianceCost::page(self::TODAY, 12);
        $this->assertSame(['Payroll'], array_column($page['unknown'], 'name'));
        $this->assertSame(['Directory <b>'], array_column($page['tables'][0]['rows'], 'name'));
        $this->assertStringContainsString('Directory &lt;b&gt;', self::renderPage($page));

        // Option turned off: the contracts are named, not counted, and the page says it.
        Config::saveNative(['native_currency' => 'XTS']);
        $tab = $this->tab($this->app);
        $this->assertSame('disabled', self::statuses($tab)['Undecided']);
        $this->assertSame([Contract::class, SoftwareLicense::class], $tab['disabled']);
        $this->assertStringContainsString('nativecost.php', self::render($tab));
    }

    public function testTheTotalIsPartialWhenSomethingCannotBeRead(): void
    {
        $visible = $this->computer('visible');
        $secret = $this->computer('secret', $this->other);
        foreach ([$visible, $secret] as $computer) {
            $this->link($this->app, Computer::class, $computer);
        }
        $this->resource('r-visible', Computer::class, $visible);
        $this->resource('r-elsewhere', Computer::class, $visible, $this->other);
        $this->resource('r-secret', Computer::class, $secret, $this->other);
        $this->line('r-visible', 10.0);
        $this->line('r-elsewhere', 40.0, entity: $this->other);
        $this->line('r-secret', 20.0, entity: $this->other);
        $this->contract('Support', [[Appliance::class, $this->app], [Computer::class, $secret]]);

        $tab = $this->tab($this->app);
        // The share of the contract does not depend on the rights: half of it goes to the hidden computer.
        $this->assertSame(['EUR' => 10.0, 'XTS' => 75.5], self::totals($tab));
        $this->assertSame([1, 1], [$tab['service']['hidden'], $tab['service']['hidden_resources']]);
        $this->assertStringNotContainsString('secret', self::render($tab));
        $this->assertStringContainsString('ti-lock', self::renderPage(ApplianceCost::page(self::TODAY, 12)));

        Session::changeActiveEntities(0, true);
        $this->assertSame(['EUR' => 70.0, 'XTS' => 151.0], self::totals($this->tab($this->app)));
        Session::changeActiveEntities($this->entity, false);

        // No GLPI right on contracts: hidden as well.
        $_SESSION['glpiactiveprofile']['contract'] = 0;
        $tab = $this->tab($this->app);
        $this->assertSame(['EUR' => 10.0], self::totals($tab));
        $this->assertSame(2, $tab['service']['hidden']);
        $this->assertStringNotContainsString('Support', self::render($tab));

        // License readable, but not its amount.
        $this->license('Editor', $visible);
        $_SESSION['glpiactiveprofile']['infocom'] = 0;
        $tab = $this->tab($this->app);
        $this->assertSame(3, $tab['service']['hidden']);
        $this->assertArrayNotHasKey('Editor', self::statuses($tab));

        // Billed only in an entity that cannot be seen.
        $far = $this->computer('far');
        $this->link($this->app, Computer::class, $far);
        $this->resource('r-far', Computer::class, $far, $this->other);
        $this->assertSame('outside', self::statuses($this->tab($this->app))['far']);
    }

    public function testTheShareOfAContainerLeavesItsNode(): void
    {
        global $DB;

        $node = $this->computer('node');
        $second = $this->application('Shop', [[Computer::class, $node]]);
        $this->resource('r-node', Computer::class, $node);
        $this->line('r-node', 100.0, service: 'nodes');
        $this->resource('opencost-987654/c/pay', Appliance::class, $this->app, null, 'opencost');
        $DB->insert(OpenCostTables::MONTHS, [
            'plugin_finops_opencostclusters_id' => 987654, 'entities_id' => $this->entity,
            'usage_month' => '2019-05', 'days' => 31, 'billing_mode' => 'split', 'idle_mode' => 'separate',
            'billed_scope' => 'service', 'billed_value' => 'nodes', 'currency' => 'EUR',
        ]);
        $month = (int) $DB->insertId();
        foreach (['pay' => 30, 'web' => 70] as $namespace => $cost) {
            $DB->insert(OpenCostTables::ALLOCATIONS, [
                'plugin_finops_opencostmonths_id' => $month, 'alloc_key' => $namespace, 'cluster' => 'c',
                'namespace' => $namespace, 'kind' => 'workload', 'cost' => $cost,
            ]);
        }

        $tab = $this->tab($this->app);
        $this->assertSame(['EUR' => 30.0], self::totals($tab));
        $this->assertSame(['imported', 'containers'], $tab['tables'][0]['natures']);
        $this->assertSame(['EUR' => 70.0], self::totals($this->tab($second)));
        $this->assertSame(100.0, ApplianceCost::page(self::TODAY, 12)['tables'][0]['total']);
    }

    public function testTheProcessesOfGrcManagerFollowItsRights(): void
    {
        FakeGrcRecord::$rows = [FakeGrcProcess::class => [
            ['id' => 1, 'name' => 'Pay <i>', 'rto_hours' => 4],
            ['id' => 2, 'name' => 'Secret', 'rto_hours' => 0, 'hidden' => true],
            ['id' => 3, 'name' => 'Unrelated', 'rto_hours' => 0],
        ]];
        $link = [['itemtype' => Appliance::class, 'items_id' => $this->app]];
        FakeGrcProcess::$links = [1 => $link, 2 => $link];
        $grc = new GrcBridge(true, [
            'process' => FakeGrcProcess::class, 'dependency' => FakeGrcProcess::class,
            'risk' => FakeGrcRisk::class, 'tier' => FakeGrcRisk::class,
        ]);
        $tab = $this->tab($this->app, $grc);
        $this->assertSame(['Pay <i>'], array_column($tab['processes'], 'name'));
        $this->assertSame('four', $tab['processes'][0]['rto']);
        $this->assertStringContainsString('Pay &lt;i&gt;', self::render($tab));
        $page = ApplianceCost::page(self::TODAY, 12, '', $grc);
        $this->assertSame([$this->app], array_keys($page['processes']));
        $this->assertStringContainsString('Pay &lt;i&gt;', self::renderPage($page));

        FakeGrcRecord::$view = false;
        $tab = $this->tab($this->app, $grc);
        $this->assertSame([false, []], [$tab['grc'], $tab['processes']]);
        $this->assertStringNotContainsString('Pay', self::render($tab));
        $this->assertFalse($this->tab($this->app)['grc']);
    }

    /** Real classes of GRC Manager, where that plugin is installed next to this one. */
    public function testTheRealGrcManager(): void
    {
        if (!Plugin::isPluginActive(GrcBridge::PLUGIN)) {
            $this->markTestSkipped('GRC Manager is not active on this GLPI.');
        }
        $process = getItemForItemtype(GrcBridge::CLASSES['process']);
        $dependency = getItemForItemtype(GrcBridge::CLASSES['dependency']);
        $this->assertInstanceOf(CommonDBTM::class, $process);
        $this->assertInstanceOf(CommonDBTM::class, $dependency);
        $id = $this->add($process, ['name' => 'Real payroll', 'entities_id' => $this->entity, 'rto_hours' => 4]);
        $this->add($dependency, [
            'plugin_grcmanager_businessprocesses_id' => $id, 'itemtype' => Appliance::class, 'items_id' => $this->app,
        ]);
        $this->assertSame(['Real payroll'], array_column($this->tab($this->app, new GrcBridge())['processes'], 'name'));
    }

    public function testTheTabNeedsTheRightsOfThePluginAndOfTheApplication(): void
    {
        $appliance = new Appliance();
        $this->assertTrue($appliance->getFromDB($this->app));
        $tab = new ApplianceCost();
        $show = static function (CommonDBTM $item): string {
            ob_start();
            $shown = ApplianceCost::displayTabContentForItem($item);

            return ($shown ? 'shown' : 'refused') . ob_get_clean();
        };
        $this->assertNotSame('', $tab->getTabNameForItem($appliance));
        $this->assertStringStartsWith('shown', $show($appliance));
        $this->assertSame('', $tab->getTabNameForItem(new Appliance()));
        $this->assertSame('refused', $show(new Computer()));

        $_SESSION['glpiactiveprofile'][Menu::RIGHTNAME] = 0;
        $this->assertSame('', $tab->getTabNameForItem($appliance));
        $this->assertSame('refused', $show($appliance));
        $_SESSION['glpiactiveprofile'] = $this->profile;

        $_SESSION['glpiactiveprofile']['appliance'] = 0;
        $this->assertSame('refused', $show($appliance));
        $page = ApplianceCost::page(self::TODAY, 12);
        $this->assertSame([false, 0], [$page['can_view'], $page['count']]);
        self::renderPage($page);
        $_SESSION['glpiactiveprofile'] = $this->profile;

        // From another entity, the application does not exist.
        Session::changeActiveEntities($this->other, false);
        $this->assertSame('refused', $show($appliance));
        $page = ApplianceCost::page(self::TODAY, 12);
        $this->assertSame(0, $page['count']);
        $this->assertStringContainsString('appliance.php', self::renderPage($page));
    }

    public function testTheNumberOfQueriesDoesNotDependOnTheNumberOfItems(): void
    {
        $count = function (): int {
            global $DB;

            $before = (int) $DB->doQuery("SHOW SESSION STATUS LIKE 'Com_select'")->fetch_row()[1];
            $this->tab($this->app);

            return (int) $DB->doQuery("SHOW SESSION STATUS LIKE 'Com_select'")->fetch_row()[1] - $before;
        };
        $add = function (string $name): void {
            $computer = $this->computer($name);
            $this->link($this->app, Computer::class, $computer);
            $this->resource($name, Computer::class, $computer);
            $this->line($name, 1.0);
            $this->contract($name, [[Computer::class, $computer]]);
        };
        $add('first');
        $count();
        $one = $count();
        foreach (range(1, 5) as $number) {
            $add('more ' . $number);
        }
        $this->assertSame($one, $count());
    }

    public function testRightsGivenThroughAGroupAreKeptWhenItemsAreLoadedTogether(): void
    {
        $group = $this->add(new Group(), ['name' => 'finops ' . uniqid(), 'entities_id' => $this->entity]);
        $mine = $this->computer('mine');
        $theirs = $this->computer('theirs');
        $this->add(new Group_Item(), [
            'itemtype' => Computer::class, 'items_id' => $mine, 'groups_id' => $group,
            'type' => Group_Item::GROUP_TYPE_TECH,
        ]);
        $_SESSION['glpigroups'] = [$group];
        $_SESSION['glpiactiveprofile']['computer'] = READ_ASSIGNED;
        $this->assertSame([$mine], array_keys(ItemLoader::readable(Computer::class, [$mine, $theirs, 0])));
        $this->assertSame([], ItemLoader::load('No\Such\Type', [1]));

        // The cost API still answers for an item in the trash.
        $_SESSION['glpiactiveprofile'] = $this->profile;
        $this->resource('r-mine', Computer::class, $mine);
        $this->line('r-mine', 5.0);
        (new Computer())->delete(['id' => $mine]);
        $this->assertSame([], ItemLoader::existing(Computer::class, [$mine]));
        $this->assertCount(1, CostApi::forItems(Computer::class, [$mine], ...self::PERIOD));
        $this->assertContains(ServiceCost::UNKNOWN, ServiceCost::GAPS);
    }
}
