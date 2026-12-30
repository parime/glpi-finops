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
use Entity;
use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Finops\ApplianceCost;
use GlpiPlugin\Finops\ClosedMonth;
use GlpiPlugin\Finops\Config;
use GlpiPlugin\Finops\CostReport;
use GlpiPlugin\Finops\ExchangeRate;
use GlpiPlugin\Finops\GrcBridge;
use GlpiPlugin\Finops\Import\CostImporter;
use GlpiPlugin\Finops\Import\CsvCostParser;
use GlpiPlugin\Finops\Install\CostTables;
use GlpiPlugin\Finops\Install\ExchangeRateTables;
use GlpiPlugin\Finops\Menu;
use GlpiPlugin\Finops\Tests\Fake\FakeBigQuery;
use PHPUnit\Framework\TestCase;
use Session;

/**
 * Monthly exchange rates (issue #25) in a real GLPI: off by default, rates of closed months locked, and
 * converted totals of the costs and of the applications. XTS and XXX are codes no other test uses.
 */
final class ExchangeRateTest extends TestCase
{
    private const TODAY = '2018-03-15';

    private int $entity;
    private int $appliance;

    /** @var array<string, string> */
    private array $config = [];

    /** @var array<string, mixed> */
    private array $profile = [];

    protected function setUp(): void
    {
        Session::changeActiveEntities(0, true);
        $this->config = Config::load();
        $this->profile = $_SESSION['glpiactiveprofile'];
        $this->entity = (int) (new Entity())->add(['name' => 'finops rates ' . uniqid(), 'entities_id' => 0]);
        $this->appliance = (int) (new Appliance())->add([
            'name' => 'finops rates ' . uniqid(), 'entities_id' => $this->entity,
        ]);
        $this->assertGreaterThan(0, $this->entity);
        $this->assertGreaterThan(0, $this->appliance);
        Session::changeActiveEntities(0, true);
        Config::save(['reference_currency' => 'xxx'] + $this->config);
    }

    protected function tearDown(): void
    {
        global $DB;

        $_SESSION['glpiactiveprofile'] = $this->profile;
        ClosedMonth::reopen([$this->entity], '2018-01');
        Session::changeActiveEntities(0, true);
        $DB->delete(ExchangeRateTables::RATES, ['reference_currency' => 'XXX']);
        $DB->delete(CostTables::LINES, ['entities_id' => $this->entity]);
        $DB->delete(CostTables::IMPORTS, ['entities_id' => $this->entity]);
        $DB->delete(CostTables::RESOURCES, ['entities_id' => $this->entity]);
        (new Appliance())->delete(['id' => $this->appliance], true);
        (new Entity())->delete(['id' => $this->entity], true);
        Config::save($this->config);
        $_SESSION['MESSAGE_AFTER_REDIRECT'] = [];
    }

    private function cost(string $month, string $currency, float $cost): void
    {
        global $DB;

        $resource = ['entities_id' => $this->entity, 'provider' => 'aws', 'resource' => 'rates'];
        $DB->updateOrInsert(
            CostTables::RESOURCES,
            ['itemtype' => 'Appliance', 'items_id' => $this->appliance],
            $resource
        );
        $DB->insert(CostTables::LINES, $resource + [
            'usage_month' => $month, 'usage_date' => $month . '-01', 'cost' => $cost, 'currency' => $currency,
            'source_key'  => hash('sha256', uniqid('', true)),
        ]);
    }

    public function testReferenceCurrencyIsOffByDefaultAndValidated(): void
    {
        $this->assertSame('', Config::DEFAULTS['reference_currency']);
        $this->assertSame('XXX', ExchangeRate::reference());
        Config::save(['reference_currency' => 'euro'] + $this->config);
        $this->assertSame('XXX', ExchangeRate::reference(), 'An unreadable code keeps the current one');
        Config::save(['reference_currency' => ' '] + $this->config);
        $this->assertSame('', ExchangeRate::reference());
        $this->assertNull(ExchangeRate::convert(['XTS' => ['2018-01' => 10.0]]));
        $this->assertSame(ExchangeRate::INVALID, ExchangeRate::save('2018-01', 'XTS', '2'));
        $this->assertSame([], ExchangeRate::missing(self::TODAY));
    }

    public function testRatesAreValidatedAndReplaced(): void
    {
        $wrong = [['2018-13', 'XTS', '2'], ['2018-01', 'XXX', '2'], ['2018-01', 'X', '2'], ['2018-01', 'XTS', '0']];
        foreach ($wrong as $bad) {
            $this->assertSame(ExchangeRate::INVALID, ExchangeRate::save(...$bad));
        }
        $this->assertSame(ExchangeRate::SAVED, ExchangeRate::save('2018-01', 'xts', '2,5'));
        $this->assertSame(ExchangeRate::SAVED, ExchangeRate::save('2018-01', 'XTS', '0.0000570001'));
        $rates = ExchangeRate::listing();
        $this->assertCount(1, $rates);
        $this->assertSame(['2018-01', 'XTS', '0.0000570001', false], [
            $rates[0]['month'], $rates[0]['currency'], $rates[0]['rate'], $rates[0]['closed'],
        ]);
        $this->assertSame(ExchangeRate::SAVED, ExchangeRate::delete($rates[0]['id']));
        $this->assertSame(ExchangeRate::INVALID, ExchangeRate::delete($rates[0]['id']));
    }

    public function testClosedMonthLocksItsRates(): void
    {
        ExchangeRate::save('2018-01', 'XTS', '2');
        ClosedMonth::close([$this->entity], '2018-01', 0, 0, '2018-03-01 00:00:00');
        $id = ExchangeRate::listing()[0]['id'];
        $this->assertTrue(ExchangeRate::listing()[0]['closed']);

        $this->assertSame(ExchangeRate::LOCKED, ExchangeRate::save('2018-01', 'XTS', '3'));
        $this->assertSame(ExchangeRate::SAVED, ExchangeRate::save('2018-01', 'XTS', '2.0'), 'Same rate: nothing to do');
        $this->assertSame(ExchangeRate::LOCKED, ExchangeRate::delete($id));
        // All or nothing: the open month is not written either.
        $this->assertSame(['2018-01'], ExchangeRate::saveAll([
            ['month' => '2018-02', 'currency' => 'XTS', 'rate' => '5.0000000000'],
            ['month' => '2018-01', 'currency' => 'XTS', 'rate' => '5.0000000000'],
        ]));
        $this->assertCount(1, ExchangeRate::listing());
        // A rate still missing can be added, then it is locked too.
        $this->assertSame(ExchangeRate::SAVED, ExchangeRate::save('2018-01', 'XDR', '4'));
        $this->assertSame(ExchangeRate::LOCKED, ExchangeRate::save('2018-01', 'XDR', '5'));

        ClosedMonth::reopen([$this->entity], '2018-01');
        $this->assertSame(ExchangeRate::SAVED, ExchangeRate::save('2018-01', 'XTS', '3'));
    }

    public function testRatesBelongToTheRootEntity(): void
    {
        $this->assertTrue(ExchangeRate::canManage());
        Session::changeActiveEntities($this->entity, false);
        $this->assertFalse(ExchangeRate::canManage());
        Session::changeActiveEntities(0, true);
        $_SESSION['glpiactiveprofile'][Menu::RIGHTNAME] = READ | CREATE;
        $this->assertTrue(ExchangeRate::canManage());
        $this->assertFalse(ExchangeRate::canManage(PURGE));
        $_SESSION['glpiactiveprofile'][Menu::RIGHTNAME] = READ;
        $this->assertFalse(ExchangeRate::canManage());
    }

    public function testConvertedTotalOfImportedCosts(): void
    {
        $this->cost('2018-01', 'XTS', 100.0);
        $this->cost('2018-02', 'XTS', 40.0);
        $this->cost('2018-02', 'XXX', 7.0);
        Session::changeActiveEntities($this->entity, false);
        $this->assertSame(['XTS' => ['2018-02', '2018-01']], ExchangeRate::missing(self::TODAY));
        ExchangeRate::save('2018-01', 'XTS', '0.5');
        $this->assertSame(['XTS' => ['2018-02']], ExchangeRate::missing(self::TODAY));

        $tables = CostReport::byProviderAndMonth();
        $this->assertSame(['XTS', 'XXX'], array_column($tables, 'currency'), 'Original amounts stay');
        $converted = ExchangeRate::convertTables($tables);
        $this->assertNotNull($converted);
        $this->assertSame(57.0, $converted['total']);
        $this->assertSame([['currency' => 'XTS', 'amount' => 40.0, 'months' => ['2018-02']]], $converted['missing']);

        $html = TemplateRenderer::getInstance()->render('@finops/_converted.html.twig', [
            'converted' => $converted, 'title' => 'Costs', 'rates_url' => '',
        ]);
        $this->assertStringContainsString('<bdi>1 XTS = 0.5 XXX</bdi>', $html);
        $this->assertStringContainsString('57.00 XXX', $html);
        $this->assertStringContainsString('40.00 XTS', $html);
    }

    /**
     * Lignes de Google Cloud (issue #5) : crédits et taxes compris, au taux du mois de la facture, et le total
     * suit un montant révisé.
     */
    public function testConvertedTotalOfGoogleCloudLines(): void
    {
        $total = function (array $rows): float {
            $parsed = (new CsvCostParser())->parseString(FakeBigQuery::csv($rows));
            (new CostImporter())->importFile($parsed, $this->entity, 'gcp.csv');
            $converted = ExchangeRate::convertTables(CostReport::byProviderAndMonth());
            $this->assertNotNull($converted);
            $this->assertSame([], $converted['missing'], 'taux du mois de la facture, pas du jour');

            return $converted['total'];
        };
        Session::changeActiveEntities(0, true);
        $this->assertSame(ExchangeRate::SAVED, ExchangeRate::save('2026-09', 'EUR', '2'));
        Session::changeActiveEntities($this->entity, false);
        $rows = FakeBigQuery::month();
        $sum = array_sum(array_map(floatval(...), array_column($rows, 'amount')));
        $this->assertSame(round(2 * $sum, 2), $total($rows));
        $rows[0]['amount'] = (string) ((float) $rows[0]['amount'] + 1);
        $this->assertSame(round(2 * $sum + 2, 2), $total($rows));
    }

    public function testConvertedTotalOfApplications(): void
    {
        $this->cost('2018-01', 'XTS', 100.0);
        $this->cost('2018-02', 'XXX', 7.0);
        ExchangeRate::save('2018-01', 'XTS', '0.5');
        Session::changeActiveEntities($this->entity, false);

        $grc = new GrcBridge();
        $page = ApplianceCost::page(self::TODAY, 12, '', $grc);
        $this->assertCount(2, $page['tables'], 'One table per currency stays');
        $this->assertSame(57.0, $page['converted']['total']['total']);
        $row = $page['converted']['rows'][0];
        $this->assertSame([57.0, []], [$row['total'], $row['missing']]);
        $this->assertSame(['XTS' => 100.0, 'XXX' => 7.0], $row['originals']);
        $this->assertStringContainsString('57.00 XXX', TemplateRenderer::getInstance()->render(
            '@finops/_converted_services.html.twig',
            ['converted' => $page['converted'], 'max_rows' => 500, 'rates_url' => '']
        ));

        $appliance = new Appliance();
        $appliance->getFromDB($this->appliance);
        $this->assertSame(57.0, ApplianceCost::tab($appliance, self::TODAY, $grc)['converted']['total']);

        Config::save(['reference_currency' => ''] + $this->config);
        $this->assertNull(ApplianceCost::page(self::TODAY, 12, '', $grc)['converted']);
        $this->assertNull(ApplianceCost::tab($appliance, self::TODAY, $grc)['converted']);
    }

    public function testRatesOnTheImportPage(): void
    {
        ExchangeRate::save('2018-01', 'XTS', '0.0000570001');
        $context = [
            'reference' => 'XXX', 'rates' => ExchangeRate::listing(), 'rates_missing' => ['XDR' => ['2018-02']],
            'rates_url' => 'exchangerate.php', 'rates_limit' => 1, 'rates_month' => '2018-02',
            'can_rate'  => true, 'can_delete_rate' => true,
        ];
        $html = TemplateRenderer::getInstance()->render('@finops/_exchange_rates.html.twig', $context);
        $this->assertStringContainsString('<bdi>1 XTS = 0.0000570001 XXX</bdi>', $html);
        $this->assertStringContainsString('name="purge"', $html);
        $this->assertStringContainsString('value="XDR"', $html);
        $html = TemplateRenderer::getInstance()->render('@finops/_exchange_rates.html.twig', [
            'can_rate' => false, 'can_delete_rate' => false,
        ] + $context);
        $this->assertStringNotContainsString('<form', $html);
    }
}
