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

use GlpiPlugin\Finops\DashboardMath;
use PHPUnit\Framework\TestCase;

/**
 * Calculs des cartes du tableau de bord (issue #23) : mois précédent, devise principale, évolution
 * et classement, sans base.
 */
final class DashboardMathTest extends TestCase
{
    public function testPreviousMonthCrossesTheYearAndRejectsOtherFormats(): void
    {
        $this->assertSame('2026-02', DashboardMath::previousMonth('2026-03'));
        $this->assertSame('2025-12', DashboardMath::previousMonth('2026-01'));
        $this->assertSame('', DashboardMath::previousMonth('2026-13'));
        $this->assertSame('', DashboardMath::previousMonth('2026-3'));
        $this->assertSame('', DashboardMath::previousMonth(''));
    }

    public function testMainCurrencyIsTheLargestTotalThenTheFirstAlphabetically(): void
    {
        $this->assertSame('EUR', DashboardMath::mainCurrency(['USD' => 120.0, 'EUR' => 900.5]));
        $this->assertSame('CHF', DashboardMath::mainCurrency(['EUR' => 10.0, 'CHF' => 10.0]));
        $this->assertSame('', DashboardMath::mainCurrency([]));
    }

    public function testTrendIsAPercentageOrNullWithoutBase(): void
    {
        $this->assertSame(25, DashboardMath::trend(125.0, 100.0));
        $this->assertSame(-50, DashboardMath::trend(50.0, 100.0));
        $this->assertSame(0, DashboardMath::trend(100.0, 100.0));
        $this->assertNull(DashboardMath::trend(100.0, null));
        $this->assertNull(DashboardMath::trend(100.0, 0.0));
        // Crédit le mois précédent (montant négatif) : sens de variation conservé.
        $this->assertSame(200, DashboardMath::trend(10.0, -10.0));
    }

    public function testTopKeepsTheLargestAmountsRoundedToTheCent(): void
    {
        $amounts = ['b' => 10.0, 'a' => 10.0, 'big' => 99.999, '' => 3.0, 'small' => 1.0, 'tiny' => 0.5, 'x' => 2.0];

        $this->assertSame([
            ['name' => 'big', 'amount' => 100.0],
            ['name' => 'a', 'amount' => 10.0],
            ['name' => 'b', 'amount' => 10.0],
            ['name' => '', 'amount' => 3.0],
            ['name' => 'x', 'amount' => 2.0],
        ], DashboardMath::top($amounts));
        $this->assertSame([['name' => 'big', 'amount' => 100.0]], DashboardMath::top($amounts, 1));
        $this->assertSame([], DashboardMath::top($amounts, 0));
        $this->assertSame([], DashboardMath::top([]));
    }
    public function testForecastChartPutsKnownProjectedAndForecastMonthsInOrder(): void
    {
        $report = [
            'history'    => ['2026-01' => 100.0, '2026-02' => 110.0, '2026-03' => 120.0],
            'last_month' => '2026-04',
            'month_end'  => ['consumed' => 40.0, 'projected' => 130.0],
            'forecast'   => [['month' => '2026-05', 'value' => 140.0], ['month' => '2026-06', 'value' => 150.0]],
        ];
        $this->assertSame([
            'labels'   => ['2026-02', '2026-03', '2026-04', '2026-05', '2026-06'],
            'actual'   => [110.0, 120.0, 40.0, 0.0, 0.0],
            'forecast' => [0.0, 0.0, 130.0, 140.0, 150.0],
        ], DashboardMath::forecastChart($report, 2));

        $report['month_end'] = null;
        $this->assertSame(
            ['2026-02', '2026-03', '2026-05', '2026-06'],
            DashboardMath::forecastChart($report, 2)['labels']
        );
    }
}
