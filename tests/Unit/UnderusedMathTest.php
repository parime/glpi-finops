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

use GlpiPlugin\Finops\UnderusedMath;
use PHPUnit\Framework\TestCase;

/**
 * Ressources sous-utilisées (issue #8) : constats calculés sur des données fictives, sans base.
 */
final class UnderusedMathTest extends TestCase
{
    private const TODAY = '2026-03-20';
    private const SETTINGS = ['cpu_threshold' => 5, 'days' => 14, 'rightsizing' => 50];

    /**
     * Lignes quotidiennes du 1er au 15 mars, à $cost par jour, avec des étiquettes.
     *
     * @param array<string, string> $tags
     * @return list<array{usage_date: string, cost: float, currency: string, tags: array<string, string>}>
     */
    private static function daily(float $cost, array $tags = [], int $days = 15): array
    {
        $lines = [];
        for ($day = 1; $day <= $days; $day++) {
            $lines[] = ['usage_date' => sprintf('2026-03-%02d', $day), 'cost' => $cost, 'currency' => 'EUR',
                'tags' => $tags];
        }

        return $lines;
    }

    /**
     * @param array<string, string> $tags
     * @return array{last_seen: string, service: string, resource: string, tags: array<string, string>}
     */
    private static function resource(
        array $tags = [],
        string $service = 'Compute',
        string $lastSeen = '2026-03-15'
    ): array {
        return ['last_seen' => $lastSeen, 'service' => $service, 'resource' => 'vm-test-1', 'tags' => $tags];
    }

    public function testStoppedMachineStillBilledIsReportedWithItsWholeMonthlyCost(): void
    {
        $finding = UnderusedMath::evaluate(
            self::resource(['Power' => 'OFF']),
            self::daily(2.0),
            self::SETTINGS,
            self::TODAY
        );
        $this->assertNotNull($finding);
        $this->assertSame(UnderusedMath::STOPPED, $finding['detection']);
        $this->assertSame(['state' => 'off'], $finding['evidence']);
        // Quinze jours connus à 2 EUR : 30 EUR sur les 30 derniers jours.
        $this->assertSame(30.0, $finding['monthly_cost']);
        $this->assertSame(30.0, $finding['saving']);
        $this->assertSame('EUR', $finding['currency']);
    }

    public function testRunningMachineWithoutUsageDataIsNotReported(): void
    {
        $this->assertNull(UnderusedMath::evaluate(
            self::resource(['power' => 'on']),
            self::daily(2.0),
            self::SETTINGS,
            self::TODAY
        ));
        $this->assertNull(UnderusedMath::evaluate(self::resource(), self::daily(2.0), self::SETTINGS, self::TODAY));
    }

    public function testNotBilledOrOldResourcesAreIgnored(): void
    {
        // Coût nul : rien à économiser.
        $this->assertNull(UnderusedMath::evaluate(
            self::resource(['power' => 'off']),
            self::daily(0.0),
            self::SETTINGS,
            self::TODAY
        ));
        // Plus vue depuis plus de 45 jours : plus facturée.
        $old = [['usage_date' => '2026-01-10', 'cost' => 5.0, 'currency' => 'EUR', 'tags' => []]];
        $this->assertNull(UnderusedMath::evaluate(
            self::resource(['power' => 'off'], 'Compute', '2026-01-10'),
            $old,
            self::SETTINGS,
            self::TODAY
        ));
    }

    public function testUnattachedDiskAndUnusedIpAreTellApartByTheService(): void
    {
        $disk = UnderusedMath::evaluate(
            self::resource(['attached' => 'no'], 'Block storage'),
            self::daily(1.0),
            self::SETTINGS,
            self::TODAY
        );
        $this->assertSame(UnderusedMath::UNATTACHED, $disk['detection'] ?? null);
        $ip = UnderusedMath::evaluate(
            self::resource(['state' => 'unassociated'], 'Public IP address'),
            self::daily(0.1),
            self::SETTINGS,
            self::TODAY
        );
        $this->assertSame(UnderusedMath::UNUSED_IP, $ip['detection'] ?? null);
        $this->assertSame(1.5, $ip['saving'] ?? null);
        // Disque attaché : rien.
        $this->assertNull(UnderusedMath::evaluate(
            self::resource(['attached' => 'yes'], 'Block storage'),
            self::daily(1.0),
            self::SETTINGS,
            self::TODAY
        ));
    }

    public function testLowCpuAverageOverTheWindowSavesTheRightsizingShare(): void
    {
        // CPU à 2 % les jours 2 à 15 (le 1er est hors de la fenêtre de 14 jours) : sous 5 %.
        $lines = self::daily(4.0, ['cpu_avg' => '2']);
        $lines[0]['tags'] = ['cpu_avg' => '90'];
        $finding = UnderusedMath::evaluate(self::resource(), $lines, self::SETTINGS, self::TODAY);
        $this->assertSame(UnderusedMath::LOW_CPU, $finding['detection'] ?? null);
        $this->assertSame(['cpu' => 2.0, 'days' => 14, 'window' => 14, 'threshold' => 5], $finding['evidence']);
        $this->assertSame(60.0, $finding['monthly_cost']);
        $this->assertSame(30.0, $finding['saving']);

        // Seuil à 1 % : plus de constat.
        $this->assertNull(UnderusedMath::evaluate(
            self::resource(),
            $lines,
            ['cpu_threshold' => 1] + self::SETTINGS,
            self::TODAY
        ));
        // Valeurs illisibles ou hors de 0..100 : ignorées, donc rien de mesurable.
        $this->assertNull(UnderusedMath::evaluate(
            self::resource(),
            self::daily(4.0, ['cpu_avg' => 'n/a']),
            self::SETTINGS,
            self::TODAY
        ));
        $this->assertNull(UnderusedMath::evaluate(
            self::resource(),
            self::daily(4.0, ['cpu' => '250']),
            self::SETTINGS,
            self::TODAY
        ));
    }

    public function testBilledWithoutUsageNeedsZeroOnEveryMeasuredDay(): void
    {
        $finding = UnderusedMath::evaluate(
            self::resource(),
            self::daily(3.0, ['usage' => '0']),
            self::SETTINGS,
            self::TODAY
        );
        $this->assertSame(UnderusedMath::NO_USAGE, $finding['detection'] ?? null);
        $this->assertSame(['days' => 14, 'window' => 14], $finding['evidence']);
        $lines = self::daily(3.0, ['usage' => '0']);
        $lines[14]['tags'] = ['usage' => '0,5'];
        $this->assertNull(UnderusedMath::evaluate(self::resource(), $lines, self::SETTINGS, self::TODAY));
    }

    public function testTheClearestFindingWins(): void
    {
        // Arrêtée et sans usage : « arrêtée » d'abord.
        $finding = UnderusedMath::evaluate(
            self::resource(['status' => 'stopped']),
            self::daily(1.0, ['usage' => '0', 'cpu_avg' => '0']),
            self::SETTINGS,
            self::TODAY
        );
        $this->assertSame(UnderusedMath::STOPPED, $finding['detection'] ?? null);
    }

    public function testMonthlyCostKeepsTheCurrencyOfTheLatestLine(): void
    {
        $lines = [
            ['usage_date' => '2026-03-01', 'cost' => 10.0, 'currency' => 'USD', 'tags' => []],
            ['usage_date' => '2026-03-02', 'cost' => 5.0, 'currency' => 'EUR', 'tags' => []],
            ['usage_date' => '2026-03-03', 'cost' => 5.0, 'currency' => 'EUR', 'tags' => []],
            // Hors des 30 derniers jours.
            ['usage_date' => '2026-01-15', 'cost' => 99.0, 'currency' => 'EUR', 'tags' => []],
        ];
        $this->assertSame([10.0, 'EUR'], UnderusedMath::monthlyCost($lines, '2026-03-03'));
        $this->assertSame([0.0, ''], UnderusedMath::monthlyCost([], '2026-03-03'));
    }

    public function testMonthlyLinesOfSangforAreCounted(): void
    {
        // Lecture Sangfor SCP : une ligne par mois datée du 1er, étiquette power.
        $lines = [
            ['usage_date' => '2026-02-01', 'cost' => 12.0, 'currency' => 'EUR', 'tags' => ['power' => 'on']],
            ['usage_date' => '2026-03-01', 'cost' => 8.0, 'currency' => 'EUR', 'tags' => ['power' => 'off']],
        ];
        $finding = UnderusedMath::evaluate(
            self::resource(['power' => 'off'], 'Sangfor HCI virtual machine', '2026-03-01'),
            $lines,
            self::SETTINGS,
            self::TODAY
        );
        $this->assertSame(UnderusedMath::STOPPED, $finding['detection'] ?? null);
        $this->assertSame(8.0, $finding['monthly_cost'] ?? null);
    }

    public function testSignalsSayWhatIsMeasurable(): void
    {
        $this->assertSame(
            ['power' => false, 'attachment' => false, 'usage' => false, 'cpu' => false],
            UnderusedMath::signals(self::resource(['env' => 'prod']), self::daily(1.0), 14)
        );
        $this->assertSame(
            ['power' => true, 'attachment' => true, 'usage' => true, 'cpu' => true],
            UnderusedMath::signals(
                self::resource(['power' => 'running', 'attached' => 'yes']),
                self::daily(1.0, ['usage' => '12', 'cpu_usage' => '40 %']),
                14
            )
        );
    }

    public function testSettingsAreBounded(): void
    {
        $this->assertSame(
            ['cpu_threshold' => 5, 'days' => 14, 'rightsizing' => 50],
            UnderusedMath::settings([])
        );
        $this->assertSame(
            ['cpu_threshold' => 100, 'days' => 1, 'rightsizing' => 0],
            UnderusedMath::settings(
                ['underused_cpu' => '400', 'underused_days' => '-3', 'underused_rightsizing' => '-1']
            )
        );
        $this->assertSame(90, UnderusedMath::settings(['underused_days' => '365'])['days']);
        $this->assertSame(5, UnderusedMath::settings(['underused_cpu' => 'abc'])['cpu_threshold']);
    }

    public function testNumbersAreReadWithCommaOrPercent(): void
    {
        $this->assertSame(3.5, UnderusedMath::number('3,5'));
        $this->assertSame(3.5, UnderusedMath::number(' 3.5 % '));
        $this->assertNull(UnderusedMath::number('high'));
        $this->assertNull(UnderusedMath::number(''));
    }
}
