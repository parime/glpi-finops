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

use GlpiPlugin\Finops\ContainerCostMath;
use GlpiPlugin\Finops\HostCost;
use GlpiPlugin\Finops\Virtual\PriceGrid;
use PHPUnit\Framework\TestCase;

/**
 * Division of the cost of a host between its containerized services (issue #13).
 */
final class ContainerCostMathTest extends TestCase
{
    private const CORE = ContainerCostMath::CORE;
    private const GIB = ContainerCostMath::GIB;

    /**
     * @return array{tasks: int, cpu: int|null, memory: int|null, cpu_gap: int, memory_gap: int}
     */
    private static function load(
        int $tasks,
        ?float $cpu,
        ?float $memory,
        float $cpuGap = 0,
        float $memoryGap = 0
    ): array {
        return [
            'tasks'      => $tasks,
            'cpu'        => $cpu === null ? null : (int) ($cpu * self::CORE),
            'memory'     => $memory === null ? null : (int) ($memory * self::GIB),
            'cpu_gap'    => (int) ($cpuGap * self::CORE),
            'memory_gap' => (int) ($memoryGap * self::GIB),
        ];
    }

    public function testReservationThenLimitAsInTheInventory(): void
    {
        $this->assertNull(ContainerCostMath::reserved(null));
        $this->assertNull(ContainerCostMath::reserved('not json'));
        $this->assertSame(
            ['cpu' => null, 'memory' => null],
            ContainerCostMath::reserved('{"cpu_request":null,"cpu_limit":0,"mem_request":"12"}')
        );
        $this->assertSame(
            ['cpu' => 250000, 'memory' => 1024],
            ContainerCostMath::reserved('{"cpu_request":250000,"cpu_limit":500000,"mem_request":null,"mem_limit":1024}')
        );
    }

    public function testServicesPayWhatTheyReserveAndTheRestStaysApart(): void
    {
        $split = ContainerCostMath::split(
            ['cpu' => 40.0, 'memory' => 80.0],
            ['cpu' => 4 * self::CORE, 'memory' => 16 * self::GIB],
            [7 => self::load(2, 1.0, 2.0, 0.5, 1.0), 8 => self::load(1, null, 4.0), 9 => self::load(3, null, null)]
        );
        // 7 : 2 cœurs sur 4 (20) et 4 Gio sur 16 (20) ; 8 : 4 Gio sur 16 (20).
        $this->assertEqualsWithDelta(40.0, $split['services'][7]['cost'], 1e-9);
        $this->assertEqualsWithDelta(20.0, $split['services'][7]['oversized'], 1e-9);
        $this->assertEqualsWithDelta(20.0, $split['services'][8]['cost'], 1e-9);
        $this->assertSame(0.0, $split['services'][9]['cost']);
        $this->assertEqualsWithDelta(60.0, $split['rest'], 1e-9);
        $this->assertFalse($split['over']);
    }

    public function testReservationsAboveTheSizeNeverCostMoreThanTheHost(): void
    {
        $split = ContainerCostMath::split(
            ['cpu' => 30.0, 'memory' => 10.0],
            ['cpu' => self::CORE, 'memory' => 4 * self::GIB],
            [1 => self::load(1, 2.0, 1.0), 2 => self::load(1, 1.0, 1.0)]
        );
        $this->assertTrue($split['over']);
        $this->assertEqualsWithDelta(22.5, $split['services'][1]['cost'], 1e-9);
        $this->assertEqualsWithDelta(12.5, $split['services'][2]['cost'], 1e-9);
        $this->assertEqualsWithDelta(5.0, $split['rest'], 1e-9);
        $empty = ContainerCostMath::split(['cpu' => 1.0, 'memory' => 2.0], ['cpu' => 0, 'memory' => 0], []);
        $this->assertSame(['services' => [], 'rest' => 3.0, 'over' => false], $empty);
    }

    public function testOnlyWhatIsReservedAboveTheMeasuredPeakIsOversized(): void
    {
        $reserved = ['cpu' => 1000, 'memory' => 500];
        $usage = ['samples' => 100, 'cpu_samples' => 90, 'cpu' => 400, 'memory' => 600];
        $this->assertSame(['cpu_gap' => 600, 'memory_gap' => 0], ContainerCostMath::gaps($reserved, $usage));
        $this->assertSame(['cpu_gap' => 0, 'memory_gap' => 0], ContainerCostMath::gaps($reserved, null));
        // Processeur trop peu mesuré : pas de conclusion sur lui.
        $this->assertSame(
            ['cpu_gap' => 0, 'memory_gap' => 100],
            ContainerCostMath::gaps($reserved, ['cpu_samples' => 10, 'memory' => 400] + $usage)
        );
        $this->assertSame(
            ['cpu_gap' => 0, 'memory_gap' => 0],
            ContainerCostMath::gaps(['cpu' => null, 'memory' => null], $usage)
        );
    }

    public function testEnvironmentLargerThanProduction(): void
    {
        $this->assertTrue(ContainerCostMath::isProduction(' Production '));
        $this->assertFalse(ContainerCostMath::isProduction('Préproduction'));
        $production = ['cpu' => 100, 'memory' => 100];
        $this->assertTrue(ContainerCostMath::isLarger(['cpu' => 50, 'memory' => 101], $production));
        $this->assertFalse(ContainerCostMath::isLarger(['cpu' => 100, 'memory' => null], $production));
        $this->assertFalse(ContainerCostMath::isLarger(['cpu' => 200, 'memory' => 1], ['cpu' => null, 'memory' => 1]));
    }

    public function testCostOfAMachineIsSeparatedWithItsPrices(): void
    {
        $tags = ['vcpu' => '4', 'memory_gb' => '16', 'disk_gb' => '100', 'power' => 'on'];
        $grid = new PriceGrid(5.0, 2.0, 0.08);
        // 20 + 32 + 8 = 60 par mois : une ligne à 6 garde ces proportions.
        $parts = HostCost::parts(6.0, $tags, $grid);
        $this->assertEqualsWithDelta(['cpu' => 2.0, 'memory' => 3.2, 'disk' => 0.8], $parts, 1e-9);
        $this->assertEqualsWithDelta(
            ['cpu' => 0.0, 'memory' => 0.0, 'disk' => 6.0],
            HostCost::parts(6.0, ['power' => 'off'] + $tags, $grid),
            1e-9
        );
        $half = ['cpu' => 3.0, 'memory' => 3.0, 'disk' => 0.0];
        $this->assertSame($half, HostCost::parts(6.0, $tags, null));
        $this->assertSame($half, HostCost::parts(6.0, $tags, new PriceGrid(5.0, null, 0.08)));
        $this->assertSame($half, HostCost::parts(6.0, $tags, new PriceGrid(0.0, 0.0, 0.0)));
    }
}
