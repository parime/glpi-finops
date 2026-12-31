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
use Entity;
use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Finops\Carbon\CarbonMath;
use GlpiPlugin\Finops\Carbon\CarbonReport;
use GlpiPlugin\Finops\Carbon\FactorSets;
use GlpiPlugin\Finops\Carbon\ProviderFile;
use GlpiPlugin\Finops\CarbonImport;
use GlpiPlugin\Finops\ClosedMonth;
use GlpiPlugin\Finops\Config;
use GlpiPlugin\Finops\DependencyMath;
use GlpiPlugin\Finops\ExchangeRate;
use GlpiPlugin\Finops\Install\CarbonTables;
use GlpiPlugin\Finops\Install\CostTables;
use GlpiPlugin\Finops\Install\ExchangeRateTables;
use GlpiPlugin\Finops\Menu;
use PHPUnit\Framework\TestCase;
use Session;

/**
 * Carbon footprint (issue #21) in a real GLPI: off by default, imports without duplicates, closed months
 * untouched, entities and applications of others never shown. Two sibling entities, year 2018.
 */
final class CarbonTest extends TestCase
{
    private const TODAY = '2018-02-15';
    private const FILTERS = ['months' => 1, 'group' => 'provider', 'method' => CarbonMath::MARKET];

    private int $entity;
    private int $other;

    /** @var list<CommonDBTM> */
    private array $created = [];

    /** @var array<string, string> */
    private array $config = [];

    /** @var array<string, mixed> */
    private array $profile = [];

    protected function setUp(): void
    {
        Session::changeActiveEntities(0, true);
        $this->config = Config::load();
        $this->profile = $_SESSION['glpiactiveprofile'];
        $this->entity = $this->add(new Entity(), ['name' => 'finops carbon ' . uniqid(), 'entities_id' => 0]);
        $this->other = $this->add(new Entity(), ['name' => 'finops carbon ' . uniqid(), 'entities_id' => 0]);
        Session::changeActiveEntities(0, true);
        Config::save(['reference_currency' => 'EUR'] + $this->config);
        $this->assertTrue(Config::saveCarbon(['carbon_enabled' => 1, 'carbon_factor_set' => FactorSets::BUILTIN]));
        Session::changeActiveEntities($this->entity, false);
    }

    protected function tearDown(): void
    {
        global $DB;

        $_SESSION['glpiactiveprofile'] = $this->profile;
        Session::changeActiveEntities(0, true);
        ClosedMonth::reopen([$this->entity, $this->other], '2018-01');
        Config::saveCarbon(['carbon_enabled' => 0]);
        Config::saveCarbon($this->config);
        Config::save($this->config);
        $entities = ['entities_id' => [$this->entity, $this->other]];
        foreach (
            [
                CarbonTables::EMISSIONS, CarbonTables::IMPORTS, CostTables::LINES, CostTables::RESOURCES,
            ] as $table
        ) {
            $DB->delete($table, $entities);
        }
        $DB->delete(ExchangeRateTables::RATES, ['usage_month' => '2018-01', 'reference_currency' => 'EUR']);
        foreach (FactorSets::all() as $id => $set) {
            if (str_starts_with($set['name'], 'finops carbon ')) {
                FactorSets::delete($id);
            }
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

    /**
     * @param array<string, mixed> $values
     */
    private function cost(array $values): void
    {
        global $DB;

        $DB->insert(CostTables::LINES, $values + [
            'entities_id' => $this->entity, 'provider' => 'aws', 'account' => '111122223333', 'service' => 'AmazonEC2',
            'region'      => 'eu-west-3', 'resource' => 'i-1', 'usage_month' => '2018-01',
            'usage_date'  => '2018-01-01', 'cost' => 100.0, 'currency' => 'EUR',
            'source_key'  => hash('sha256', uniqid('', true)),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function aws(string $version = 'v3.0.0', string $kilos = '0.0045'): array
    {
        $sample = (string) file_get_contents(__DIR__ . '/../fixtures/aws-carbon-emissions-sample.csv');

        return ProviderFile::parse(str_replace(['v3.0.0', '0.0045'], [$version, $kilos], $sample));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function lines(): array
    {
        return getAllDataFromTable(CarbonTables::EMISSIONS, ['entities_id' => $this->entity]);
    }

    /**
     * @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    private static function page(array $filters = []): array
    {
        return CarbonReport::page(array_merge(self::FILTERS, $filters), self::TODAY);
    }

    public function testOffByDefaultWithoutAnyEstimate(): void
    {
        $this->assertSame('0', Config::DEFAULTS['carbon_enabled']);
        $this->assertSame('', Config::DEFAULTS['carbon_factor_set']);
        $this->assertFalse(Config::saveCarbon(['carbon_enabled' => 1, 'carbon_factor_set' => 'set-999999']));
        $this->assertSame(FactorSets::BUILTIN, FactorSets::current(), 'An unknown set changes nothing');
        Config::saveCarbon([]);
        $this->assertFalse(FactorSets::isEnabled());
        $html = TemplateRenderer::getInstance()->render('@finops/carbon.html.twig', [
            'tabs' => [], 'enabled' => false, 'config_url' => '/config',
        ]);
        $this->assertStringNotContainsString('finops-carbon-table', $html);
    }

    public function testImportCorrectsWithoutDuplicates(): void
    {
        $first = CarbonImport::import(self::aws(), $this->entity, 'a.csv');
        $this->assertSame([3, 0, 0], [$first['created'], $first['updated'], $first['known']]);
        $again = CarbonImport::import(self::aws(), $this->entity, 'a.csv');
        $this->assertSame([0, 0, 3], [$again['created'], $again['updated'], $again['known']]);

        $revised = CarbonImport::import(self::aws('v3.0.0', '0.006'), $this->entity, 'b.csv');
        $this->assertSame([0, 1, 2], [$revised['created'], $revised['updated'], $revised['known']]);
        $this->assertContains('6.000000', array_column($this->lines(), 'kg_market'));

        $older = CarbonImport::import(self::aws('v2.0.0', '0.009'), $this->entity, 'old.csv');
        $this->assertSame([0, 0, 3], [$older['created'], $older['updated'], $older['older']]);

        // A newer method replaces the month of the account, lines that disappeared included.
        $newer = self::aws('v10.0.0');
        array_pop($newer['rows']);
        $result = CarbonImport::import($newer, $this->entity, 'new.csv');
        $this->assertSame([0, 2, 1], [$result['created'], $result['updated'], $result['removed']]);
        $this->assertSame(['v10.0.0', 'v10.0.0'], array_column($this->lines(), 'model_version'));
    }

    public function testGoogleQueryKeepsTheMarketFigure(): void
    {
        $read = static fn (string $name): array => ProviderFile::parse(
            (string) file_get_contents(__DIR__ . '/../fixtures/' . $name)
        );
        CarbonImport::import($read('gcp-carbon-footprint-sample.jsonl'), $this->entity, 'table.jsonl');
        $result = CarbonImport::import($read('gcp-carbon-query-sample.csv'), $this->entity, 'query.csv');
        $this->assertSame([0, 0, 1], [$result['created'], $result['updated'], $result['known']]);
        $this->assertContains('1102.600000', array_column($this->lines(), 'kg_market'));
    }

    public function testClosedMonthIsUntouched(): void
    {
        $this->cost(['provider' => 'scaleway', 'account' => 'S', 'currency' => 'USD']);
        $import = CarbonImport::import(self::aws(), $this->entity, 'a.csv')['import'];
        ClosedMonth::close([$this->entity], '2018-01', 0, 0, '2018-02-10 00:00:00');
        $result = CarbonImport::import(self::aws('v9.0.0', '9'), $this->entity, 'b.csv');
        $this->assertSame([0, 0, 0, 3], [
            $result['created'], $result['updated'], $result['removed'], $result['frozen'],
        ]);
        $this->assertNotContains('v9.0.0', array_column($this->lines(), 'model_version'));
        $journal = new CarbonImport();
        $this->assertFalse($journal->can($import, PURGE), 'Its month is closed');

        // The estimate keeps the set in use at the closing.
        Config::saveCarbon(['carbon_enabled' => 1, 'carbon_factor_set' => '']);
        $this->assertEqualsWithDelta(9.3, self::page()['summary']['estimate_kg'], 0.0001);
        ClosedMonth::reopen([$this->entity], '2018-01');
        $this->assertNull(self::page()['summary']['estimate_kg']);

        $this->assertTrue($journal->can($import, PURGE));
        $this->assertTrue($journal->delete(['id' => $import], true));
        $this->assertSame([], $this->lines());
    }

    public function testRightsOnTheJournal(): void
    {
        $import = CarbonImport::import(self::aws(), $this->entity, 'mine.csv')['import'];
        CarbonImport::import(self::aws(), $this->other, 'theirs.csv');
        $this->assertSame(['mine.csv'], array_column(CarbonImport::recent(), 'filename'));
        Session::changeActiveEntities($this->other, false);
        $this->assertSame(['theirs.csv'], array_column(CarbonImport::recent(), 'filename'));
        $this->assertFalse((new CarbonImport())->can($import, PURGE), 'Import of another entity');
        Session::changeActiveEntities($this->entity, false);
        $_SESSION['glpiactiveprofile'][Menu::RIGHTNAME] = READ;
        $this->assertFalse((new CarbonImport())->can($import, PURGE));
        $this->assertFalse(CarbonImport::canCreate());
        $this->assertFalse(CarbonImport::canUpdate());
    }

    public function testCostAndCarbonOfTheSessionOnly(): void
    {
        $this->cost([]);
        $this->cost(['provider' => 'scaleway', 'account' => 'S', 'cost' => 300.0, 'currency' => 'EUR']);
        $this->cost(['entities_id' => $this->other, 'provider' => 'secret-cloud', 'cost' => 999.0]);
        CarbonImport::import(self::aws(), $this->entity, 'a.csv');
        CarbonImport::import(self::aws('v3.0.0', '5'), $this->other, 'b.csv');

        $page = self::page();
        $rows = array_column($page['rows'], null, 'key');
        $this->assertEqualsCanonicalizing(['aws', 'scaleway'], array_map('strval', array_keys($rows)));
        $this->assertEqualsWithDelta(4.6, $rows['aws']['provider_kg'], 0.0001);
        $this->assertNull($rows['aws']['estimate_kg']);
        $this->assertSame([CarbonMath::R_RATE], array_keys($page['gaps']), 'No rate from the dollar yet');
        $this->assertSame(['provider' => 25.0, 'estimate' => 0.0, 'none' => 75.0], $page['shares']['EUR']);

        ExchangeRate::save('2018-01', 'USD', '0.5');
        $page = self::page();
        // 300 EUR = 600 USD, at 0.093 kg per USD.
        $this->assertEqualsWithDelta(55.8, $page['summary']['estimate_kg'], 0.0001);
        $this->assertSame([], $page['gaps']);
        $this->assertSame([FactorSets::BUILTIN], array_column($page['sets'], 'id'));
        $this->assertSame(['aws'], array_column($page['perimeter'], 'provider'));
        $this->assertTrue($page['perimeter'][0]['market']);
        $this->assertEqualsWithDelta(
            13.75,
            self::page(['method' => CarbonMath::LOCATION])['summary']['provider_kg'],
            0.0001
        );
    }

    public function testApplicationsOfOthersAreNotNamed(): void
    {
        global $DB;

        $mine = $this->add(new Appliance(), ['name' => 'Payroll carbon', 'entities_id' => $this->entity]);
        $theirs = $this->add(new Appliance(), ['name' => 'Hidden carbon', 'entities_id' => $this->other]);
        $computer = $this->add(new Computer(), ['name' => 'carbon-1', 'entities_id' => $this->entity]);
        $hidden = $this->add(new Computer(), ['name' => 'carbon-2', 'entities_id' => $this->other]);
        foreach ([[$mine, $computer], [$theirs, $computer], [$mine, $hidden]] as [$appliance, $id]) {
            $this->add(new Appliance_Item(), [
                'appliances_id' => $appliance, 'itemtype' => Computer::class, 'items_id' => $id,
            ]);
        }
        $links = [
            'i-1' => [Computer::class, $computer], 'i-2' => [Computer::class, $hidden],
            'i-3' => [Appliance::class, $mine],
        ];
        foreach ($links as $resource => [$itemtype, $id]) {
            $DB->insert(CostTables::RESOURCES, [
                'entities_id' => $this->entity, 'provider' => 'scaleway', 'resource' => $resource,
                'itemtype'    => $itemtype, 'items_id' => $id,
            ]);
            $this->cost(['provider' => 'scaleway', 'account' => 'S', 'resource' => $resource, 'currency' => 'USD']);
        }
        Session::changeActiveEntities($this->entity, false);

        $page = self::page(['group' => CarbonMath::APPLICATION]);
        $rows = array_column($page['rows'], null, 'label');
        $this->assertEqualsCanonicalizing(['Payroll carbon', ''], array_keys($rows));
        // Half of i-1 and all of i-3; the rest stays in the total, without a name.
        $this->assertEqualsWithDelta(150.0, $rows['Payroll carbon']['costs']['USD'], 0.0001);
        $this->assertEqualsWithDelta(150.0, $rows['']['costs']['USD'], 0.0001);
        $this->assertEqualsWithDelta(27.9, $page['totals']['estimate_kg'], 0.0001);
        $csv = CarbonReport::csv($page, ['group' => CarbonMath::APPLICATION] + self::FILTERS);
        $this->assertStringContainsString('Payroll carbon', $csv);
        $this->assertStringNotContainsString('Hidden carbon', $csv);
    }

    public function testExportNeutralizesFormulas(): void
    {
        $this->cost(['provider' => 'scaleway', 'service' => '=HYPERLINK("x")', 'currency' => 'USD']);
        $page = self::page(['group' => 'service']);
        $csv = CarbonReport::csv($page, ['group' => 'service'] + self::FILTERS);
        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertStringContainsString('v1.3.0', $csv);
    }

    public function testFactorSets(): void
    {
        $set = [
            'name' => 'finops carbon set', 'version' => '1', 'published_on' => '2018-01-01',
            'source' => 'https://x.test', 'license' => 'CC0',
        ];
        $factors = [['provider' => 'aws', 'service' => '', 'region' => '', 'currency' => 'EUR', 'kg' => 0.05]];
        $this->assertSame(FactorSets::INVALID, FactorSets::save($set, []));
        $this->assertSame(FactorSets::INVALID, FactorSets::save(['license' => ''] + $set, $factors));
        $this->assertSame(FactorSets::INVALID, FactorSets::save(['published_on' => '2018-02-31'] + $set, $factors));
        $this->assertSame(FactorSets::SAVED, FactorSets::save($set, $factors));
        $this->assertSame(FactorSets::DUPLICATE, FactorSets::save($set, $factors));
        $id = (string) array_key_first(array_filter(
            FactorSets::all(),
            static fn (array $s): bool => $s['name'] === 'finops carbon set'
        ));
        $this->assertSame($factors, FactorSets::factors($id));

        Config::saveCarbon(['carbon_enabled' => 1, 'carbon_factor_set' => $id]);
        $this->cost([]);
        $this->assertEqualsWithDelta(5.0, self::page()['summary']['estimate_kg'], 0.0001);
        $this->assertSame(FactorSets::IN_USE, FactorSets::delete($id));
        ClosedMonth::close([$this->entity], '2018-01', 0, 0, '2018-02-10 00:00:00');
        Config::saveCarbon(['carbon_enabled' => 1, 'carbon_factor_set' => '']);
        $this->assertSame(FactorSets::IN_USE, FactorSets::delete($id), 'Kept by a closed month');
        ClosedMonth::reopen([$this->entity], '2018-01');
        $this->assertSame(FactorSets::SAVED, FactorSets::delete($id));
        $this->assertSame(FactorSets::INVALID, FactorSets::delete($id));
        $this->assertSame(FactorSets::INVALID, FactorSets::delete(FactorSets::BUILTIN));
        $this->assertSame([], FactorSets::factors($id));
    }

    public function testPagesRender(): void
    {
        $this->cost([]);
        $this->cost(['provider' => 'scaleway', 'account' => '<script>', 'service' => '<b>x</b>', 'currency' => 'USD']);
        $this->cost(['provider' => 'ovhcloud', 'account' => 'O']);
        CarbonImport::import(self::aws(), $this->entity, '<i>a</i>.csv');
        $common = ['tabs' => Menu::tabs(Menu::TAB_OVERVIEW), 'page_url' => '/page', 'import_url' => '/import'];
        foreach (array_keys(CarbonReport::groups()) as $group) {
            $filters = ['group' => $group] + self::FILTERS;
            $page = self::page($filters) + $common;
            $html = TemplateRenderer::getInstance()->render('@finops/carbon.html.twig', $page + [
                'enabled'    => true, 'filters' => $filters, 'periods' => DependencyMath::PERIODS,
                'groups'     => CarbonReport::groups(), 'methods' => CarbonReport::methods(),
                'reasons'    => CarbonReport::reasons(), 'max_rows' => 2, 'export_url' => '/export',
                'config_url' => '/config', 'rates_url' => '/rates',
            ]);
            $this->assertStringContainsString('finops-carbon-table', $html);
            $this->assertStringContainsString(FactorSets::BUILTIN_SOURCE, $html, 'Source of the estimate');
            $this->assertStringContainsString('v3.0.0', $html, 'Version of the provider method');
            $this->assertStringNotContainsString('<b>x</b>', $html);
        }
        $parsed = self::aws('v4.0.0');
        $preview = CarbonImport::plan($parsed['rows'], $this->entity) + [
            'format' => 'AWS', 'months' => ['2018-01'], 'month' => '', 'scopes' => false, 'rejected' => 1,
            'errors' => [['line' => 2, 'message' => '<b>x</b>']], 'entity_name' => 'E', 'filename' => 'f.csv',
            'token'  => 'abc',
        ];
        foreach ([$preview, null] as $value) {
            $html = TemplateRenderer::getInstance()->render('@finops/carbonimport.html.twig', $common + [
                'carbon_url' => '/carbon', 'preview' => $value, 'entity' => $this->entity, 'max_mb' => 5,
                'imports'    => CarbonImport::recent(), 'can_purge' => true,
            ]);
            $this->assertStringContainsString('&lt;i&gt;a&lt;/i&gt;.csv', $html);
            $this->assertStringNotContainsString('<b>x</b>', $html);
        }
    }

    public function testFiltersAndLabels(): void
    {
        $this->assertSame(['months' => 3, 'group' => 'month', 'method' => 'market'], CarbonReport::filters([]));
        $this->assertSame(
            ['months' => 12, 'group' => 'region', 'method' => 'location'],
            CarbonReport::filters(['months' => '7', 'group' => 'region', 'method' => 'location'])
        );
        $this->assertSame('month', CarbonReport::filters(['group' => ['x'], 'method' => 'x'])['group']);
        $class = new \ReflectionClass(CarbonMath::class);
        foreach ($class->getConstants() as $name => $value) {
            if (str_starts_with($name, 'R_')) {
                $this->assertArrayHasKey($value, CarbonReport::reasons());
            }
        }
        $codes = array_filter(
            (new \ReflectionClass(ProviderFile::class))->getConstants(),
            static fn (string $name): bool => str_starts_with($name, 'E_'),
            ARRAY_FILTER_USE_KEY
        );
        $labels = array_map(CarbonImport::errorLabel(...), $codes);
        $this->assertCount(count($codes), array_unique($labels));
        $this->assertStringContainsString(Menu::TAB_CARBON_IMPORT, CarbonImport::getFormURL());
        $this->assertNotSame('', CarbonImport::getTypeName(1) . CarbonImport::getIcon());
        $this->assertStringEndsWith('tab=general#finops-carbon', FactorSets::configUrl());
    }

    public function testUploadChecks(): void
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'finops');
        file_put_contents($path, "a,b\n1,2\n");
        $file = ['error' => UPLOAD_ERR_OK, 'name' => 'x.csv', 'size' => 8, 'tmp_name' => $path];
        $this->assertSame('', CarbonImport::uploadError($file));
        $this->assertSame('', CarbonImport::uploadError(['name' => 'x.JSONL.gz'] + $file));
        $bad = [
            null, ['error' => UPLOAD_ERR_NO_FILE], ['error' => UPLOAD_ERR_INI_SIZE], ['name' => 'x.php'] + $file,
            ['size' => PHP_INT_MAX] + $file,
        ];
        foreach ($bad as $entry) {
            $this->assertNotSame('', CarbonImport::uploadError($entry));
        }
        file_put_contents($path, "\x89PNG\r\n\x1a\n\0\0\0\rIHDR\0\0\0\1\0\0\0\1\x08\x06");
        $this->assertNotSame('', CarbonImport::uploadError($file));
        unlink($path);
    }
}
