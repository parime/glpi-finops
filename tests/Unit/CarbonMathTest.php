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

use GlpiPlugin\Finops\Carbon\CarbonMath;
use PHPUnit\Framework\TestCase;

/**
 * Carbon next to cost (issue #21): a cost is covered by the provider, estimated or without data, never two of
 * them, and nothing disappears silently.
 *
 * @phpstan-import-type Result from CarbonMath
 */
final class CarbonMathTest extends TestCase
{
    private const FACTORS = ['set' => [
        ['provider' => 'aws', 'service' => '', 'region' => '', 'currency' => 'USD', 'kg' => 0.1],
        ['provider' => 'scaleway', 'service' => '', 'region' => '', 'currency' => 'EUR', 'kg' => 0.2],
    ]];

    /**
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    private static function cost(array $values): array
    {
        return $values + [
            'entity' => 1, 'month' => '2018-01', 'provider' => 'aws', 'account' => 'A', 'service' => 'S3',
            'region' => 'r1', 'resource' => '', 'currency' => 'EUR', 'cost' => 100.0,
        ];
    }

    /**
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    private static function emission(array $values): array
    {
        return $values + [
            'entity' => 1, 'month' => '2018-01', 'provider' => 'aws', 'account' => 'a', 'service' => 'S3',
            'region' => 'r1', 'resource' => '', 'kg' => 8.0,
        ];
    }

    /**
     * @param Result $result
     * @return array<string, mixed>
     */
    private static function row(array $result, string $key): array
    {
        return array_column($result['rows'], null, 'key')[$key];
    }

    public function testProviderFigureIsNeverEstimatedToo(): void
    {
        $result = CarbonMath::compute(
            [
                self::cost([]),
                self::cost(['account' => 'other', 'cost' => 30.0]),
                self::cost(['provider' => 'scaleway', 'cost' => 50.0]),
                self::cost(['provider' => 'ovhcloud', 'cost' => 20.0]),
            ],
            [self::emission([])],
            'provider',
            self::FACTORS,
            [],
            'set',
            []
        );
        $aws = self::row($result, 'aws');
        $this->assertSame([8.0, null], [$aws['provider_kg'], $aws['estimate_kg']]);
        $this->assertSame(['EUR' => 30.0], $aws['uncovered'], 'Account absent from the provider file');
        $this->assertSame([null, 10.0], [
            self::row($result, 'scaleway')['provider_kg'], self::row($result, 'scaleway')['estimate_kg'],
        ]);
        $this->assertSame(
            [CarbonMath::R_ACCOUNT => ['EUR' => 30.0], CarbonMath::R_FACTOR => ['EUR' => 20.0]],
            $result['reasons']
        );
        $this->assertSame(['set'], $result['sets']);
        $shares = CarbonMath::shares($result['covered'], $result['totals']['uncovered'])['EUR'];
        $this->assertSame([50.0, 25.0, 25.0], array_values($shares));
    }

    public function testDollarFactorNeedsBothRates(): void
    {
        $compute = static fn (array $rates): array => CarbonMath::compute(
            [self::cost([])],
            [],
            'month',
            self::FACTORS,
            [],
            'set',
            $rates
        );
        $missing = $compute(['2018-01' => ['EUR' => 1.0]]);
        $this->assertSame([CarbonMath::R_RATE => ['EUR' => 100.0]], $missing['reasons']);
        $this->assertNull($missing['totals']['estimate_kg']);
        // 1 USD = 0.8 EUR: 100 EUR = 125 USD.
        $this->assertSame(12.5, $compute(['2018-01' => ['EUR' => 1.0, 'USD' => 0.8]])['totals']['estimate_kg']);
        $this->assertSame([CarbonMath::R_RATE => ['EUR' => 100.0]], $compute([
            '2018-02' => ['EUR' => 1.0, 'USD' => 0.8],
        ])['reasons'], 'Never the rate of another month');
    }

    public function testClosedMonthKeepsItsSet(): void
    {
        $costs = [
            self::cost(['provider' => 'scaleway']),
            self::cost(['provider' => 'scaleway', 'month' => '2018-02']),
            self::cost(['provider' => 'proxmox', 'month' => '2018-02']),
        ];
        $result = CarbonMath::compute($costs, [], 'month', self::FACTORS, ['1|2018-01' => ''], 'set', []);
        $this->assertNull(self::row($result, '2018-01')['estimate_kg']);
        $this->assertSame(20.0, self::row($result, '2018-02')['estimate_kg']);
        $this->assertSame([CarbonMath::R_OFF, CarbonMath::R_ON_PREMISES], array_keys($result['reasons']));
    }

    public function testMethodNotGivenIsNotReplacedByAnEstimate(): void
    {
        $result = CarbonMath::compute(
            [self::cost([])],
            [self::emission(['kg' => null])],
            'provider',
            self::FACTORS,
            [],
            'set',
            ['2018-01' => ['EUR' => 1.0, 'USD' => 1.0]]
        );
        $this->assertSame([CarbonMath::R_METHOD => ['EUR' => 100.0]], $result['reasons']);
        $this->assertSame([null, null], [$result['totals']['provider_kg'], $result['totals']['estimate_kg']]);
    }

    public function testServiceNamedDifferentlyIsSaidToBeElsewhere(): void
    {
        $result = CarbonMath::compute(
            [self::cost(['service' => 'Amazon Simple Storage Service'])],
            [self::emission([])],
            'service',
            [],
            [],
            '',
            []
        );
        $this->assertTrue(self::row($result, 'aws|Amazon Simple Storage Service')['elsewhere']);
        $this->assertSame([], self::row($result, 'aws|Amazon Simple Storage Service')['uncovered']);
        $this->assertSame(8.0, self::row($result, 'aws|S3')['provider_kg']);
        $this->assertFalse(self::row($result, 'aws|S3')['elsewhere']);
    }

    public function testApplicationsShareTheAccountTotalAsAnEstimate(): void
    {
        $costs = [
            self::cost(['resource' => 'vm-1', 'cost' => 75.0]),
            self::cost(['resource' => 'vm-2', 'cost' => 25.0]),
        ];
        $weights = ['1|aws|vm-1' => [7 => 0.5, 0 => 0.5]];
        $compute = static fn (array $costs): array => CarbonMath::compute(
            $costs,
            [self::emission([])],
            CarbonMath::APPLICATION,
            [],
            [],
            '',
            [],
            $weights
        );
        $result = $compute($costs);
        $this->assertTrue($result['shared']);
        $payroll = self::row($result, '7');
        $this->assertSame([null, 3.0], [$payroll['provider_kg'], $payroll['estimate_kg']]);
        $this->assertSame(5.0, self::row($result, '0')['estimate_kg']);

        $two = $compute([...$costs, self::cost(['resource' => 'vm-1', 'currency' => 'USD'])]);
        $this->assertSame([CarbonMath::R_SHARE], array_keys($two['reasons']), 'Currencies are never mixed');
        $this->assertSame(8.0, $compute([])['totals']['provider_kg'], 'Emissions without a cost are not lost');
    }

    public function testApplicationsUseTheFigureOfTheResource(): void
    {
        $azure = ['provider' => 'azure', 'account' => 'sub'];
        $result = CarbonMath::compute(
            [
                self::cost($azure + ['resource' => '/VM/1']),
                self::cost($azure + ['resource' => '/VM/1', 'service' => 'Disk']),
                self::cost($azure + ['resource' => '/vm/2']),
            ],
            [
                self::emission($azure + ['resource' => '/vm/1', 'kg' => 4.0]),
                self::emission($azure + ['resource' => '/vm/3', 'kg' => 1.0]),
            ],
            CarbonMath::APPLICATION,
            [],
            [],
            '',
            [],
            ['1|azure|/VM/1' => [7 => 1.0]]
        );
        $this->assertSame(4.0, self::row($result, '7')['provider_kg'], 'Counted once for two cost lines');
        $this->assertSame(1.0, self::row($result, '0')['provider_kg'], 'Resource without a cost');
        $this->assertSame([CarbonMath::R_ACCOUNT => ['EUR' => 100.0]], $result['reasons']);
        $this->assertSame(5.0, $result['totals']['provider_kg']);
        $this->assertFalse($result['shared']);
    }

    public function testSharesIgnoreCreditsAndEmptyCurrencies(): void
    {
        $shares = CarbonMath::shares(['provider' => ['EUR' => -5.0, 'USD' => 0.0], 'estimate' => ['EUR' => 10.0]], []);
        $this->assertSame(['EUR' => ['provider' => 0.0, 'estimate' => 100.0, 'none' => 0.0]], $shares);
    }
}
