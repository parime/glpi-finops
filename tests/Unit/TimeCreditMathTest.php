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

use GlpiPlugin\Finops\TimeCreditMath;
use PHPUnit\Framework\TestCase;

/**
 * Calculs des forfaits de temps (issue #138) : arrondi par tâche, unités, seuils, statut, période,
 * saisies bornées. Sans base de données.
 */
final class TimeCreditMathTest extends TestCase
{
    public function testEachTaskIsRoundedUpToTheStep(): void
    {
        $this->assertSame(1800, TimeCreditMath::roundSeconds(1200, 15));
        $this->assertSame(900, TimeCreditMath::roundSeconds(900, 15));
        $this->assertSame(3600, TimeCreditMath::roundSeconds(60, 60));
        $this->assertSame(1234, TimeCreditMath::roundSeconds(1234, 0));
        $this->assertSame(0, TimeCreditMath::roundSeconds(0, 30));
        $this->assertSame(0, TimeCreditMath::roundSeconds(-60, 30));
    }

    public function testOnlyKnownRoundingsAreKept(): void
    {
        $this->assertSame(15, TimeCreditMath::rounding('15'));
        $this->assertSame(0, TimeCreditMath::rounding('7'));
        $this->assertSame(0, TimeCreditMath::rounding('abc'));
    }

    public function testDaysAreConvertedWithTheHoursOfADay(): void
    {
        $this->assertSame(36.0, TimeCreditMath::toHours(4.5, TimeCreditMath::UNIT_DAY, 8.0));
        $this->assertSame(4.5, TimeCreditMath::toHours(4.5, TimeCreditMath::UNIT_HOUR, 8.0));
        $this->assertSame(1.5, TimeCreditMath::fromHours(10.5, TimeCreditMath::UNIT_DAY, 7.0));
        $this->assertSame(10.5, TimeCreditMath::fromHours(10.5, TimeCreditMath::UNIT_HOUR, 7.0));
    }

    public function testQuantitiesAreBounded(): void
    {
        $this->assertSame(0.5, TimeCreditMath::quantity('0,5'));
        $this->assertSame(12.0, TimeCreditMath::quantity(' 12 '));
        $this->assertNull(TimeCreditMath::quantity('0'));
        $this->assertNull(TimeCreditMath::quantity('-3'));
        $this->assertNull(TimeCreditMath::quantity('abc'));
        $this->assertNull(TimeCreditMath::quantity('1000000'));
        $this->assertSame(7.5, TimeCreditMath::hoursPerDay('7,5'));
        $this->assertSame(24.0, TimeCreditMath::hoursPerDay('30'));
        $this->assertSame(8.0, TimeCreditMath::hoursPerDay(''));
    }

    public function testLevelsAndStatus(): void
    {
        $this->assertSame([], TimeCreditMath::levels(10.0, 0.0, 80, 100));
        $this->assertSame([], TimeCreditMath::levels(10.0, 7.9, 80, 100));
        $warning = TimeCreditMath::levels(10.0, 8.0, 80, 100);
        $this->assertSame([TimeCreditMath::LEVEL_WARNING], $warning);
        $full = TimeCreditMath::levels(10.0, 10.0, 80, 100);
        $this->assertSame([TimeCreditMath::LEVEL_WARNING, TimeCreditMath::LEVEL_EXHAUSTED], $full);

        $this->assertSame(TimeCreditMath::STATUS_UNUSED, TimeCreditMath::status([], 10.0, 0.0));
        $this->assertSame(TimeCreditMath::STATUS_OK, TimeCreditMath::status([], 10.0, 2.0));
        $this->assertSame(TimeCreditMath::STATUS_WARNING, TimeCreditMath::status($warning, 10.0, 8.0));
        $this->assertSame(TimeCreditMath::STATUS_EXHAUSTED, TimeCreditMath::status($full, 10.0, 10.0));
        $this->assertSame(
            TimeCreditMath::STATUS_OVERRUN,
            TimeCreditMath::status(TimeCreditMath::levels(10.0, 12.0, 80, 100), 10.0, 12.0)
        );
        $this->assertSame(85, TimeCreditMath::ratio(10.0, 8.59));
    }

    public function testPeriodStateAndDates(): void
    {
        $state = static fn (string $today): string => TimeCreditMath::periodState('2027-01-01', '2027-12-31', $today);
        $this->assertSame(TimeCreditMath::PERIOD_UPCOMING, $state('2026-12-31'));
        $this->assertSame(TimeCreditMath::PERIOD_CURRENT, $state('2027-12-31'));
        $this->assertSame(TimeCreditMath::PERIOD_ENDED, $state('2028-01-01'));
        $this->assertSame('2027-02-28', TimeCreditMath::date('2027-02-28 10:00:00'));
        $this->assertNull(TimeCreditMath::date('2027-02-30'));
        $this->assertNull(TimeCreditMath::date('30/01/2027'));
    }
}
