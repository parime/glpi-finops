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

use GlpiPlugin\Finops\M365Math;
use PHPUnit\Framework\TestCase;

final class M365MathTest extends TestCase
{
    public function testUnassignedUnits(): void
    {
        $this->assertSame(12, M365Math::unassigned('User', 100, 88));
        $this->assertSame(0, M365Math::unassigned('User', 10, 14));
        $this->assertNull(M365Math::unassigned('User', null, 14), 'An unknown number stays unknown.');
        $this->assertNull(M365Math::unassigned('User', 10, null));
        $this->assertNull(M365Math::unassigned('Company', 10, 0), 'Not assignable to a person.');
    }

    public function testOverAssignedCountsTheGracePeriod(): void
    {
        $this->assertSame(0, M365Math::overAssigned(20, 5, 25));
        $this->assertSame(14, M365Math::overAssigned(0, 0, 14));
        $this->assertSame(0, M365Math::overAssigned(null, 0, 14));
    }

    public function testReclaimableUnitsNeverExceedWhatIsPaid(): void
    {
        $this->assertSame(3, M365Math::reclaimable(100, 88, 3));
        $this->assertSame(1, M365Math::reclaimable(10, 12, 3), 'Two of the three only cover the excess.');
        $this->assertSame(0, M365Math::reclaimable(0, 14, 3), 'Suspended subscription: nothing to save.');
        $this->assertNull(M365Math::reclaimable(100, 88, null));
    }

    public function testPricesAndAmounts(): void
    {
        $this->assertSame(10.0, M365Math::monthlyPrice(120.0, 'year'));
        $this->assertSame(12.5, M365Math::monthlyPrice(12.5, 'month'));
        $this->assertNull(M365Math::monthlyPrice(null, 'year'));
        $this->assertSame(150.0, M365Math::amount(12, 12.5));
        $this->assertNull(M365Math::amount(12, null));
        $this->assertNull(M365Math::amount(null, 12.5));
    }

    public function testContractCostBroughtToOneMonth(): void
    {
        $line = static fn (?string $begin, ?string $end, string $cost): array
            => ['begin_date' => $begin, 'end_date' => $end, 'cost' => $cost];
        $lines = [
            $line('2026-01-01', '2026-12-31', '1200.0000'),
            $line('2026-06-01', '2026-06-30', '50'),
            $line('2025-01-01', '2025-12-31', '9999'),
            $line('2026-01-01', null, '9999'),
        ];
        $this->assertSame(150.0, M365Math::contractMonthlyCost($lines, '2026-06-15'));
        $this->assertSame(100.0, M365Math::contractMonthlyCost($lines, '2026-07-01'));
        $this->assertNull(M365Math::contractMonthlyCost($lines, '2027-01-01'), 'No line in progress.');
        $this->assertSame(1.5, M365Math::months('2026-04-01', '2026-05-15'));
        $this->assertGreaterThan(0, M365Math::months('2026-04-01', '2026-04-01'));
    }

    public function testTotalsKeepCurrenciesApart(): void
    {
        $this->assertSame(['USD' => 30.0, 'EUR' => 15.5], M365Math::totals([
            ['currency' => 'EUR', 'saving' => 10.25],
            ['currency' => 'USD', 'saving' => 30.0],
            ['currency' => 'EUR', 'saving' => 5.25],
            ['currency' => 'EUR', 'saving' => null],
        ]));
    }
}
