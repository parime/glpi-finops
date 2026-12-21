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

use GlpiPlugin\Finops\Import\AzureCostFormat;
use GlpiPlugin\Finops\Import\CsvCostParser;
use GlpiPlugin\Finops\Source\AzureCostSource;
use GlpiPlugin\Finops\Source\CostSource;
use GlpiPlugin\Finops\Source\SourceRegistry;
use PHPUnit\Framework\TestCase;

/**
 * Import des exports Azure Cost Management « Cost and usage details » en CSV (issue #4), d'après la
 * documentation de Microsoft :
 * https://learn.microsoft.com/en-us/azure/cost-management-billing/automate/understand-usage-details-fields,
 * https://learn.microsoft.com/en-us/azure/cost-management-billing/dataset-schema/cost-usage-details-ea et
 * https://learn.microsoft.com/en-us/azure/cost-management-billing/dataset-schema/cost-usage-details-mca.
 *
 * tests/fixtures/azure-ea-actual-sample.csv (EA, coût réel) et azure-mca-amortized-sample.csv (MCA,
 * coût amorti) : fichiers fictifs construits d'après ces pages (noms de colonnes et valeurs de
 * ChargeType et PricingModel documentés), identifiants et noms inventés.
 */
final class AzureCostFormatTest extends TestCase
{
    private const EA_ACTUAL = __DIR__ . '/../fixtures/azure-ea-actual-sample.csv';
    private const MCA_AMORTIZED = __DIR__ . '/../fixtures/azure-mca-amortized-sample.csv';
    private const SUB = '11111111-1111-1111-1111-111111111111';

    /**
     * @return array{rows: list<array<string, string>>, errors: list<array{line: int, code: string}>,
     *     rejected: int, fatal: ?string, missing: list<string>, format: string,
     *     variant: string}
     */
    private function parse(string $content): array
    {
        return (new CsvCostParser('USD', 1048576))->parseString($content);
    }

    public function testTheEaActualCostExportIsRecognisedAndRead(): void
    {
        $result = (new CsvCostParser('USD', 1048576))->parseFile(self::EA_ACTUAL);

        $this->assertNull($result['fatal']);
        $this->assertSame(CsvCostParser::FORMAT_AZURE, $result['format']);
        // Achat de réservation : coût réel.
        $this->assertSame(AzureCostFormat::VARIANT_ACTUAL, $result['variant']);
        $this->assertSame(0, $result['rejected']);
        $this->assertCount(5, $result['rows']);

        $vm = $result['rows'][0];
        // 11/14/2026 : 14 ne peut être qu'un jour, les dates du fichier sont MM/JJ/AAAA.
        $this->assertSame('2026-11-14', $vm['usage_date']);
        $this->assertSame('azure', $vm['provider']);
        $this->assertSame(self::SUB, $vm['account']);
        $this->assertSame('Virtual Machines', $vm['service']);
        $this->assertStringEndsWith('/virtualMachines/vm-demo-01', $vm['resource']);
        $this->assertSame('12.345678', $vm['cost']);
        $this->assertSame('EUR', $vm['currency']);
        $this->assertSame('{"env":"prod","owner":"a.martin"}', $vm['tags']);

        // Achat : MeterCategory « unassigned », service tiré de ProductName.
        $purchase = $result['rows'][2];
        $this->assertSame('2026-11-01', $purchase['usage_date']);
        $this->assertSame('Reserved VM Instance, Standard_D2s_v5, EU West, 1 Year', $purchase['service']);
        $this->assertSame('150.000000', $purchase['cost']);

        // Arrondi : ni date ni abonnement, période et profil de facturation à la place.
        $rounding = $result['rows'][4];
        $this->assertSame('2026-11-01', $rounding['usage_date']);
        $this->assertSame('1234567', $rounding['account']);
        $this->assertSame('RoundingAdjustment', $rounding['service']);
        $this->assertSame('-0.000012', $rounding['cost']);

        $total = array_sum(array_map(static fn (array $row): float => (float) $row['cost'], $result['rows']));
        $this->assertEqualsWithDelta(163.545666, $total, 0.000001);
    }

    public function testTheMcaAmortizedCostExportIsRecognisedAndRead(): void
    {
        $result = (new CsvCostParser('USD', 1048576))->parseFile(self::MCA_AMORTIZED);

        $this->assertNull($result['fatal']);
        $this->assertSame(CsvCostParser::FORMAT_AZURE, $result['format']);
        // Heures inutilisées d'un plan d'économies : coût amorti.
        $this->assertSame(AzureCostFormat::VARIANT_AMORTIZED, $result['variant']);
        $this->assertCount(3, $result['rows']);
        // Noms en camelCase (MCA) lus comme en EA ; colonne Provider lue.
        $first = $result['rows'][0];
        $this->assertSame('2026-11-03', $first['usage_date']);
        $this->assertSame('azure', $first['provider']);
        $this->assertSame('0.084000', $first['cost']);
        $this->assertSame('EUR', $first['currency']);
        $this->assertSame('{"env":"prod"}', $first['tags']);
        $this->assertSame('Compute Savings Plan, 1 Year', $result['rows'][1]['service']);
        $this->assertSame('', $result['rows'][1]['resource']);
    }

    public function testDayFirstDatesAreDetectedAndAmbiguousDatesAreRejected(): void
    {
        $header = "Date,CostInBillingCurrency,ChargeType,BillingCurrencyCode\n";
        $dmy = $this->parse($header . "25/11/2026,1,Usage,EUR\n03/11/2026,2,Usage,EUR\n");
        $this->assertSame(['2026-11-25', '2026-11-03'], array_column($dmy['rows'], 'usage_date'));
        $this->assertSame('', $dmy['variant']);

        $mdy = $this->parse($header . "11/25/2026,1,Usage,EUR\n11/03/2026,2,Usage,EUR\n");
        $this->assertSame(['2026-11-25', '2026-11-03'], array_column($mdy['rows'], 'usage_date'));

        // Rien ne tranche : lignes rejetées plutôt que mal datées ; la date ISO reste lue.
        $ambiguous = $this->parse($header . "03/11/2026,1,Usage,EUR\n2026-11-04,2,Usage,EUR\n");
        $this->assertSame([['line' => 2, 'code' => CsvCostParser::E_DATE_ORDER]], $ambiguous['errors']);
        $this->assertSame('2026-11-04', $ambiguous['rows'][0]['usage_date']);
    }

    public function testProviderColumnAndTagsThatAreNotJsonAreIgnored(): void
    {
        $result = $this->parse(
            "date,costInBillingCurrency,chargeType,billingCurrency,provider,tags\n"
            . "2026-11-03,1,Usage,EUR,Microsoft 365,\"\"\"env\"\": \"\"dev\"\"\"\n"
        );

        $this->assertSame('microsoft 365', $result['rows'][0]['provider']);
        // Forme non documentée (sans accolades) : ignorée plutôt que mal lue.
        $this->assertSame('', $result['rows'][0]['tags']);
    }

    public function testDetectionAndColumnNamesWithSpacesOrAnotherCase(): void
    {
        $this->assertTrue(AzureCostFormat::detect(['Date', 'CostInBillingCurrency', 'ChargeType']));
        $this->assertTrue(AzureCostFormat::detect(['date', 'cost In Billing Currency', 'charge type']));
        // Sans CostInBillingCurrency : pas un export Azure ; le CSV commun garde sa reconnaissance.
        $this->assertFalse(AzureCostFormat::detect(['Date', 'Cost', 'ChargeType']));
        $result = $this->parse("date,provider,cost,chargetype\n2026-11-01,azure,1,Usage\n");
        $this->assertSame(CsvCostParser::FORMAT_CSV, $result['format']);

        // L'export FOCUS d'Azure reste lu par l'import FOCUS.
        $focus = $this->parse(
            "BilledCost,BillingCurrency,ChargeCategory,ChargePeriodStart,ProviderName,CostInBillingCurrency,Date,"
            . "ChargeType\n1,EUR,Usage,2026-11-01T00:00Z,Microsoft,1,2026-11-01,Usage\n"
        );
        $this->assertSame(CsvCostParser::FORMAT_FOCUS, $focus['format']);
    }

    public function testMoreColumnsThanTheCommonCsvAreAccepted(): void
    {
        $extra = implode(',', array_map(static fn (int $i): string => 'Extra' . $i, range(1, 70)));
        $result = $this->parse(
            'Date,CostInBillingCurrency,ChargeType,' . $extra . "\n2026-11-01,1,Usage" . str_repeat(',x', 70) . "\n"
        );
        $this->assertNull($result['fatal']);
        $this->assertCount(1, $result['rows']);
    }

    public function testTheAzureSourceIsDiscovered(): void
    {
        $source = SourceRegistry::get(CsvCostParser::FORMAT_AZURE);
        $this->assertInstanceOf(AzureCostSource::class, $source);
        $this->assertTrue($source->isAvailable());
        $this->assertSame(CostSource::KIND_FILE, $source->kind());
    }
}
