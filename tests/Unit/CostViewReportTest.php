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

use GlpiPlugin\Finops\CostViewReport;
use GlpiPlugin\Finops\CostViewSender;
use PHPUnit\Framework\TestCase;

/**
 * Vues de coûts (issue #169) : mois des périodes relatives et clé de la période d'envoi.
 */
final class CostViewReportTest extends TestCase
{
    public function testMonthsOfARelativePeriod(): void
    {
        // Dernier jour d'un mois long : « -1 month » ne doit pas sauter février.
        $this->assertSame(['2026-03'], CostViewReport::months(CostViewReport::CURRENT_MONTH, '2026-03-31'));
        $this->assertSame(['2026-02'], CostViewReport::months(CostViewReport::PREVIOUS_MONTH, '2026-03-31'));
        $this->assertSame(['2025-12'], CostViewReport::months(CostViewReport::PREVIOUS_MONTH, '2026-01-01'));
        $year = CostViewReport::months(CostViewReport::LAST_12_MONTHS, '2026-03-31');
        $this->assertCount(12, array_unique($year));
        $this->assertSame(['2025-04', '2026-03'], [$year[0], $year[11]]);
    }

    public function testSendingPeriodChangesOnlyWithTheWeekOrTheMonth(): void
    {
        $key = CostViewSender::periodKey(...);
        // Semaine ISO à cheval sur deux années.
        $this->assertSame('2026-W53', $key(CostViewSender::WEEKLY, '2026-12-28'));
        $this->assertSame('2026-W53', $key(CostViewSender::WEEKLY, '2027-01-03'));
        $this->assertSame('2027-W01', $key(CostViewSender::WEEKLY, '2027-01-04'));
        $this->assertSame('2026-03', $key(CostViewSender::MONTHLY, '2026-03-31'));
        $this->assertSame('closed-2026-02', $key(CostViewSender::CLOSING, '2026-03-31'));
        $this->assertSame('', $key(CostViewSender::NEVER, '2026-03-31'));
    }

    public function testAmountsOfSeveralCurrenciesAreNeverAdded(): void
    {
        $this->assertSame('1 200.00 EUR, 30.50 USD', CostViewReport::totals(['EUR' => 1200.0, 'USD' => 30.5]));
        $this->assertSame('', CostViewReport::totals([]));
    }
}
