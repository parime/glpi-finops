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

use GlpiPlugin\Finops\NativeCostMath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NativeCostMathTest extends TestCase
{
    /**
     * @return iterable<string, array{?string, ?string, array<string, mixed>, ?array{string, string, string}}>
     */
    public static function contractPeriods(): iterable
    {
        $contract = ['begin_date' => '2026-01-15', 'billing' => 3, 'periodicity' => 12, 'duration' => 36];
        yield 'entered dates' => ['2026-02-01', '2026-04-30', $contract, ['2026-02-01', '2026-04-30', 'dates']];
        // GLPI replaces an empty end date by the start date.
        yield 'invoice period' => ['2026-02-01', '2026-02-01', $contract, ['2026-02-01', '2026-04-30', 'period']];
        $contract['billing'] = 0;
        yield 'renewal period' => ['2026-02-01', null, $contract, ['2026-02-01', '2027-01-31', 'period']];
        $contract['periodicity'] = 0;
        yield 'duration and contract start' => [null, null, $contract, ['2026-01-15', '2029-01-14', 'period']];
        $contract['duration'] = 0;
        yield 'open-ended contract' => ['2026-02-10', null, $contract, ['2026-02-10', '2026-02-10', 'once']];
        yield 'end of month' => ['2026-01-31', null, ['billing' => 1], ['2026-01-31', '2026-02-28', 'period']];
        yield 'no date' => [null, '2026-01-31', [], null];
    }

    /**
     * @param array<string, mixed> $contract
     * @param array{string, string, string}|null $expected
     */
    #[DataProvider('contractPeriods')]
    public function testContractPeriod(?string $begin, ?string $end, array $contract, ?array $expected): void
    {
        $period = NativeCostMath::contractPeriod($begin, $end, $contract);
        $this->assertSame($expected, $period === null ? null : array_values($period));
    }

    public function testLicensePeriod(): void
    {
        $values = static fn (?array $period): ?array => $period === null ? null : array_values($period);
        $this->assertNull(NativeCostMath::licensePeriod(null, '2026-12-31', 3));
        $this->assertSame(
            ['2026-01-01', '2026-12-31', 'dates'],
            $values(NativeCostMath::licensePeriod('2026-01-01', '2026-12-31', 3))
        );
        $this->assertSame(
            ['2026-01-01', '2028-12-31', 'amortization'],
            $values(NativeCostMath::licensePeriod('2026-01-01', null, 3))
        );
        $this->assertSame(
            ['2026-01-01', '2026-01-01', 'once'],
            $values(NativeCostMath::licensePeriod('2026-01-01', '2025-12-31', 0))
        );
    }

    public function testSharesAddUpToTheAmount(): void
    {
        $period = ['from' => '2025-11-17', 'to' => '2026-11-16', 'rule' => 'dates'];
        $total = 0.0;
        foreach (['2025-10', ...array_reverse(NativeCostMath::months('2026-09-30')), '2026-10', '2026-11'] as $month) {
            $share = NativeCostMath::share(1000.01, $period, $month);
            $this->assertGreaterThanOrEqual(0.0, $share);
            $total += $share;
        }
        $this->assertEqualsWithDelta(1000.01, $total, 0.0001);
        $this->assertSame(0.0, NativeCostMath::share(1000.01, $period, '2025-10'));
        $this->assertSame(0.0, NativeCostMath::share(1000.01, $period, '2026-12'));
        $year = ['from' => '2026-01-01', 'to' => '2026-12-31'];
        $this->assertSame(-31.0, NativeCostMath::share(-365.0, $year, '2026-03'));
        $this->assertSame(50.0, NativeCostMath::share(50.0, ['from' => '2026-03-31', 'to' => '2026-03-31'], '2026-03'));
    }

    public function testMonthsEndWithTheCurrentOne(): void
    {
        $months = NativeCostMath::months('2026-03-31');
        $this->assertCount(NativeCostMath::MONTHS, $months);
        $this->assertSame(['2026-03', '2026-02', '2026-01', '2025-12'], array_slice($months, 0, 4));
    }

    public function testContractEndFollowsTheRenewal(): void
    {
        $contract = ['begin_date' => '2024-01-01', 'duration' => 12, 'periodicity' => 6, 'renewal' => 0];
        $this->assertSame('2024-12-31', NativeCostMath::contractEnd($contract, '2026-03-01'));
        $this->assertSame('2026-12-31', NativeCostMath::contractEnd(['renewal' => 1] + $contract, '2026-03-01'));
        $this->assertSame('2025-06-30', NativeCostMath::contractEnd(['renewal' => 2] + $contract, '2026-03-01'));
        $this->assertSame('', NativeCostMath::contractEnd(['duration' => 0] + $contract, '2026-03-01'));
        $this->assertSame('', NativeCostMath::contractEnd(['begin_date' => null] + $contract, '2026-03-01'));
    }

    public function testState(): void
    {
        $this->assertSame('open', NativeCostMath::state('', '2026-03-01', 30));
        $this->assertSame('expired', NativeCostMath::state('2026-02-28', '2026-03-01', 30));
        $this->assertSame('due', NativeCostMath::state('2026-03-31', '2026-03-01', 30));
        $this->assertSame('ok', NativeCostMath::state('2026-04-01', '2026-03-01', 30));
    }
}
