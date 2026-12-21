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

use GlpiPlugin\Finops\ForecastMath;
use PHPUnit\Framework\TestCase;

/**
 * Prévisions et tendances des coûts (issue #17) : séries fictives à dates fixes, sans base.
 */
final class ForecastMathTest extends TestCase
{
    public function testMonthsAndCalendar(): void
    {
        $this->assertSame('2027-02', ForecastMath::addMonths('2026-11', 3));
        $this->assertSame('2025-12', ForecastMath::addMonths('2026-01', -1));
        $this->assertSame(29, ForecastMath::daysInMonth('2028-02'));
        $this->assertSame(
            ['2026-01' => 5.0, '2026-02' => 0.0, '2026-03' => 7.0],
            ForecastMath::fillMonths(['2026-01' => 5.0, '2026-03' => 7.0], '2026-01', '2026-03')
        );
    }

    public function testMonthEndOfARegularMonthHasNoMargin(): void
    {
        $daily = [];
        for ($day = 1; $day <= 10; $day++) {
            $daily[sprintf('2026-04-%02d', $day)] = 30.0;
        }
        $end = ForecastMath::monthEnd($daily, '2026-04');
        $this->assertNotNull($end);
        $this->assertSame(300.0, $end['consumed']);
        $this->assertSame(10, $end['days']);
        $this->assertSame(30, $end['days_in_month']);
        $this->assertSame(900.0, $end['projected']);
        $this->assertSame(900.0, $end['low']);
        $this->assertSame(900.0, $end['high']);
        $this->assertFalse($end['complete']);
    }

    public function testMonthEndIntervalGrowsWithIrregularDaysAndNeverGoesBelowConsumed(): void
    {
        // Jours alternés 10 et 30 du 1er au 10 février 2026 : moyenne 20, écart type 10.
        $daily = [];
        for ($day = 1; $day <= 10; $day++) {
            $daily[sprintf('2026-02-%02d', $day)] = $day % 2 === 0 ? 30.0 : 10.0;
        }
        $daily['2026-03-01'] = 999.0;
        $end = ForecastMath::monthEnd($daily, '2026-02');
        $this->assertNotNull($end);
        $this->assertSame(200.0, $end['consumed']);
        // 200 + 20 x 18 jours restants = 560 ; marge 1,96 x 10 x racine(18) = 83,16.
        $this->assertSame(560.0, $end['projected']);
        $this->assertSame(476.84, $end['low']);
        $this->assertSame(643.16, $end['high']);
        $this->assertNull(ForecastMath::monthEnd($daily, '2026-05'));
    }

    public function testCompleteMonthIsItsOwnProjection(): void
    {
        $daily = ['2026-02-01' => 10.0, '2026-02-28' => 20.0];
        $end = ForecastMath::monthEnd($daily, '2026-02');
        $this->assertNotNull($end);
        $this->assertTrue($end['complete']);
        $this->assertSame(30.0, $end['projected']);
        $this->assertSame(30.0, $end['high']);
    }

    public function testLinearGrowthIsExtendedWithoutMargin(): void
    {
        $monthly = ['2026-01' => 100.0, '2026-02' => 110.0, '2026-03' => 120.0, '2026-04' => 130.0];
        $this->assertSame([
            ['month' => '2026-05', 'value' => 140.0, 'low' => 140.0, 'high' => 140.0],
            ['month' => '2026-06', 'value' => 150.0, 'low' => 150.0, 'high' => 150.0],
            ['month' => '2026-07', 'value' => 160.0, 'low' => 160.0, 'high' => 160.0],
        ], ForecastMath::forecast($monthly));
        // Mois en cours projeté à part : la prévision commence le mois d'après.
        $this->assertSame('2026-06', ForecastMath::forecast($monthly, 1, 1)[0]['month']);
        $this->assertSame(150.0, ForecastMath::forecast($monthly, 1, 1)[0]['value']);
    }

    public function testNoisyHistoryGivesAWideningInterval(): void
    {
        $monthly = ['2026-01' => 100.0, '2026-02' => 140.0, '2026-03' => 100.0, '2026-04' => 140.0];
        $rows = ForecastMath::forecast($monthly);
        $this->assertCount(3, $rows);
        foreach ($rows as $row) {
            $this->assertLessThan($row['value'], $row['low']);
            $this->assertGreaterThan($row['value'], $row['high']);
        }
        $this->assertGreaterThan(
            $rows[0]['high'] - $rows[0]['low'],
            $rows[2]['high'] - $rows[2]['low']
        );
    }

    public function testForecastNeedsThreeMonthsAndIsNeverNegative(): void
    {
        $this->assertSame([], ForecastMath::forecast(['2026-01' => 100.0, '2026-02' => 50.0]));
        $rows = ForecastMath::forecast(['2026-01' => 300.0, '2026-02' => 200.0, '2026-03' => 100.0]);
        $this->assertSame([0.0, 0.0, 0.0], array_column($rows, 'value'));
        $this->assertSame([0.0, 0.0, 0.0], array_column($rows, 'low'));
    }

    public function testTrendDirection(): void
    {
        $this->assertSame(
            ['slope' => 10.0, 'percent' => 8.0, 'direction' => ForecastMath::UP],
            ForecastMath::trend([110.0, 120.0, 130.0, 140.0])
        );
        $this->assertSame(ForecastMath::DOWN, ForecastMath::trend([140.0, 130.0, 120.0, 110.0])['direction'] ?? '');
        $this->assertSame(ForecastMath::STABLE, ForecastMath::trend([100.0, 101.0, 99.0, 100.0])['direction'] ?? '');
        $this->assertNull(ForecastMath::trend([100.0, 101.0]));
        $this->assertNull(ForecastMath::trend([0.0, 0.0, 0.0]));
    }
}
