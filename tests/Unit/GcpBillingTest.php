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

use GlpiPlugin\Finops\Gcp\BillingLines;
use GlpiPlugin\Finops\Gcp\BillingQuery;
use GlpiPlugin\Finops\Gcp\BillingTable;
use GlpiPlugin\Finops\Import\CsvCostParser;
use GlpiPlugin\Finops\Tests\Fake\FakeBigQuery;
use PHPUnit\Framework\TestCase;

final class GcpBillingTest extends TestCase
{
    /**
     * @param list<array<string, string|null>> $rows
     * @return array{rows: list<array<string, string>>, rejected: int, errors: list<array{line: int, code: string}>}
     */
    private static function lines(array $rows): array
    {
        $lines = new BillingLines();
        foreach ($rows as $number => $row) {
            $lines->add(array_map('strval', $row), $number + 1);
        }

        return $lines->result();
    }

    private static function table(string $name): BillingTable
    {
        return BillingTable::parse($name) ?? throw new \LogicException($name);
    }

    public function testTheQueryAlwaysFiltersThePartitionsAndReadsWholeInvoiceMonths(): void
    {
        $sql = BillingQuery::sql(self::table(FakeBigQuery::TABLE), '2026-08');
        $this->assertStringContainsString('FROM `' . FakeBigQuery::TABLE . '`', $sql);
        $this->assertStringContainsString("WHERE _PARTITIONTIME >= TIMESTAMP('2026-07-25')", $sql);
        $this->assertStringContainsString("invoice.month >= '202608'", $sql);
        $this->assertStringContainsString('UNNEST(credits)', $sql);
        $this->assertStringNotContainsString('resource.', $sql);

        $detailed = BillingQuery::sql(self::table(FakeBigQuery::DETAILED), '2026-08');
        foreach (BillingLines::RESOURCE_COLUMNS as $column) {
            $this->assertStringContainsString('AS ' . $column, $detailed);
        }
        foreach (BillingLines::COLUMNS as $column) {
            $this->assertStringContainsString($column, $sql);
        }
        $this->assertSame('2026-08', BillingQuery::firstMonth('2026-09-04', 2));
        $this->assertSame('2025-12', BillingQuery::firstMonth('2026-01-31', 2));
        $this->expectException(\InvalidArgumentException::class);
        BillingQuery::sql(self::table(FakeBigQuery::TABLE), "2026-08' OR ''='");
    }

    public function testCreditsTaxesAndLateUsageKeepTheirInvoiceMonth(): void
    {
        $rows = self::lines(FakeBigQuery::month())['rows'];
        $this->assertSame(
            [
                ['2026-09-02', '2026-09', 'site-web', 'Compute Engine', 'site-web', '12.500000'],
                ['2026-09-02', '2026-09', 'site-web', 'Compute Engine', 'site-web', '-2.500000'],
                ['2026-08-31', '2026-09', 'site-web', 'Cloud Storage', 'site-web', '0.750000'],
                ['2026-09-02', '2026-09', FakeBigQuery::BILLING_ACCOUNT, 'Invoice', '', '2.150000'],
            ],
            array_map(static fn (array $r): array => [$r['usage_date'], $r['usage_month'], $r['account'],
                $r['service'], $r['resource'], $r['cost']], $rows)
        );
        $this->assertSame(
            ['env' => 'prod', 'gcp:credit_type' => 'SUSTAINED_USAGE_DISCOUNT', 'gcp:project_name' => 'Site web',
                'team' => 'web'],
            json_decode($rows[1]['tags'], true)
        );
        $this->assertSame(['gcp:cost_type' => 'tax'], json_decode($rows[3]['tags'], true));
        $this->assertSame(['gcp'], array_values(array_unique(array_column($rows, 'provider'))));
    }

    public function testTheKeyIgnoresTheAmountAndTheOrderOfTheLabels(): void
    {
        $keys = array_column(self::lines([
            FakeBigQuery::row(),
            FakeBigQuery::row(['currency' => 'USD']),
            FakeBigQuery::row(['invoice_month' => '202610']),
            FakeBigQuery::row(['adjustment_type' => 'USAGE_CORRECTION']),
        ])['rows'], 'source_key');
        $this->assertCount(4, array_unique($keys));

        $same = self::lines([
            FakeBigQuery::row(['amount' => '3']),
            FakeBigQuery::row(['amount' => '-1e-1', 'project_name' => 'Nouveau nom',
                'labels' => '[{"key":"env","value":"prod"},{"key":"team","value":"web"}]']),
        ])['rows'];
        $this->assertCount(1, $same);
        $this->assertSame([$keys[0], '2.900000'], [$same[0]['source_key'], $same[0]['cost']]);
    }

    public function testADetailedLineNamesItsResource(): void
    {
        $global = '//compute.googleapis.com/projects/1/zones/europe-west1-b/instance/42';
        $detail = ['resource_name' => 'projects/1/instances/web-01', 'resource_global_name' => $global];
        [$full, $named] = self::lines([
            FakeBigQuery::row($detail),
            FakeBigQuery::row(['resource_global_name' => ''] + $detail),
        ])['rows'];
        $this->assertSame([$global, $detail['resource_name']], [$full['resource'], $named['resource']]);
        $this->assertStringContainsString('"gcp:resource_name":"web-01"', $full['tags']);
    }

    public function testUnreadableRowsAreRejectedWithTheirLine(): void
    {
        $result = self::lines([
            FakeBigQuery::row(['usage_date' => '2026-13-01']),
            FakeBigQuery::row(['invoice_month' => '2026-09']),
            FakeBigQuery::row(['currency' => 'euro']),
            FakeBigQuery::row(['amount' => 'x']),
            FakeBigQuery::row(['labels' => 'illisible']),
        ]);
        $this->assertSame(
            [[1, 'date'], [2, 'date'], [3, 'currency'], [4, 'cost']],
            array_map(static fn (array $e): array => [$e['line'], $e['code']], $result['errors'])
        );
        $this->assertSame([4, 1], [$result['rejected'], count($result['rows'])]);
    }

    public function testTheSavedCsvGivesTheSameLinesAsTheApi(): void
    {
        $rows = FakeBigQuery::month();
        $parsed = (new CsvCostParser())->parseString("\xEF\xBB\xBF" . FakeBigQuery::csv($rows) . "\n");
        $this->assertSame(
            [null, CsvCostParser::FORMAT_GCP, BillingLines::KIND_STANDARD, 0],
            [$parsed['fatal'], $parsed['format'], $parsed['variant'], $parsed['rejected']]
        );
        $this->assertSame(
            array_column(self::lines($rows)['rows'], 'source_key'),
            array_column($parsed['rows'], 'source_key')
        );

        $detailed = FakeBigQuery::csv([
            FakeBigQuery::row(['resource_name' => 'vm', 'resource_global_name' => '//vm']),
        ]);
        $this->assertSame(BillingLines::KIND_DETAILED, (new CsvCostParser())->parseString($detailed)['variant']);
    }
}
