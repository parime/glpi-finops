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

use GlpiPlugin\Finops\BudgetMath;
use PHPUnit\Framework\TestCase;

/**
 * Arithmétique des budgets (issue #9) : périodes, projection, niveaux et statut, sans base.
 */
final class BudgetMathTest extends TestCase
{
    public function testPeriodsContainTheDate(): void
    {
        $this->assertSame(
            ['key' => '2026-02', 'start' => '2026-02-01', 'end' => '2026-02-28', 'days' => 28],
            BudgetMath::period(BudgetMath::PERIOD_MONTH, '2026-02-14')
        );
        $this->assertSame(
            ['key' => '2028-02', 'start' => '2028-02-01', 'end' => '2028-02-29', 'days' => 29],
            BudgetMath::period(BudgetMath::PERIOD_MONTH, '2028-02-29 10:00:00')
        );
        $this->assertSame(
            ['key' => '2026-Q4', 'start' => '2026-10-01', 'end' => '2026-12-31', 'days' => 92],
            BudgetMath::period(BudgetMath::PERIOD_QUARTER, '2026-11-29')
        );
        $this->assertSame(
            ['key' => '2026-Q1', 'start' => '2026-01-01', 'end' => '2026-03-31', 'days' => 90],
            BudgetMath::period(BudgetMath::PERIOD_QUARTER, '2026-01-01')
        );
        $this->assertSame(
            ['key' => '2026', 'start' => '2026-01-01', 'end' => '2026-12-31', 'days' => 365],
            BudgetMath::period(BudgetMath::PERIOD_YEAR, '2026-07-04')
        );
        // Période inconnue : mois.
        $this->assertSame('2026-07', BudgetMath::period('weekly', '2026-07-04')['key']);
    }

    public function testProjectionExtendsTheDailyRateToTheWholePeriod(): void
    {
        $period = BudgetMath::period(BudgetMath::PERIOD_MONTH, '2026-03-10');
        // 100 sur 10 jours : 10 par jour, 31 jours.
        $this->assertSame(310.0, BudgetMath::projection(100.0, $period, '2026-03-10', '2026-03-10'));
        // Données en retard : le rythme se calcule jusqu'au dernier jour connu, pas jusqu'à aujourd'hui.
        $this->assertSame(310.0, BudgetMath::projection(100.0, $period, '2026-03-10', '2026-03-25'));
        // Données postérieures à aujourd'hui (jamais en pratique) : bornées à aujourd'hui.
        $this->assertSame(620.0, BudgetMath::projection(100.0, $period, '2026-03-31', '2026-03-05'));
        // Sans donnée dans la période : pas de projection.
        $this->assertNull(BudgetMath::projection(0.0, $period, null, '2026-03-10'));
        $this->assertNull(BudgetMath::projection(50.0, $period, '2026-02-28', '2026-03-10'));
        // Période terminée : la projection vaut le consommé.
        $this->assertSame(100.0, BudgetMath::projection(100.0, $period, '2026-03-31', '2026-04-15'));
    }

    public function testLevelsAndStatus(): void
    {
        $this->assertSame([], BudgetMath::levels(0.0, 50.0, 60.0, 80, 100, true));
        $this->assertSame([], BudgetMath::levels(200.0, 50.0, 150.0, 80, 100, true));
        $this->assertSame(BudgetMath::STATUS_OK, BudgetMath::status([], 150.0));
        $this->assertSame(BudgetMath::STATUS_NO_DATA, BudgetMath::status([], null));

        $levels = BudgetMath::levels(200.0, 50.0, 310.0, 80, 100, true);
        $this->assertSame([BudgetMath::LEVEL_PROJECTION], $levels);
        $this->assertSame(BudgetMath::STATUS_AT_RISK, BudgetMath::status($levels, 310.0));
        // Projection non surveillée.
        $this->assertSame([], BudgetMath::levels(200.0, 50.0, 310.0, 80, 100, false));

        $levels = BudgetMath::levels(120.0, 100.0, 310.0, 80, 100, true);
        $this->assertSame([BudgetMath::LEVEL_WARNING, BudgetMath::LEVEL_PROJECTION], $levels);
        $this->assertSame(BudgetMath::STATUS_WARNING, BudgetMath::status($levels, 310.0));

        // Dépassé : la projection n'est plus notée à part.
        $levels = BudgetMath::levels(90.0, 100.0, 310.0, 80, 100, true);
        $this->assertSame([BudgetMath::LEVEL_WARNING, BudgetMath::LEVEL_EXCEEDED], $levels);
        $this->assertSame(BudgetMath::STATUS_EXCEEDED, BudgetMath::status($levels, 310.0));

        // Seuil de dépassement au-dessus de 100 % (tolérance) : 105 % consommés, seuil 110.
        $this->assertSame([BudgetMath::LEVEL_WARNING], BudgetMath::levels(100.0, 105.0, null, 80, 110, true));
    }

    public function testRatioAndThresholdAreBounded(): void
    {
        $this->assertSame(0, BudgetMath::ratio(0.0, 10.0));
        $this->assertSame(83, BudgetMath::ratio(120.0, 100.0));
        $this->assertSame(250, BudgetMath::ratio(40.0, 100.0));
        $this->assertSame(80, BudgetMath::threshold(null, 80));
        $this->assertSame(80, BudgetMath::threshold('abc', 80));
        $this->assertSame(75, BudgetMath::threshold('75', 80));
        $this->assertSame(BudgetMath::MIN_THRESHOLD, BudgetMath::threshold(-5, 80));
        $this->assertSame(BudgetMath::MAX_THRESHOLD, BudgetMath::threshold(9999, 80));
    }

    public function testTicketLevelFollowsTheStatus(): void
    {
        $this->assertSame(BudgetMath::LEVEL_EXCEEDED, BudgetMath::ticketLevel(BudgetMath::STATUS_EXCEEDED));
        $this->assertSame(BudgetMath::LEVEL_WARNING, BudgetMath::ticketLevel(BudgetMath::STATUS_WARNING));
        $this->assertSame(BudgetMath::LEVEL_PROJECTION, BudgetMath::ticketLevel(BudgetMath::STATUS_AT_RISK));
        $this->assertNull(BudgetMath::ticketLevel(BudgetMath::STATUS_OK));
        $this->assertNull(BudgetMath::ticketLevel(BudgetMath::STATUS_NO_DATA));
        $this->assertNull(BudgetMath::ticketLevel('unknown'));
    }
}
