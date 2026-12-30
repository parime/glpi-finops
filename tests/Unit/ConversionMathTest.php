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

use GlpiPlugin\Finops\ConversionMath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Conversion into the reference currency (issue #25): direction of the rate, rounding of the total only,
 * and no other month's rate when one is missing.
 */
final class ConversionMathTest extends TestCase
{
    public function testNothingWithoutReferenceOrForeignCurrency(): void
    {
        $this->assertNull(ConversionMath::convert(['USD' => ['2026-01' => 10.0]], [], ''));
        $this->assertNull(ConversionMath::convert(['EUR' => ['2026-01' => 10.0]], [], 'EUR'));
        $this->assertNull(ConversionMath::convert(
            ['EUR' => ['2026-01' => 10.0], 'USD' => ['2026-01' => 0.0]],
            [],
            'EUR'
        ));
        $this->assertNull(ConversionMath::convert([], [], 'EUR'));
        $always = ConversionMath::convert(['EUR' => ['2026-01' => 10.0]], [], 'EUR', true);
        $this->assertSame(10.0, $always['total'] ?? null);
    }

    public function testRateIsTheValueOfOneUnitInTheReferenceCurrency(): void
    {
        $result = ConversionMath::convert(
            ['USD' => ['2026-01' => 100.0, '2026-02' => 100.0], 'EUR' => ['2026-02' => 50.0]],
            ['2026-01' => ['USD' => 0.92], '2026-02' => ['USD' => 0.90]],
            'EUR'
        );
        $this->assertNotNull($result);
        $this->assertSame('EUR', $result['reference']);
        $this->assertSame(232.0, $result['total']);
        $this->assertSame([], $result['missing']);
        $this->assertSame(['2026-02', '2026-01'], array_column($result['rows'], 'month'));
        $this->assertSame([140.0, 92.0], array_column($result['rows'], 'total'));
        $this->assertSame([
            ['currency' => 'EUR', 'amount' => 50.0, 'rate' => 1.0],
            ['currency' => 'USD', 'amount' => 100.0, 'rate' => 0.90],
        ], $result['rows'][0]['amounts']);
    }

    public function testMissingRateIsReportedAndNeverReplaced(): void
    {
        $result = ConversionMath::convert(
            ['USD' => ['2026-01' => 100.0, '2026-02' => 40.0, '2026-03' => 2.0], 'EUR' => ['2026-02' => 5.0]],
            ['2026-01' => ['USD' => 0.5]],
            'EUR'
        );
        $this->assertNotNull($result);
        $this->assertSame(55.0, $result['total']);
        $this->assertSame(
            [['currency' => 'USD', 'amount' => 42.0, 'months' => ['2026-03', '2026-02']]],
            $result['missing']
        );
        $this->assertSame([null, 5.0, 50.0], array_column($result['rows'], 'total'));
        $this->assertSame([true, true, false], array_column($result['rows'], 'partial'));

        $none = ConversionMath::convert(['USD' => ['2026-01' => 3.0]], [], 'EUR');
        $this->assertNotNull($none);
        $this->assertNull($none['total']);
    }

    public function testOnlyTotalsAreRounded(): void
    {
        // 0.10 × 0.04 = 0.004 a month: rounding each month would give zero.
        $amounts = [];
        $rates = [];
        for ($i = 1; $i <= 10; $i++) {
            $month = sprintf('2026-%02d', $i);
            $amounts['USD'][$month] = 0.10;
            $rates[$month]['USD'] = 0.04;
        }
        $result = ConversionMath::convert($amounts, $rates, 'EUR');
        $this->assertNotNull($result);
        $this->assertSame(0.04, $result['total']);
        $this->assertSame(0.0, array_sum(array_column($result['rows'], 'total')));

        $credit = ConversionMath::convert(['USD' => ['2026-01' => -0.001]], ['2026-01' => ['USD' => 1.0]], 'EUR');
        $this->assertSame('0', (string) ($credit['total'] ?? null));
    }

    #[DataProvider('rates')]
    public function testRate(string $input, ?string $expected): void
    {
        $this->assertSame($expected, ConversionMath::rate($input));
    }

    /**
     * @return array<string, array{string, ?string}>
     */
    public static function rates(): array
    {
        return [
            'point'         => ['0.92', '0.9200000000'],
            'comma'         => [' 0,92 ', '0.9200000000'],
            'integer'       => ['007', '7.0000000000'],
            'tiny'          => ['0.0000570001', '0.0000570001'],
            'zero'          => ['0', null],
            'zero decimals' => ['0.000', null],
            'negative'      => ['-1', null],
            'too precise'   => ['0.00000000001', null],
            'thousands'     => ['1,234.5', null],
            'exponent'      => ['1e-3', null],
            'empty'         => ['', null],
        ];
    }

    public function testDisplay(): void
    {
        $this->assertSame('0.92', ConversionMath::display('0.9200000000'));
        $this->assertSame('100', ConversionMath::display('100.0000000000'));
        $this->assertSame('0.000057', ConversionMath::display(0.000057));
        $this->assertSame('100', ConversionMath::display('100'));
    }

    public function testCsv(): void
    {
        $content = "\xEF\xBB\xBFMonth;Currency;Reference_currency;Rate\r\n"
            . "2026-01;usd;EUR;0,92\r\n\r\n2026-02;USD;eur;0.9\r\n";
        $this->assertSame([
            'rates'  => [
                ['month' => '2026-01', 'currency' => 'USD', 'rate' => '0.9200000000'],
                ['month' => '2026-02', 'currency' => 'USD', 'rate' => '0.9000000000'],
            ],
            'errors' => [],
            'header' => true,
        ], ConversionMath::parseCsv($content, 'EUR'));

        foreach ([',', "\t"] as $delimiter) {
            $content = implode($delimiter, ['rate', 'currency', 'month']) . "\n"
                . implode($delimiter, ['0.92', 'USD', '2026-01']);
            $this->assertCount(1, ConversionMath::parseCsv($content, 'EUR')['rates']);
        }
    }

    public function testCsvRefusesWrongLines(): void
    {
        $lines = [
            'month;currency;reference_currency;rate',
            '2026-01;USD;EUR;0.92',
            '2026-13;USD;EUR;0.92',
            '2026-02;DOLLAR;EUR;0.92',
            '2026-02;EUR;EUR;1',
            '2026-02;USD;EUR;0',
            '2026-02;EUR;USD;1.08',
            '2026-02;GBP;USD;1.08',
            '2026-01;USD;EUR;0.93',
            '2026-02',
        ];
        $parsed = ConversionMath::parseCsv(implode("\n", $lines), 'EUR');
        $this->assertSame([3, 4, 5, 6, 7, 8, 9, 10], $parsed['errors']);
        $this->assertFalse(ConversionMath::parseCsv("2026-01;USD;0.92\n", 'EUR')['header']);
        $this->assertFalse(ConversionMath::parseCsv('', 'EUR')['header']);
    }
}
