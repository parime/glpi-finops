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

use GlpiPlugin\Finops\Carbon\FactorCsv;
use GlpiPlugin\Finops\Carbon\ProviderFile;
use GlpiPlugin\Finops\Carbon\Providers;
use GlpiPlugin\Finops\Import\CsvCostParser;
use PHPUnit\Framework\TestCase;

/**
 * Carbon files of the providers and factor sets (issue #21): documented formats only, anything else refused.
 * The samples follow the documentation cited in ProviderFile, with fictitious accounts.
 */
final class CarbonFilesTest extends TestCase
{
    private static function sample(string $name): string
    {
        return (string) file_get_contents(__DIR__ . '/../fixtures/' . $name);
    }

    public function testAwsTonsBecomeKilograms(): void
    {
        $parsed = ProviderFile::parse(self::sample('aws-carbon-emissions-sample.csv'));
        $this->assertNull($parsed['fatal']);
        $this->assertSame([], $parsed['errors']);
        $this->assertSame(ProviderFile::AWS, $parsed['format']);
        [$compute, $storage, $global] = $parsed['rows'];
        $this->assertSame(
            ['2018-01', 'aws', '111122223333', 'AmazonEC2', 'eu-west-3', 4.5, 12.5, 'v3.0.0'],
            [
                $compute['usage_month'], $compute['provider'], $compute['account'], $compute['service'],
                $compute['region'], $compute['kg_market'], $compute['kg_location'], $compute['model_version'],
            ]
        );
        $this->assertSame([0.1, 0.25], [$storage['kg_market'], $storage['kg_location']]);
        $this->assertSame(['Global', null, 1.0], [$global['region'], $global['kg_market'], $global['kg_location']]);
    }

    public function testAwsRefusals(): void
    {
        $sample = self::sample('aws-carbon-emissions-sample.csv');
        $old = ProviderFile::parse(str_replace('total_scope_3_mbm_emissions_value', 'other', $sample));
        $this->assertSame(CsvCostParser::E_COLUMNS, $old['fatal'], 'Without scope 3, totals are not comparable');
        $this->assertSame(['total_scope_3_mbm_emissions_value'], $old['missing']);

        $two = str_replace('v3.0.0,111122223333,AmazonS3', 'v2.0.0,111122223333,AmazonS3', $sample);
        $mixed = ProviderFile::parse($two);
        $this->assertSame(ProviderFile::E_MODELS, $mixed['fatal']);

        $cases = [
            ProviderFile::E_UNIT    => ['MTCO2e,0.0125', 'kg,0.0125'],
            ProviderFile::E_VALUE   => ['MTCO2e,0.0125', 'MTCO2e,-1'],
            ProviderFile::E_PERIOD  => ['2018-02-01 00:00:00Z,2018-01-01', '2018-04-01 00:00:00Z,2018-01-01'],
            ProviderFile::E_ACCOUNT => ['111122223333,2018-02-01', ',2018-02-01'],
        ];
        foreach ($cases as $code => [$from, $to]) {
            $parsed = ProviderFile::parse(str_replace($from, $to, $sample));
            $this->assertSame($code, $parsed['errors'][0]['code'] ?? '', $from);
            $this->assertSame(2, $parsed['errors'][0]['line']);
        }
    }

    public function testGoogleTableAndPublishedQueryGiveTheSameLine(): void
    {
        $table = ProviderFile::parse(self::sample('gcp-carbon-footprint-sample.jsonl'));
        $query = ProviderFile::parse(self::sample('gcp-carbon-query-sample.csv'));
        $this->assertSame([ProviderFile::GCP, ProviderFile::GCP], [$table['format'], $query['format']]);
        $this->assertCount(2, $table['rows']);
        $this->assertSame(['my-project', 'Cloud Run', 'us-central1', 1102.6, 1396.8, '1'], [
            $table['rows'][0]['account'], $table['rows'][0]['service'], $table['rows'][0]['region'],
            $table['rows'][0]['kg_market'], $table['rows'][0]['kg_location'], $table['rows'][0]['model_version'],
        ]);
        $this->assertSame(['007GD7-15C0E6-BDE6B3', 'global'], [
            $table['rows'][1]['account'], $table['rows'][1]['region'],
        ]);
        $this->assertSame($table['rows'][0]['source_key'], $query['rows'][0]['source_key']);
        $this->assertNull($query['rows'][0]['kg_market'], 'The published query has no market-based column');
        $json = (string) json_encode([array_combine(
            str_getcsv(explode("\n", self::sample('gcp-carbon-query-sample.csv'))[0], ',', '"', ''),
            str_getcsv(explode("\n", self::sample('gcp-carbon-query-sample.csv'))[1], ',', '"', '')
        )]);
        $this->assertSame($query['rows'][0]['source_key'], ProviderFile::parse($json)['rows'][0]['source_key']);
    }

    public function testAzureNeedsItsMonthAndScopes(): void
    {
        $sample = self::sample('azure-carbon-resource-sample.json');
        $this->assertSame(ProviderFile::E_MONTH, ProviderFile::parse($sample)['fatal']);
        $this->assertSame(ProviderFile::E_MONTH, ProviderFile::parse($sample, '2018-13', true)['fatal']);
        $this->assertSame(ProviderFile::E_SCOPES, ProviderFile::parse($sample, '2018-01')['fatal']);

        $parsed = ProviderFile::parse($sample, '2018-01', true);
        $this->assertSame(ProviderFile::AZURE, $parsed['format']);
        $this->assertCount(2, $parsed['rows']);
        $this->assertSame(['2018-01', 'eastus', 0.1, null], [
            $parsed['rows'][0]['usage_month'], $parsed['rows'][0]['region'], $parsed['rows'][0]['kg_market'],
            $parsed['rows'][0]['kg_location'],
        ]);
        $this->assertStringEndsWith('/rgname1', $parsed['rows'][0]['resource']);

        // Script of Microsoft: one object per line, appended twice when it runs twice.
        $lines = implode("\n", array_map('json_encode', json_decode($sample, true)['value'])) . "\n";
        $twice = ProviderFile::parse($lines . $lines, '2018-01', true);
        $this->assertSame([2, 0], [count($twice['rows']), $twice['rejected']]);
        $different = ProviderFile::parse($lines . str_replace(':2.5', ':3', $lines), '2018-01', true);
        $this->assertSame([['line' => 4, 'code' => ProviderFile::E_DUPLICATE]], $different['errors']);
    }

    public function testAzureRefusals(): void
    {
        $sample = self::sample('azure-carbon-resource-sample.json');
        $page = str_replace('"value": [', '"skipToken": "abc", "value": [', $sample);
        $this->assertSame(ProviderFile::E_PAGES, ProviderFile::parse($page, '2018-01', true)['fatal']);
        $location = '{"value":[{"dataType":"ItemDetailsData","latestMonthEmissions":0.1,"itemName":"east us"}]}';
        $this->assertSame(ProviderFile::E_REPORT, ProviderFile::parse($location, '2018-01', true)['fatal']);
    }

    public function testUnknownFilesAreRefused(): void
    {
        $this->assertSame(CsvCostParser::E_EMPTY, ProviderFile::parse(" \n")['fatal']);
        $this->assertSame(ProviderFile::E_FORMAT, ProviderFile::parse("date,provider,cost\n2018-01-01,aws,1")['fatal']);
        $this->assertSame(ProviderFile::E_FORMAT, ProviderFile::parse('{"a":1}')['fatal']);
        $this->assertSame(ProviderFile::E_FORMAT, ProviderFile::parse('{broken')['fatal']);
        $wide = str_repeat('a,', 70) . "b\n1";
        $this->assertSame(CsvCostParser::E_TOO_MANY_COLUMNS, ProviderFile::parse($wide)['fatal']);
        $broken = ProviderFile::parse(self::sample('gcp-carbon-footprint-sample.jsonl') . "{broken\n");
        $this->assertSame([['line' => 3, 'code' => ProviderFile::E_JSON]], $broken['errors']);
        $noDate = ProviderFile::parse('{"usage_month":"soon","billing_account_id":"x"}');
        $this->assertSame(ProviderFile::E_PERIOD, $noDate['errors'][0]['code']);
        $noValue = ProviderFile::parse('{"usage_month":"2018-01-01","billing_account_id":"x"}');
        $this->assertSame(ProviderFile::E_VALUE, $noValue['errors'][0]['code']);
    }

    public function testFactorFile(): void
    {
        $parsed = FactorCsv::parse("provider;service;region;currency;kg_per_unit\nAWS;;;usd;0,03\n*;;;EUR;0.05\n\n");
        $this->assertNull($parsed['fatal']);
        $this->assertSame([], $parsed['errors']);
        $this->assertSame(
            ['provider' => 'aws', 'service' => '', 'region' => '', 'currency' => 'USD', 'kg' => 0.03],
            $parsed['factors'][0]
        );
        $wrong = FactorCsv::parse(
            "provider,currency,kg_per_unit\n,EUR,1\naws,EURO,1\naws,EUR,-1\naws,EUR,1\nAWS,eur,2"
        );
        $this->assertSame([2, 3, 4, 6], $wrong['errors']);
        $this->assertSame(CsvCostParser::E_COLUMNS, FactorCsv::parse("provider,kg\naws,1")['fatal']);
        $this->assertSame(CsvCostParser::E_EMPTY, FactorCsv::parse('')['fatal']);
        $this->assertSame(
            CsvCostParser::E_TOO_MANY_LINES,
            FactorCsv::parse("provider,currency,kg_per_unit\n" . str_repeat("\n", FactorCsv::MAX_FACTORS + 1))['fatal']
        );
    }

    public function testMostPreciseFactorWins(): void
    {
        $factor = static fn (string $provider, string $service, string $region, string $currency, float $kg): array => [
            'provider' => $provider, 'service' => $service, 'region' => $region, 'currency' => $currency, 'kg' => $kg,
        ];
        $factors = [
            $factor('*', '', '', 'EUR', 1.0), $factor('azure', '', '', 'USD', 2.0),
            $factor('azure', '', 'West Europe', 'USD', 3.0), $factor('azure', 'Storage', '', 'USD', 4.0),
            $factor('azure', '', '', 'EUR', 5.0),
        ];
        $kg = static fn (string ...$cost): ?float => FactorCsv::best($factors, ...$cost)['kg'] ?? null;
        $this->assertSame(1.0, $kg('aws', 'x', '', 'EUR'));
        $this->assertSame(5.0, $kg('azure', 'x', '', 'EUR'));
        $this->assertSame(3.0, $kg('azure', 'x', 'westeurope', 'EUR'));
        $this->assertSame(4.0, $kg('azure', 'storage', 'westeurope', 'EUR'));
        $this->assertNull($kg('proxmox', '', '', 'EUR'), '"*" never covers the on-premises machines');
    }

    public function testProviderAndAccountNames(): void
    {
        $this->assertSame('aws', Providers::name('Amazon Web Services, Inc.'));
        $this->assertSame('azure', Providers::name('Microsoft'));
        $this->assertSame('gcp', Providers::name('Google Cloud'));
        $this->assertSame('scaleway', Providers::name('Scaleway'));
        $this->assertSame('abc-1', Providers::account('/subscriptions/ABC-1'));
        $this->assertSame('eu-west-3', Providers::region('aws', 'eu-west-3'));
    }
}
