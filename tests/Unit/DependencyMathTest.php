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

use GlpiPlugin\Finops\DependencyMath;
use PHPUnit\Framework\TestCase;

/**
 * Shares of the providers and costs of the processes (issue #14), without GLPI.
 */
final class DependencyMathTest extends TestCase
{
    /**
     * @return array{provider: string, account: string, month: string, currency: string, cost: float}
     */
    private static function row(
        string $provider,
        float $cost,
        string $currency = 'EUR',
        string $month = '2026-02',
        string $account = 'main'
    ): array {
        return compact('provider', 'account', 'month', 'currency', 'cost');
    }

    public function testThePeriodStopsAtTheLastCompleteMonth(): void
    {
        $this->assertSame(['from' => '2025-12', 'to' => '2026-02'], DependencyMath::bounds('2026-03-31', 3));
        $this->assertSame(['from' => '2025-12', 'to' => '2025-12'], DependencyMath::bounds('2026-01-01', 1));
        $this->assertSame(3, DependencyMath::period('3'));
        foreach ([null, '5', 'x', ['3'], -1] as $wrong) {
            $this->assertSame(DependencyMath::DEFAULT_PERIOD, DependencyMath::period($wrong));
        }
    }

    public function testSharesAreComputedPerCurrency(): void
    {
        $tables = DependencyMath::shares([
            self::row('aws', 30.0, month: '2026-01'),
            self::row('aws', 45.0, account: 'second'),
            self::row('ovh', 25.0),
            self::row('ovh', 10.0, 'USD'),
        ], '2026-02');

        $this->assertSame(['EUR', 'USD'], array_column($tables, 'currency'));
        $this->assertSame([
            ['provider' => 'aws', 'accounts' => 2, 'total' => 75.0, 'last' => 45.0, 'share' => 75.0],
            ['provider' => 'ovh', 'accounts' => 1, 'total' => 25.0, 'last' => 25.0, 'share' => 25.0],
        ], $tables[0]['providers']);
        $this->assertSame(100.0, $tables[0]['total']);
        $this->assertSame(100.0, $tables[1]['providers'][0]['share']);
        $this->assertSame([], DependencyMath::shares([], '2026-02'));
    }

    public function testCreditsDoNotDistortTheOtherShares(): void
    {
        $providers = DependencyMath::shares([
            self::row('aws', 80.0), self::row('ovh', 20.0), self::row('azure', -50.0),
        ], '2026-02')[0]['providers'];

        $this->assertSame([80.0, 20.0, null], array_column($providers, 'share') + [2 => null]);
        $this->assertSame('azure', $providers[2]['provider']);
        $this->assertNull($providers[2]['share']);
        $this->assertNull(DependencyMath::shares([self::row('aws', 0.0)], '2026-02')[0]['providers'][0]['share']);
    }

    public function testAProcessAddsItsAssetsOnceAndKeepsTheCurrenciesApart(): void
    {
        $asset = ['itemtype' => 'Computer', 'items_id' => 1];
        $processes = [
            7 => ['items' => [$asset, $asset, ['itemtype' => 'Computer', 'items_id' => 2],
                ['itemtype' => 'Supplier', 'items_id' => 5], ['itemtype' => 'Supplier', 'items_id' => 6]]],
            8 => ['items' => []],
        ];
        $costs = ['Computer:1' => [self::row('ovh', 10.0), self::row('ovh', 5.0), self::row('aws', 3.0, 'USD')]];

        $this->assertSame([
            7 => [
                'costs' => ['EUR' => 15.0, 'USD' => 3.0], 'providers' => ['aws', 'azure', 'ovh'], 'assets' => 1,
            ],
            8 => ['costs' => [], 'providers' => [], 'assets' => 0],
        ], DependencyMath::processes($processes, $costs, [5 => ['azure']]));
    }
}
