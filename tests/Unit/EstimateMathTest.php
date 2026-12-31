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

use GlpiPlugin\Finops\EstimateMath;
use PHPUnit\Framework\TestCase;

final class EstimateMathTest extends TestCase
{
    /**
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    private static function line(array $values = []): array
    {
        return $values + ['name' => 'VM', 'detail' => '', 'source' => 'manual', 'quantity' => 2.0,
            'price_unit' => 'hour', 'unit_price' => 0.1, 'currency' => 'EUR', 'hours' => 730.0, 'months' => 12,
            'is_partial' => false];
    }

    public function testAnHourlyPriceCountsForTheHoursOfUseAndAMonthlyOneDoesNot(): void
    {
        $this->assertEqualsWithDelta(146.0, EstimateMath::monthly(self::line()), 0.0001);
        $this->assertEqualsWithDelta(40.0, EstimateMath::monthly(self::line(['hours' => 200.0])), 0.0001);
        $this->assertEqualsWithDelta(
            0.2,
            EstimateMath::monthly(self::line(['price_unit' => 'month', 'hours' => 200.0])),
            0.0001
        );
    }

    public function testTheYearStopsAtTheEndOfTheDuration(): void
    {
        $line = self::line(['price_unit' => 'month', 'unit_price' => 50.0]);
        $this->assertEqualsWithDelta(1200.0, EstimateMath::over($line, 12), 0.0001);
        $this->assertEqualsWithDelta(300.0, EstimateMath::over(['months' => 3] + $line, 12), 0.0001);
        $this->assertEqualsWithDelta(1200.0, EstimateMath::over(['months' => 36] + $line, 12), 0.0001);
    }

    public function testCurrenciesStayApartAndAnUnknownPriceIsNotZero(): void
    {
        $lines = [
            self::line(['price_unit' => 'month', 'unit_price' => 10.0]),
            self::line(['price_unit' => 'month', 'unit_price' => 5.0, 'currency' => 'USD']),
            self::line(['unit_price' => null, 'currency' => 'GBP']),
        ];
        $this->assertNull(EstimateMath::over($lines[2], 12));
        $this->assertSame(1, EstimateMath::unknown($lines));
        $this->assertEquals(['EUR' => 20.0, 'USD' => 10.0], EstimateMath::totals($lines, 1));
    }

    public function testTheTotalsUseTheReferenceCurrencyThenTheOnlyOneThenTheDefault(): void
    {
        $dollar = self::line(['currency' => 'USD']);
        $this->assertSame('CHF', EstimateMath::currency([$dollar], 'CHF', 'EUR'));
        $this->assertSame('USD', EstimateMath::currency([$dollar, $dollar], '', 'EUR'));
        $this->assertSame('EUR', EstimateMath::currency([$dollar, self::line(['currency' => 'GBP'])], '', 'EUR'));
        $this->assertSame('EUR', EstimateMath::currency([], '', 'EUR'));
    }
}
