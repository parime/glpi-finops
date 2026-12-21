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

use GlpiPlugin\Finops\Import\AwsCurFormat;
use GlpiPlugin\Finops\Import\CsvCostParser;
use GlpiPlugin\Finops\Source\AwsCurSource;
use GlpiPlugin\Finops\Source\CostSource;
use GlpiPlugin\Finops\Source\SourceRegistry;
use PHPUnit\Framework\TestCase;

/**
 * Import des exports AWS Cost and Usage Report en CSV (issue #3), d'après la documentation d'AWS :
 * CUR historique https://docs.aws.amazon.com/cur/latest/userguide/data-dictionary.html et CUR 2.0
 * https://docs.aws.amazon.com/cur/latest/userguide/table-dictionary-cur2.html.
 *
 * tests/fixtures/aws-cur-legacy-sample.csv et aws-cur-2.0-sample.csv : fichiers fictifs construits
 * d'après ces pages (noms de colonnes et valeurs de lineItem/LineItemType documentés), comptes
 * d'exemple de la documentation AWS (111122223333, 444455556666), ressources inventées.
 */
final class AwsCurFormatTest extends TestCase
{
    private const LEGACY = __DIR__ . '/../fixtures/aws-cur-legacy-sample.csv';
    private const CUR2 = __DIR__ . '/../fixtures/aws-cur-2.0-sample.csv';

    /**
     * @return array{rows: list<array<string, string>>, errors: list<array{line: int, code: string}>,
     *     rejected: int, fatal: ?string, missing: list<string>, format: string,
     *     variant: string}
     */
    private function parse(string $content): array
    {
        return (new CsvCostParser('EUR', 1048576))->parseString($content);
    }

    public function testTheLegacyCurIsRecognisedAndRead(): void
    {
        $result = (new CsvCostParser('EUR', 1048576))->parseFile(self::LEGACY);

        $this->assertNull($result['fatal']);
        $this->assertSame(CsvCostParser::FORMAT_AWS_CUR, $result['format']);
        $this->assertSame(0, $result['rejected']);
        $this->assertCount(5, $result['rows']);

        $first = $result['rows'][0];
        $this->assertSame('2026-11-01', $first['usage_date']);
        $this->assertSame('2026-11', $first['usage_month']);
        $this->assertSame('aws', $first['provider']);
        // Compte qui a consommé (lineItem/UsageAccountId), pas le payeur.
        $this->assertSame('444455556666', $first['account']);
        // product/ProductName avant lineItem/ProductCode.
        $this->assertSame('Amazon Elastic Compute Cloud', $first['service']);
        $this->assertSame('i-0demo0000000001', $first['resource']);
        $this->assertSame('0.092800', $first['cost']);
        $this->assertSame('USD', $first['currency']);
        // Étiquettes : « user: » retiré, cellules vides ignorées.
        $this->assertSame('{"owner":"a.martin","purpose":"web"}', $first['tags']);
        // Étiquette créée par AWS : clé gardée entière.
        $this->assertSame(
            '{"aws:s3:BucketName":"demo-bucket-logs","owner":"b.durand"}',
            $result['rows'][1]['tags']
        );
        // Taxe : sans ressource ni étiquette.
        $this->assertSame('', $result['rows'][4]['resource']);
        $this->assertSame('', $result['rows'][4]['tags']);
    }

    public function testEveryLineItemTypeIsKeptSoTheTotalMatchesTheBill(): void
    {
        $rows = (new CsvCostParser('EUR', 1048576))->parseFile(self::LEGACY)['rows'];

        // SavingsPlanCoveredUsage annulé par SavingsPlanNegation.
        $this->assertSame('0.046400', $rows[2]['cost']);
        $this->assertSame('-0.046400', $rows[3]['cost']);
        $total = array_sum(array_map(static fn (array $row): float => (float) $row['cost'], $rows));
        $this->assertEqualsWithDelta(0.13214, $total, 0.000001);
    }

    public function testCur2IsRecognisedAndRead(): void
    {
        $result = (new CsvCostParser('EUR', 1048576))->parseFile(self::CUR2);

        $this->assertNull($result['fatal']);
        $this->assertSame(CsvCostParser::FORMAT_AWS_CUR, $result['format']);
        $this->assertCount(4, $result['rows']);
        $first = $result['rows'][0];
        $this->assertSame('2026-11-01', $first['usage_date']);
        $this->assertSame('aws', $first['provider']);
        $this->assertSame('444455556666', $first['account']);
        // line_item_product_code avant product_servicecode.
        $this->assertSame('AmazonEC2', $first['service']);
        $this->assertSame('i-0demo0000000001', $first['resource']);
        $this->assertSame('0.092800', $first['cost']);
        $this->assertSame('', $first['tags']);
        // Crédit négatif gardé.
        $this->assertSame('-0.050000', $result['rows'][2]['cost']);
    }

    public function testCur2DoubleInScientificNotationAndServiceCodeFallback(): void
    {
        $result = $this->parse(
            "line_item_usage_start_date,line_item_unblended_cost,line_item_line_item_type,"
            . "line_item_currency_code,product_servicecode\n"
            . "2026-11-03T00:00:00Z,1.15E-2,Usage,USD,AmazonS3\n"
        );

        $this->assertNull($result['fatal']);
        $row = $result['rows'][0];
        $this->assertSame('0.011500', $row['cost']);
        $this->assertSame('AmazonS3', $row['service']);
        $this->assertSame('', $row['account']);
    }

    public function testMissingCurrencyFallsBackToTheDefaultAndBadCostIsRejected(): void
    {
        $result = $this->parse(
            "lineItem/UsageStartDate,lineItem/UnblendedCost,lineItem/LineItemType\n"
            . "2026-11-01T00:00:00Z,abc,Usage\n"
            . "2026-11-01T00:00:00Z,2,Usage\n"
        );

        $this->assertSame([['line' => 2, 'code' => CsvCostParser::E_COST]], $result['errors']);
        $this->assertSame('EUR', $result['rows'][0]['currency']);
    }

    public function testDetectionNeedsTheExactDocumentedNames(): void
    {
        $this->assertTrue(AwsCurFormat::detect(
            ['lineItem/UsageStartDate', 'lineItem/UnblendedCost', 'lineItem/LineItemType']
        ));
        $this->assertTrue(AwsCurFormat::detect(
            ['line_item_usage_start_date', 'line_item_unblended_cost', 'line_item_line_item_type']
        ));
        // Formes mélangées ou casse différente : pas un CUR.
        $this->assertFalse(AwsCurFormat::detect(
            ['lineItem/UsageStartDate', 'line_item_unblended_cost', 'lineItem/LineItemType']
        ));
        $this->assertFalse(AwsCurFormat::detect(
            ['lineitem/usagestartdate', 'lineitem/unblendedcost', 'lineitem/lineitemtype']
        ));
        // Le CSV commun garde sa reconnaissance : « unblended_cost » seul n'en fait pas un CUR.
        $result = $this->parse("date,provider,unblended_cost\n2026-11-01,aws,1\n");
        $this->assertSame(CsvCostParser::FORMAT_CSV, $result['format']);
    }

    public function testManyTagColumnsAreAcceptedButBounded(): void
    {
        $extra = implode(',', array_map(static fn (int $i): string => 'resourceTags/user:t' . $i, range(1, 100)));
        $header = 'lineItem/UsageStartDate,lineItem/UnblendedCost,lineItem/LineItemType,' . $extra;
        $line = '2026-11-01T00:00:00Z,1,Usage' . str_repeat(',v', 100);

        $result = $this->parse($header . "\n" . $line . "\n");
        $this->assertNull($result['fatal']);
        $this->assertCount(CsvCostParser::MAX_TAGS, (array) json_decode($result['rows'][0]['tags'], true));

        $tooWide = implode(',', array_map(static fn (int $i): string => 'c' . $i, range(1, AwsCurFormat::MAX_COLUMNS)));
        $result = $this->parse(
            'lineItem/UsageStartDate,lineItem/UnblendedCost,lineItem/LineItemType,' . $tooWide . "\n"
        );
        $this->assertSame(CsvCostParser::E_TOO_MANY_COLUMNS, $result['fatal']);
    }

    public function testGzipFilesAreReadWithABoundedSize(): void
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'cur');
        file_put_contents($path, (string) gzencode((string) file_get_contents(self::LEGACY)));
        try {
            $result = (new CsvCostParser('EUR', 1048576))->parseFile($path);
            $this->assertNull($result['fatal']);
            $this->assertSame(CsvCostParser::FORMAT_AWS_CUR, $result['format']);
            $this->assertCount(5, $result['rows']);

            // Bombe gzip : petit fichier compressé, contenu décompressé au-delà de la limite.
            file_put_contents($path, (string) gzencode(str_repeat('a', 300000)));
            $this->assertLessThan(10000, (int) filesize($path));
            $result = (new CsvCostParser('EUR', 200000))->parseFile($path);
            $this->assertSame(CsvCostParser::E_TOO_LARGE, $result['fatal']);
        } finally {
            unlink($path);
        }
    }

    public function testGzipNamesAreAllowed(): void
    {
        $this->assertTrue(CsvCostParser::isAllowedName('report-00001.csv.gz'));
        $this->assertTrue(CsvCostParser::isAllowedName('REPORT.CSV.GZ'));
        $this->assertTrue(CsvCostParser::isAllowedName('costs.csv'));
        $this->assertFalse(CsvCostParser::isAllowedName('report.gz'));
        $this->assertFalse(CsvCostParser::isAllowedName('report.php.gz'));
        $this->assertTrue(CsvCostParser::isGzipName('report.csv.gz'));
        $this->assertFalse(CsvCostParser::isGzipName('report.csv'));
    }

    public function testTheAwsCurSourceIsDiscovered(): void
    {
        $source = SourceRegistry::get(CsvCostParser::FORMAT_AWS_CUR);
        $this->assertInstanceOf(AwsCurSource::class, $source);
        $this->assertTrue($source->isAvailable());
        $this->assertSame(CostSource::KIND_FILE, $source->kind());
    }
}
