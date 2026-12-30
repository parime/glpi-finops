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

use GlpiPlugin\Finops\SupportMath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Calculs des coûts du support (issue #166), sans base.
 */
final class SupportMathTest extends TestCase
{
    public function testAmountIsUnknownRatherThanZero(): void
    {
        $this->assertSame(30.0, SupportMath::amount(1200, 90.0));
        $this->assertSame(33.33, SupportMath::amount(1200, 99.99));
        $this->assertSame(0.0, SupportMath::amount(1200, 0.0));
        $this->assertNull(SupportMath::amount(1200, null));
        $this->assertNull(SupportMath::amount(0, 90.0));
    }

    #[DataProvider('statuses')]
    public function testStatusOrder(string $expected, bool $billed, bool $excluded, bool $free, bool $credit): void
    {
        $this->assertSame($expected, SupportMath::status($billed, $excluded, $free, $credit));
    }

    /**
     * @return iterable<string, array{string, bool, bool, bool, bool}>
     */
    public static function statuses(): iterable
    {
        yield 'rien' => [SupportMath::BILLABLE, false, false, false, false];
        yield 'forfait' => [SupportMath::CREDIT, false, false, false, true];
        yield 'catégorie' => [SupportMath::NOT_BILLABLE, false, false, true, true];
        yield 'non décomptée' => [SupportMath::EXCLUDED, false, true, true, true];
        yield 'déjà close' => [SupportMath::ALREADY_BILLED, true, true, true, true];
    }

    public function testRate(): void
    {
        $this->assertSame(85.5, SupportMath::rate('85,50'));
        $this->assertSame(1200.0, SupportMath::rate("1\u{202F}200"));
        $this->assertSame(0.0, SupportMath::rate('0'));
        foreach (['', 'abc', '-1', '100001', ['90'], null] as $wrong) {
            $this->assertNull(SupportMath::rate($wrong));
        }
    }

    public function testMonths(): void
    {
        $this->assertSame(['2026-11', '2026-12', '2027-01'], SupportMath::months('2026-11', '2027-01'));
        $this->assertSame(['2027-01'], SupportMath::months('2027-01', '2027-01'));
        $long = SupportMath::months('1990-01', '2027-01');
        $this->assertCount(SupportMath::MAX_MONTHS, $long);
        $this->assertSame('2027-01', end($long));
        $this->assertSame('2026-12', SupportMath::shift('2027-01', -1));
        $this->assertSame('2028-01', SupportMath::shift('2027-12', 1));
        $this->assertSame('2028-02-29', SupportMath::lastDay('2028-02'));
    }

    public function testChange(): void
    {
        $this->assertSame(50.0, SupportMath::change(100.0, 150.0));
        $this->assertSame(-25.0, SupportMath::change(100.0, 75.0));
        $this->assertNull(SupportMath::change(null, 75.0));
        $this->assertNull(SupportMath::change(0.0, 75.0));
        $this->assertNull(SupportMath::change(100.0, null));
        $this->assertSame(0.33, SupportMath::hours(1200));
    }
}
