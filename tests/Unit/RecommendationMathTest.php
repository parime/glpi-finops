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

use GlpiPlugin\Finops\RecommendationMath;
use PHPUnit\Framework\TestCase;

final class RecommendationMathTest extends TestCase
{
    public function testAmountsAcceptNumbersAndNumericTextOnly(): void
    {
        $this->assertSame('41.5000', RecommendationMath::amount(41.5));
        $this->assertSame('8.0000', RecommendationMath::amount(8));
        $this->assertSame('62.4000', RecommendationMath::amount('62.4'));
        $this->assertSame('', RecommendationMath::amount('-3'));
        $this->assertSame('', RecommendationMath::amount(-0.5));
        $this->assertSame('', RecommendationMath::amount('12 EUR'));
        $this->assertSame('', RecommendationMath::amount(null));
        $this->assertSame('', RecommendationMath::amount(INF));
        $this->assertSame('', RecommendationMath::amount(true));
        $this->assertSame('10.0000', RecommendationMath::monthlyFromAnnual('120'));
        $this->assertSame('', RecommendationMath::monthlyFromAnnual('abc'));
    }

    public function testCurrencyTimestampAndText(): void
    {
        $this->assertSame('EUR', RecommendationMath::currency(' eur '));
        $this->assertSame('', RecommendationMath::currency('EURO'));
        $this->assertSame('', RecommendationMath::currency(12));
        $this->assertSame('2026-12-20 22:24:43', RecommendationMath::timestamp('2026-12-20T22:24:43.3216408Z'));
        $this->assertSame('2026-12-20 21:24:43', RecommendationMath::timestamp('2026-12-20T22:24:43+01:00'));
        $this->assertSame('2026-12-20 00:00:00', RecommendationMath::timestamp(1797724800));
        $this->assertSame('', RecommendationMath::timestamp('yesterday'));
        $this->assertSame('', RecommendationMath::timestamp(-1));
        $this->assertSame('a b', RecommendationMath::text("a\n\tb"));
        $this->assertSame('abc', RecommendationMath::text('abcdef', 3));
        $this->assertSame('', RecommendationMath::text(['x']));
    }

    public function testStateFollowsTheDecisionAndTheProvider(): void
    {
        $this->assertSame('review', RecommendationMath::state('review', true, 'New'));
        $this->assertSame('gone', RecommendationMath::state('review', false, ''));
        $this->assertSame('gone', RecommendationMath::state('review', true, 'Completed'));
        $this->assertSame('accepted', RecommendationMath::state('accepted', true, ''));
        $this->assertSame('achieved', RecommendationMath::state('accepted', false, ''));
        $this->assertSame('achieved', RecommendationMath::state('accepted', true, 'Completed'));
        $this->assertSame('dismissed', RecommendationMath::state('dismissed', false, ''));
    }

    public function testTotalsAreKeptPerCurrency(): void
    {
        $totals = RecommendationMath::totals([
            ['state' => 'review', 'monthly_savings' => '10.5000', 'currency' => 'EUR'],
            ['state' => 'accepted', 'monthly_savings' => '4.5000', 'currency' => 'EUR'],
            ['state' => 'review', 'monthly_savings' => '100.0000', 'currency' => 'USD'],
            ['state' => 'achieved', 'monthly_savings' => '7.0000', 'currency' => 'EUR'],
            ['state' => 'dismissed', 'monthly_savings' => '999.0000', 'currency' => 'EUR'],
            ['state' => 'gone', 'monthly_savings' => '999.0000', 'currency' => 'EUR'],
            ['state' => 'review', 'monthly_savings' => '', 'currency' => 'EUR'],
            ['state' => 'review', 'monthly_savings' => '5.0000', 'currency' => ''],
        ]);
        $this->assertSame(['USD' => 100.0, 'EUR' => 15.0], $totals['identified']);
        $this->assertSame(['EUR' => 7.0], $totals['achieved']);
        $this->assertSame('USD', RecommendationMath::mainCurrency($totals));
        $this->assertSame('', RecommendationMath::mainCurrency(['identified' => [], 'achieved' => []]));
    }

    public function testKeyIsAStableHash(): void
    {
        $this->assertSame(64, strlen(RecommendationMath::key('x')));
        $this->assertSame(RecommendationMath::key('x'), RecommendationMath::key('x'));
        $this->assertNotSame(RecommendationMath::key('x'), RecommendationMath::key('y'));
    }
    public function testLevelKindReadsEffortForAwsAndImpactForAzure(): void
    {
        // AWS implementationEffort : un effort faible est une bonne nouvelle.
        $this->assertSame('ok', RecommendationMath::levelKind('aws', 'VeryLow'));
        $this->assertSame('warning', RecommendationMath::levelKind('aws', 'Medium'));
        $this->assertSame('danger', RecommendationMath::levelKind('aws', 'VeryHigh'));
        // Azure impact : un impact fort est une bonne nouvelle.
        $this->assertSame('ok', RecommendationMath::levelKind('azure', 'High'));
        $this->assertSame('neutral', RecommendationMath::levelKind('azure', 'Low'));
        $this->assertSame('neutral', RecommendationMath::levelKind('aws', 'Unknown'));
    }

    public function testDistinctTargetHidesARepeatedSummary(): void
    {
        $summary = 'Right-size underutilized VMs';
        $this->assertSame('', RecommendationMath::distinctTarget($summary, 'right-size underutilized VMs.'));
        $this->assertSame('t4g.small', RecommendationMath::distinctTarget('t3.large', 't4g.small'));
        $this->assertSame('', RecommendationMath::distinctTarget('', ''));
    }
}
