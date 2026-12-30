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
use Contract;
use Contract_Item;
use ContractCost;
use Entity;
use GlpiPlugin\Finops\ClosedMonth;
use GlpiPlugin\Finops\Config;
use GlpiPlugin\Finops\Install\CostTables;
use GlpiPlugin\Finops\Install\M365Tables;
use GlpiPlugin\Finops\Install\NativeCostTables;
use GlpiPlugin\Finops\NativeCost;
use GlpiPlugin\Finops\NativeCostMonths;
use GlpiPlugin\Finops\NativeCostReport;
use Infocom;
use PHPUnit\Framework\TestCase;
use Session;
use Software;
use SoftwareLicense;

/**
 * Costs of the GLPI contracts and licenses (issue #15) in a real GLPI. Every object lives in its own
 * entity, the only active one, and in a currency (XTS, reserved for tests) that no other test uses.
 */
final class NativeCostTest extends TestCase
{
    private const TODAY = '2019-06-15';
    private const CURRENCY = 'XTS';

    private int $entity;

    /** @var list<CommonDBTM> */
    private array $created = [];

    /** @var array<string, mixed> */
    private array $profile = [];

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
        $this->entity = $this->add(new Entity(), ['name' => 'finops native ' . uniqid(), 'entities_id' => 0]);
        Session::changeActiveEntities($this->entity, false);
        $this->assertTrue(Config::saveNative([
            'native_contracts' => 1, 'native_licenses' => 1, 'native_currency' => 'xts',
        ]));
    }

    protected function tearDown(): void
    {
        global $DB;

        $_SESSION['glpiactiveprofile'] = $this->profile;
        ClosedMonth::reopen([$this->entity], '2019-05');
        Session::changeActiveEntities(0, true);
        $DB->delete(CostTables::LINES, ['entities_id' => $this->entity]);
        $DB->delete(M365Tables::LICENSES, ['entities_id' => $this->entity]);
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
     * @param array<string, mixed> $input
     */
    private function contract(array $input = [], float $cost = 365.0): int
    {
        $id = $this->add(new Contract(), $input + [
            'name' => 'Support contract', 'entities_id' => $this->entity, 'begin_date' => '2019-01-01',
            'duration' => 12,
        ]);
        $this->add(new ContractCost(), [
            'contracts_id' => $id, 'name' => 'year', 'begin_date' => '2019-01-01', 'end_date' => '2019-12-31',
            'cost' => $cost, 'entities_id' => $this->entity,
        ]);

        return $id;
    }

    private function license(string $name, ?string $expire = '2019-12-31', float $value = 730.0): int
    {
        $software = $this->add(new Software(), ['name' => $name, 'entities_id' => $this->entity]);
        $id = $this->add(new SoftwareLicense(), [
            'name' => $name, 'softwares_id' => $software, 'entities_id' => $this->entity, 'expire' => $expire,
            'number' => 10,
        ]);
        // GLPI may already have created the financial information with the license.
        $infocom = new Infocom();
        if (!$infocom->getFromDBforDevice(SoftwareLicense::class, $id)) {
            $this->add($infocom, ['itemtype' => SoftwareLicense::class, 'items_id' => $id]);
        }
        $this->assertTrue($infocom->update([
            'id' => $infocom->getID(), 'buy_date' => '2019-01-01', 'value' => $value,
        ]));

        return $id;
    }

    /**
     * @return array<string, mixed> Mois de mai 2019 dans la monnaie des tests.
     */
    private static function may(string $currency = self::CURRENCY): array
    {
        foreach (NativeCostMonths::tables(NativeCost::items(self::TODAY), self::TODAY) as $table) {
            if ($table['currency'] === $currency) {
                return array_column($table['rows'], null, 'month')['2019-05'];
            }
        }

        return [];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function rows(string $view = 'all', int $days = 60): array
    {
        $filters = NativeCostReport::filters(['view' => $view, 'days' => $days]);

        return array_column(
            NativeCostReport::rows(NativeCost::items(self::TODAY), $filters, self::TODAY),
            null,
            'key'
        );
    }

    public function testNothingIsCountedWithoutADecisionAndNothingIsReadWhenTurnedOff(): void
    {
        global $DB;

        $contract = $this->contract();
        $this->assertSame([], self::may());
        $row = self::rows()['Contract:' . $contract];
        $this->assertSame(30.0, $row['month']);
        $this->assertFalse($row['counted']);
        $this->assertArrayHasKey('Contract:' . $contract, self::rows('undecided'));

        $DB->insert(CostTables::LINES, [
            'entities_id' => $this->entity, 'provider' => 'test', 'usage_month' => '2019-05',
            'usage_date' => '2019-05-02', 'cost' => 10, 'currency' => self::CURRENCY,
        ]);
        $this->assertSame(1, NativeCost::decide(['Contract:' . $contract], NativeCost::COUNTED));
        $may = self::may();
        $this->assertSame([10.0, 31.0, 0.0, 41.0], [
            $may['imported'], $may['contracts'], $may['licenses'], $may['total'],
        ]);
        $this->assertCount(1, self::rows('counted'));

        // Invoice already imported: out of the total.
        $this->assertSame(1, NativeCost::decide(['Contract:' . $contract], NativeCost::IMPORTED));
        $this->assertSame(10.0, self::may()['total']);

        $this->assertTrue(Config::saveNative(['native_currency' => self::CURRENCY]));
        $this->assertSame([], NativeCost::enabledTypes());
        $this->assertSame([], NativeCost::items(self::TODAY));
        $this->assertFalse(Config::saveNative(['native_currency' => 'euros', 'native_contracts' => 1]));
        $this->assertSame([], NativeCost::enabledTypes());
    }

    public function testALicenseCoveredByAContractIsNeverCountedTwice(): void
    {
        $contract = $this->contract();
        $license = $this->license('Drawing suite');
        $keys = ['Contract:' . $contract, 'SoftwareLicense:' . $license];
        $this->assertSame(2, NativeCost::decide($keys, NativeCost::COUNTED));
        $this->assertSame(93.0, self::may()['total']);

        $this->add(new Contract_Item(), [
            'contracts_id' => $contract, 'itemtype' => SoftwareLicense::class, 'items_id' => $license,
        ]);
        $this->assertSame(31.0, self::may()['total']);
        $rows = self::rows();
        $this->assertTrue($rows[$keys[1]]['covered']);
        $this->assertTrue($rows[$keys[1]]['linked']);
        $this->assertTrue($rows[$keys[0]]['linked']);
        $this->assertSame([], $rows[$keys[1]]['checks']);

        // Contracts turned off: their amounts are in no total, the license counts again.
        Config::saveNative(['native_licenses' => 1, 'native_currency' => self::CURRENCY]);
        $this->assertSame(62.0, self::may()['total']);
    }

    public function testAClosedMonthKeepsItsAmounts(): void
    {
        global $DB;

        $contract = $this->contract();
        NativeCost::decide(['Contract:' . $contract], NativeCost::COUNTED);
        ClosedMonth::close([$this->entity], '2019-05', 0, 2, '2019-06-02 08:00:00');
        $DB->update('glpi_contractcosts', ['cost' => 3650], ['contracts_id' => $contract]);
        Config::saveNative(['native_contracts' => 1, 'native_currency' => 'XXX']);

        $may = self::may();
        $this->assertTrue($may['closed']);
        $this->assertSame(31.0, $may['contracts']);
        $this->assertSame(0.0, self::may('XXX')['total']);

        $this->assertSame(1, ClosedMonth::reopen([$this->entity], '2019-05'));
        $this->assertSame([], self::may());
        $this->assertSame(310.0, self::may('XXX')['contracts']);

        // Closed while the option is off: turning it on later adds nothing to that month.
        Config::saveNative(['native_currency' => self::CURRENCY]);
        ClosedMonth::close([$this->entity], '2019-05', 0, 2, '2019-06-02 08:00:00');
        Config::saveNative(['native_contracts' => 1, 'native_currency' => self::CURRENCY]);
        $this->assertSame(0.0, self::may()['contracts']);
    }

    public function testNativeRightsAndEntitiesAreRequired(): void
    {
        $contract = $this->contract();
        $license = $this->license('Drawing suite');
        $keys = ['Contract:' . $contract, 'SoftwareLicense:' . $license];
        NativeCost::decide($keys, NativeCost::COUNTED);
        ClosedMonth::close([$this->entity], '2019-05', 0, 2, '2019-06-02 08:00:00');

        $_SESSION['glpiactiveprofile']['contract'] = 0;
        $this->assertSame([SoftwareLicense::class], NativeCost::types());
        $this->assertSame([$keys[1]], array_keys(self::rows()));
        $this->assertSame(62.0, self::may()['total']);
        $this->assertSame(1, NativeCost::decide($keys, NativeCost::COUNTED));

        $_SESSION['glpiactiveprofile']['infocom'] = 0;
        $this->assertSame([], NativeCost::types());
        $this->assertSame([], self::may());

        $_SESSION['glpiactiveprofile'] = $this->profile;
        $_SESSION['glpiactiveprofile']['plugin_finops'] = READ;
        $this->assertSame(0, NativeCost::decide($keys, NativeCost::IGNORED));

        $_SESSION['glpiactiveprofile'] = $this->profile;
        $this->assertSame(0, NativeCost::decide($keys, 'other'));
        $this->assertSame(0, NativeCost::decide(['User:2', 'Contract', 'Contract:0'], NativeCost::COUNTED));
        $other = $this->add(new Entity(), ['name' => 'finops native ' . uniqid(), 'entities_id' => 0]);
        Session::changeActiveEntities($other, false);
        $this->assertSame([], self::rows());
        $this->assertSame([], self::may());
        $this->assertSame(0, NativeCost::decide($keys, NativeCost::IGNORED));
        $this->assertFalse(NativeCost::isReadable('User'));
    }

    public function testChecksDueDatesAndExport(): void
    {
        global $DB;

        $DB->insert(M365Tables::LICENSES, [
            'entities_id' => $this->entity, 'sku_id' => 'x', 'sku_part_number' => 'FINOPS_TEST_PLAN',
        ]);
        $soon = $this->contract(['name' => '=1+1', 'begin_date' => '2018-08-01']);
        $renewed = $this->contract(['begin_date' => '2017-01-01', 'renewal' => 1]);
        $DB->update('glpi_contractcosts', ['begin_date' => '2017-01-01', 'end_date' => '2017-12-31'], [
            'contracts_id' => $renewed,
        ]);
        $undated = $this->license('finops_test_plan yearly');
        $DB->update('glpi_infocoms', ['buy_date' => null], [
            'itemtype' => SoftwareLicense::class, 'items_id' => $undated,
        ]);
        $old = $this->license('Old', '2019-02-28');

        $this->assertSame(['Contract:' . $soon], array_keys(self::rows('due')));
        $this->assertSame(['SoftwareLicense:' . $old], array_keys(self::rows('expired')));
        $rows = self::rows('check');
        $this->assertArrayNotHasKey('SoftwareLicense:' . $old, $rows);
        $this->assertCount(1, $rows['Contract:' . $soon]['checks']);
        $this->assertCount(2, $rows['Contract:' . $renewed]['checks']);
        $this->assertCount(3, $rows['SoftwareLicense:' . $undated]['checks']);
        $this->assertSame('2019-12-31', $rows['Contract:' . $renewed]['end']);

        $csv = NativeCostReport::csv(array_values(self::rows()), '2019-06');
        $this->assertSame(5, substr_count($csv, "\r\n"));
        $this->assertStringContainsString("'=1+1", $csv);
        $this->assertStringContainsString('365.00 2019-01-01 > 2019-12-31', $csv);
    }

    public function testFiltersAndLabels(): void
    {
        $this->assertSame(['view' => 'all', 'days' => 60], NativeCostReport::filters(['view' => ['x'], 'days' => 'x']));
        $filters = NativeCostReport::filters(['view' => 'due', 'days' => 9999]);
        $this->assertSame(['view' => 'due', 'days' => 730], $filters);
        $this->assertSame(NativeCost::DECISIONS, array_keys(NativeCostReport::decisions()));
        $this->assertCount(4, NativeCostReport::rules());
    }
}
