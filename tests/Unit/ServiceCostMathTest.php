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

use GlpiPlugin\Finops\ServiceCostMath;
use PHPUnit\Framework\TestCase;

/**
 * Sharing of the cost of an application (issue #16), without GLPI.
 */
final class ServiceCostMathTest extends TestCase
{
    public function testAnItemIsSharedEquallyBetweenItsApplications(): void
    {
        $this->assertSame(
            ['Computer:1' => [7 => 1.0], 'Computer:2' => [7 => 0.5, 8 => 0.5]],
            ServiceCostMath::equal(['Computer:1' => [7, 7], 'Computer:2' => [7, 8]])
        );
    }

    public function testAContractIsSharedBetweenWhatItCoversThenTheirApplications(): void
    {
        $weights = ['Computer:1' => [7 => 1.0], 'Computer:2' => [7 => 0.5, 8 => 0.5]];
        $shares = ServiceCostMath::spread([
            1 => ['Computer:1', 'Computer:2'],
            2 => ['Computer:1', 'Computer:1', 'Computer:9', 'User:3', 'Computer:2'],
            3 => ['Computer:9'],
        ], $weights);
        $this->assertSame([7 => 0.75, 8 => 0.25], $shares[1]);
        $this->assertEqualsWithDelta([7 => 0.375, 8 => 0.125], $shares[2], 1.0e-9);
        $this->assertArrayNotHasKey(3, $shares);
    }

    public function testTheTablesKeepOneCurrencyEachAndEveryMonth(): void
    {
        $months = ServiceCostMath::months('2018-12', '2019-02');
        $this->assertSame(['2019-02', '2019-01', '2018-12'], $months);
        $tables = ServiceCostMath::tables([
            'USD' => ['2019-01' => ['imported' => 7.0]],
            'EUR' => ['2019-02' => ['imported' => 10.0, 'contracts' => 5.0], '2018-12' => ['imported' => 1.0]],
        ], $months, ['imported', 'contracts']);
        $this->assertSame(['EUR', 'USD'], array_column($tables, 'currency'));
        $this->assertSame([15.0, 0.0, 1.0], array_column($tables[0]['rows'], 'total'));
        $this->assertSame(['imported' => 11.0, 'contracts' => 5.0], $tables[0]['totals']);
        $this->assertSame([16.0, 7.0], array_column($tables, 'total'));
        $this->assertSame([], ServiceCostMath::tables([], $months, ['imported']));
    }
}
