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

use GlpiPlugin\Finops\AnomalyMath;
use PHPUnit\Framework\TestCase;

/**
 * Anomalies de coût (issue #18) : séries quotidiennes fictives à dates fixes, sans base.
 */
final class AnomalyMathTest extends TestCase
{
    private const SETTINGS = ['factor' => 3.0, 'window' => 28, 'min_amount' => 10.0];

    /**
     * Série du 1er mars au $days mars 2026, coût $cost par jour, avec des valeurs remplacées.
     *
     * @param array<string, float> $overrides
     * @return array<string, float>
     */
    private static function series(float $cost, int $days, array $overrides = []): array
    {
        $daily = [];
        for ($day = 1; $day <= $days; $day++) {
            $daily[sprintf('2026-03-%02d', $day)] = $cost;
        }

        return array_merge($daily, $overrides);
    }

    public function testMedianOfOddAndEvenLists(): void
    {
        $this->assertSame(0.0, AnomalyMath::median([]));
        $this->assertSame(3.0, AnomalyMath::median([5.0, 1.0, 3.0]));
        $this->assertSame(2.5, AnomalyMath::median([4.0, 1.0, 2.0, 3.0]));
    }

    public function testBaselineUsesMadWithAFloorOfTenPercent(): void
    {
        // Écart absolu médian 1 : écart habituel 1,4826.
        $spread = AnomalyMath::baseline([9.0, 10.0, 11.0, 10.0, 9.0, 11.0, 10.0]);
        $this->assertSame(10.0, $spread['baseline']);
        $this->assertEqualsWithDelta(1.4826, $spread['scale'], 0.0001);
        // Série parfaitement stable : écart habituel de 10 % de la référence.
        $flat = AnomalyMath::baseline(array_fill(0, 7, 50.0));
        $this->assertEqualsWithDelta(5.0, $flat['scale'], 0.0001);
        // Série nulle : plancher de 0,01.
        $this->assertSame(0.01, AnomalyMath::baseline(array_fill(0, 7, 0.0))['scale']);
    }

    public function testSpikeIsDetectedWithItsScore(): void
    {
        $daily = self::series(20.0, 20, ['2026-03-20' => 80.0]);
        $found = AnomalyMath::detect($daily, self::SETTINGS, '2026-03-01', '2026-03-20');
        $this->assertCount(1, $found);
        $this->assertSame('2026-03-20', $found[0]['date']);
        $this->assertSame(80.0, $found[0]['amount']);
        $this->assertSame(20.0, $found[0]['baseline']);
        $this->assertSame(60.0, $found[0]['increase']);
        // Écart habituel : 10 % de 20 = 2, score 60 / 2 = 30.
        $this->assertSame(2.0, $found[0]['scale']);
        $this->assertSame(30.0, $found[0]['score']);
        $this->assertSame(AnomalyMath::SEVERITY_STRONG, AnomalyMath::severity($found[0]['score'], 3.0));
    }

    public function testSmallIncreaseBelowMinimumAmountIsIgnored(): void
    {
        // +8 au-dessus d'une référence de 20 : au-dessus de 3 écarts habituels, sous le minimum de 10.
        $daily = self::series(20.0, 20, ['2026-03-20' => 28.0]);
        $this->assertSame([], AnomalyMath::detect($daily, self::SETTINGS, '2026-03-01', '2026-03-20'));
        $this->assertCount(
            1,
            AnomalyMath::detect($daily, ['min_amount' => 5.0] + self::SETTINGS, '2026-03-01', '2026-03-20')
        );
    }

    public function testNoisySeriesNeedsALargerIncrease(): void
    {
        // Coûts qui alternent entre 100 et 140 : référence 120, écart habituel 29,652.
        $daily = [];
        for ($day = 1; $day <= 20; $day++) {
            $daily[sprintf('2026-03-%02d', $day)] = $day % 2 === 0 ? 140.0 : 100.0;
        }
        // +70 : sous 3 x 29,652.
        $daily['2026-03-21'] = 190.0;
        $this->assertSame([], AnomalyMath::detect($daily, self::SETTINGS, '2026-03-21', '2026-03-21'));
        $daily['2026-03-21'] = 220.0;
        $found = AnomalyMath::detect($daily, self::SETTINGS, '2026-03-21', '2026-03-21');
        $this->assertCount(1, $found);
        $this->assertSame(AnomalyMath::SEVERITY_MODERATE, AnomalyMath::severity($found[0]['score'], 3.0));
    }

    public function testDecreaseIsNeverAnAnomaly(): void
    {
        $daily = self::series(100.0, 20, ['2026-03-20' => 1.0]);
        $this->assertSame([], AnomalyMath::detect($daily, self::SETTINGS, '2026-03-01', '2026-03-20'));
    }

    public function testShortHistoryIsNotEvaluated(): void
    {
        // Sept jours d'historique au moins : le 7 mars n'en a que six.
        $daily = self::series(10.0, 6, ['2026-03-07' => 500.0]);
        $this->assertSame([], AnomalyMath::detect($daily, self::SETTINGS, '2026-03-01', '2026-03-07'));
        $daily = self::series(10.0, 7, ['2026-03-08' => 500.0]);
        $this->assertCount(1, AnomalyMath::detect($daily, self::SETTINGS, '2026-03-01', '2026-03-08'));
    }

    public function testMissingDaysCountAsZeroAfterTheFirstKnownDay(): void
    {
        // Coût tous les deux jours : les jours sans ligne comptent 0, la référence est basse.
        $daily = [];
        for ($day = 1; $day <= 19; $day += 2) {
            $daily[sprintf('2026-03-%02d', $day)] = 30.0;
        }
        $daily['2026-03-21'] = 30.0;
        $found = AnomalyMath::detect($daily, self::SETTINGS, '2026-03-21', '2026-03-21');
        // Médiane de dix 30 et dix 0 = 15 ; écart absolu médian 15, écart habituel 22,239 : 30 reste normal.
        $this->assertSame([], $found);
    }

    public function testOnlyTheRequestedDaysAreReturned(): void
    {
        $daily = self::series(20.0, 25, ['2026-03-15' => 90.0, '2026-03-25' => 95.0]);
        $found = AnomalyMath::detect($daily, self::SETTINGS, '2026-03-20', '2026-03-25');
        $this->assertSame(['2026-03-25'], array_column($found, 'date'));
    }

    public function testWindowLimitsTheHistory(): void
    {
        // Coût de 100 jusqu'au 10 mars, puis 20 : avec une fenêtre de 7 jours, le 20 mars à 60 est une
        // anomalie ; avec 28 jours, la médiane inclut les jours à 100.
        $daily = [];
        for ($day = 1; $day <= 19; $day++) {
            $daily[sprintf('2026-03-%02d', $day)] = $day <= 10 ? 100.0 : 20.0;
        }
        $daily['2026-03-20'] = 60.0;
        $this->assertCount(
            1,
            AnomalyMath::detect($daily, ['window' => 7] + self::SETTINGS, '2026-03-20', '2026-03-20')
        );
        $this->assertSame([], AnomalyMath::detect($daily, self::SETTINGS, '2026-03-20', '2026-03-20'));
    }

    public function testSettingsAreBounded(): void
    {
        $this->assertSame(
            ['factor' => 3.0, 'window' => 28, 'min_amount' => 10.0, 'notify' => false],
            AnomalyMath::settings([])
        );
        $this->assertSame(
            ['factor' => 20.0, 'window' => 7, 'min_amount' => 0.0, 'notify' => true],
            AnomalyMath::settings([
                'anomaly_factor'     => '99',
                'anomaly_window'     => '2',
                'anomaly_min_amount' => '-5',
                'anomaly_notify'     => '1',
            ])
        );
        $this->assertSame(2.5, AnomalyMath::settings(['anomaly_factor' => '2.54'])['factor']);
        $this->assertSame(3.0, AnomalyMath::settings(['anomaly_factor' => 'abc'])['factor']);
    }
}
