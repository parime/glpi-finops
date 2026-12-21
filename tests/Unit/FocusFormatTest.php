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

namespace GlpiPlugin\Finops\Tests\Unit;

use GlpiPlugin\Finops\Import\CsvCostParser;
use GlpiPlugin\Finops\Import\FocusFormat;
use GlpiPlugin\Finops\Source\CostSource;
use GlpiPlugin\Finops\Source\FocusCsvSource;
use GlpiPlugin\Finops\Source\SourceRegistry;
use PHPUnit\Framework\TestCase;

/**
 * Import des exports au format FOCUS (issue #105), d'après la spécification officielle
 * https://focus.finops.org/focus-specification/ (version 1.0 et suivantes).
 *
 * tests/fixtures/focus-1.0-extract.csv : 6 lignes reprises sans modification de « FOCUS Sample
 * Data » (FinOps Foundation, FinOps Open Cost and Usage Specification), fichier
 * FOCUS-1.0/focus_sample.csv de https://github.com/FinOps-Open-Cost-and-Usage-Spec/FOCUS-Sample-Data,
 * données anonymisées par l'éditeur, licence CC BY 4.0 (https://creativecommons.org/licenses/by/4.0/).
 * Les autres données sont fictives.
 */
final class FocusFormatTest extends TestCase
{
    private const FIXTURE = __DIR__ . '/../fixtures/focus-1.0-extract.csv';

    /**
     * @return array{rows: list<array<string, string>>, errors: list<array{line: int, code: string}>,
     *     rejected: int, fatal: ?string, missing: list<string>, format: string,
     *     variant: string}
     */
    private function parse(string $content): array
    {
        return (new CsvCostParser('EUR', 1048576))->parseString($content);
    }

    public function testTheOfficialSampleExtractIsRecognisedAndRead(): void
    {
        $result = (new CsvCostParser('EUR', 1048576))->parseFile(self::FIXTURE);

        $this->assertNull($result['fatal']);
        $this->assertSame(CsvCostParser::FORMAT_FOCUS, $result['format']);
        $this->assertSame(0, $result['rejected']);
        $this->assertCount(6, $result['rows']);

        $first = $result['rows'][0];
        $this->assertSame('2024-09-18', $first['usage_date']);
        $this->assertSame('2024-09', $first['usage_month']);
        $this->assertSame('aws', $first['provider']);
        $this->assertSame('51738928782', $first['account']);
        $this->assertSame('Amazon Simple Queue Service', $first['service']);
        $this->assertSame('arn:ats:sqs:us-test-2:347410479675:mibelllmel-i-032l64f2065481b12', $first['resource']);
        $this->assertSame('0.000001', $first['cost']);
        $this->assertSame('USD', $first['currency']);
        // Tags = NULL : aucune étiquette.
        $this->assertSame('', $first['tags']);

        $tagged = $result['rows'][1];
        $this->assertSame(
            '{"application":"BrightLensMatrix","business_unit":"ViennaAI","environment":"dev"}',
            $tagged['tags']
        );
        $this->assertSame('0.000016', $tagged['cost']);
    }

    public function testBilledCostIsUsedNeverEffectiveCostAndEveryChargeCategoryIsKept(): void
    {
        $rows = (new CsvCostParser('EUR', 1048576))->parseFile(self::FIXTURE)['rows'];

        // Crédit AWS : BilledCost -2.6137, EffectiveCost -3 ; ResourceId et ResourceName nuls.
        $credit = $rows[2];
        $this->assertSame('-2.613700', $credit['cost']);
        $this->assertSame('', $credit['resource']);
        $this->assertSame('11353890204', $credit['account']);
        // Ajustement Oracle : BilledCost 0.192, EffectiveCost 0.
        $adjustment = $rows[5];
        $this->assertSame('oracle', $adjustment['provider']);
        $this->assertSame('0.192000', $adjustment['cost']);
        // Usage Microsoft : sous-compte = abonnement Azure.
        $this->assertSame('microsoft', $rows[4]['provider']);
        $this->assertSame('/subscriptions/64e355d7-997c-491d-b0c1-8414dccfcf42', $rows[4]['account']);

        $total = array_sum(array_map(static fn (array $row): float => (float) $row['cost'], $rows));
        $this->assertEqualsWithDelta(-2.409668, $total, 0.000001);
    }

    public function testReimportingTheSameFileGivesTheSameKeys(): void
    {
        $parser = new CsvCostParser('EUR', 1048576);
        $keys = static fn (array $result): array => array_column($result['rows'], 'source_key');

        $this->assertSame($keys($parser->parseFile(self::FIXTURE)), $keys($parser->parseFile(self::FIXTURE)));
    }

    public function testNullSubAccountFallsBackToTheBillingAccountAndScientificNotationIsRead(): void
    {
        $result = $this->parse(
            "BilledCost,BillingAccountId,BillingCurrency,ChargeCategory,ChargePeriodStart,ProviderName,"
            . "ResourceId,ResourceName,ServiceName,SubAccountId,Tags\n"
            . "1.5E-3,ba-demo-001,EUR,Tax,2026-03-01T00:00:00Z,\"Demo Cloud, Inc.\",NULL,vm-demo,Tax,NULL,NULL\n"
        );

        $this->assertNull($result['fatal']);
        $this->assertSame(CsvCostParser::FORMAT_FOCUS, $result['format']);
        $row = $result['rows'][0];
        $this->assertSame('2026-03-01', $row['usage_date']);
        $this->assertSame('demo cloud inc', $row['provider']);
        $this->assertSame('ba-demo-001', $row['account']);
        $this->assertSame('vm-demo', $row['resource']);
        $this->assertSame('0.001500', $row['cost']);
        $this->assertSame('EUR', $row['currency']);
    }

    public function testServiceProviderNameOfFocus13IsPreferredToTheDeprecatedProviderName(): void
    {
        $result = $this->parse(
            "BilledCost,BillingAccountId,BillingCurrency,ChargeCategory,ChargePeriodStart,ProviderName,"
            . "ServiceProviderName,ServiceName\n"
            . "10,ba-demo,USD,Usage,2026-04-02T00:00:00Z,Demo Marketplace,Demo Seller,Demo Service\n"
        );

        $this->assertSame('demo seller', $result['rows'][0]['provider']);
    }

    public function testExtensionColumnsBeyondTheCommonLimitAreAccepted(): void
    {
        $extra = implode(',', array_map(static fn (int $i): string => 'x_Demo' . $i, range(1, 80)));
        $header = 'BilledCost,BillingAccountId,BillingCurrency,ChargeCategory,ChargePeriodStart,ProviderName,' . $extra;
        $line = '2.5,ba-demo,USD,Usage,2026-05-01T00:00:00Z,Demo' . str_repeat(',x', 80);

        $result = $this->parse($header . "\n" . $line . "\n");
        $this->assertNull($result['fatal']);
        $this->assertSame('2.500000', $result['rows'][0]['cost']);

        // Le CSV commun garde sa limite de colonnes.
        $generic = $this->parse('date,provider,cost,' . $extra . "\n");
        $this->assertSame(CsvCostParser::E_TOO_MANY_COLUMNS, $generic['fatal']);
    }

    public function testNullBilledCostIsRejected(): void
    {
        $result = $this->parse(
            "BilledCost,BillingCurrency,ChargeCategory,ChargePeriodStart,ProviderName\n"
            . "NULL,USD,Usage,2026-05-01T00:00:00Z,Demo\n"
            . "1,USD,Usage,2026-05-01T00:00:00Z,Demo\n"
        );

        $this->assertSame(1, $result['rejected']);
        $this->assertSame([['line' => 2, 'code' => CsvCostParser::E_COST]], $result['errors']);
        $this->assertCount(1, $result['rows']);
    }

    public function testDetectionNeedsTheMandatoryColumnsWithTheirExactNames(): void
    {
        $this->assertTrue(FocusFormat::detect(
            ['BilledCost', 'BillingCurrency', 'ChargeCategory', 'ChargePeriodStart', 'ProviderName']
        ));
        // Sans BilledCost (EffectiveCost seul) : pas du FOCUS, et le CSV commun ne devine rien.
        $this->assertFalse(FocusFormat::detect(
            ['EffectiveCost', 'BillingCurrency', 'ChargeCategory', 'ChargePeriodStart', 'ProviderName']
        ));
        $this->assertFalse(FocusFormat::detect(
            ['billedcost', 'billingcurrency', 'chargecategory', 'chargeperiodstart', 'providername']
        ));
        $result = $this->parse(
            "EffectiveCost,BillingCurrency,ChargeCategory,ChargePeriodStart,ProviderName\n"
            . "1,USD,Usage,2026-05-01T00:00:00Z,Demo\n"
        );
        $this->assertSame(CsvCostParser::E_COLUMNS, $result['fatal']);
    }

    public function testTheCommonCsvIsUnchanged(): void
    {
        $result = $this->parse("date,provider,cost,currency\n2026-10-01,AWS,NULL,USD\n2026-10-02,aws,3,USD\n");

        $this->assertSame(CsvCostParser::FORMAT_CSV, $result['format']);
        $this->assertSame(1, $result['rejected']);
        $this->assertSame('3.000000', $result['rows'][0]['cost']);
    }

    public function testTheFocusSourceIsDiscovered(): void
    {
        $source = SourceRegistry::get(CsvCostParser::FORMAT_FOCUS);
        $this->assertInstanceOf(FocusCsvSource::class, $source);
        $this->assertTrue($source->isAvailable());
        $this->assertSame(CostSource::KIND_FILE, $source->kind());
    }
}
