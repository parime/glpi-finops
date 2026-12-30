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

use GlpiPlugin\Finops\OpenCost\AllocationReader;
use GlpiPlugin\Finops\OpenCostMath;
use PHPUnit\Framework\TestCase;

final class OpenCostMathTest extends TestCase
{
    /**
     * @return array<string, array{kind: string, cluster: string, namespace: string, controller_kind: string,
     *     controller: string, cost: float}>
     */
    private static function items(float $idle = 4.0): array
    {
        $item = static fn (string $kind, string $namespace, string $controller, float $cost): array => [
            'kind' => $kind, 'cluster' => 'c1', 'namespace' => $namespace,
            'controller_kind' => $controller === '' ? '' : 'deployment', 'controller' => $controller, 'cost' => $cost,
        ];

        return [
            'web'  => $item(AllocationReader::KIND_WORKLOAD, 'shop', 'web', 3.0),
            'db'   => $item(AllocationReader::KIND_WORKLOAD, 'shop', '', 1.0),
            'blog' => $item(AllocationReader::KIND_WORKLOAD, 'blog', 'web', 4.0),
            'idle' => $item(AllocationReader::KIND_IDLE, AllocationReader::IDLE, '', $idle),
        ];
    }

    public function testIdleIsKeptApartOrSharedWithoutChangingTheTotal(): void
    {
        $this->assertSame(self::items(), OpenCostMath::withIdle(self::items(), OpenCostMath::IDLE_SEPARATE));
        $shared = OpenCostMath::withIdle(self::items(), OpenCostMath::IDLE_SHARED);
        $this->assertSame(['web' => 4.5, 'db' => 1.5, 'blog' => 6.0], array_map(
            static fn (array $item): float => $item['cost'],
            $shared
        ));
        // Rien d'autre que l'inutilisé : il reste visible.
        $only = ['idle' => self::items()['idle']];
        $this->assertSame($only, OpenCostMath::withIdle($only, OpenCostMath::IDLE_SHARED));
    }

    public function testShareAlwaysGivesBackTheAmount(): void
    {
        $parts = OpenCostMath::share(100.0, ['a' => 1.0, 'b' => 1.0, 'zero' => 0.0, 'c' => 1.0]);
        $this->assertSame(['a', 'b', 'c'], array_keys($parts));
        $this->assertSame(100.0, round(array_sum($parts), 10));
        $this->assertEqualsWithDelta(-5.0, OpenCostMath::share(-10.0, ['a' => 2.0, 'b' => 2.0])['a'], 1e-9);
        $this->assertSame([], OpenCostMath::share(100.0, []));
    }

    public function testCostRowsOnePerWorkloadWithStableKeys(): void
    {
        $rows = OpenCostMath::costRows(self::items(), OpenCostMath::IDLE_SEPARATE, 'USD', 'prod', 7, '2026-01');
        $this->assertCount(4, $rows);
        $this->assertSame(12.0, array_sum(array_map(static fn (array $row): float => (float) $row['cost'], $rows)));
        $this->assertSame(
            ['opencost', 'prod', 'shop', 'opencost-7/c1/shop', '2026-01-01', 'USD'],
            [$rows[0]['provider'], $rows[0]['account'], $rows[0]['service'], $rows[0]['resource'],
                $rows[0]['usage_date'], $rows[0]['currency']]
        );
        $this->assertSame(
            ['controller' => 'deployment:web', 'namespace' => 'shop'],
            json_decode($rows[0]['tags'], true)
        );
        $this->assertSame('', $rows[3]['resource'], 'idle is not a resource');
        $this->assertCount(4, array_unique(array_column($rows, 'source_key')));

        $shared = OpenCostMath::costRows(self::items(), OpenCostMath::IDLE_SHARED, 'USD', 'renamed', 7, '2026-01');
        $this->assertSame(
            array_slice(array_column($rows, 'source_key'), 0, 3),
            array_column($shared, 'source_key'),
            'neither the name nor the idle choice changes the key'
        );
        $this->assertCount(3, OpenCostMath::costRows(self::items(0.0), 'separate', 'USD', 'prod', 7, '2026-01'));
    }

    public function testNamespacesAndResources(): void
    {
        $rows = OpenCostMath::byNamespace(self::items());
        $this->assertSame(["c1\x1Fshop", "c1\x1Fblog", "c1\x1F__idle__"], array_keys($rows));
        $this->assertSame(4.0, $rows["c1\x1Fshop"]['cost']);
        $this->assertSame('opencost-3/shop', OpenCostMath::resource(3, '', 'shop'));
        $this->assertNotSame(OpenCostMath::resource(3, 'c', 'shop'), OpenCostMath::resource(4, 'c', 'shop'));
    }

    public function testPeriodsNeverCrossAMonth(): void
    {
        $this->assertSame([
            ['2026-01-20', '2026-01-27'], ['2026-01-27', '2026-02-01'], ['2026-02-01', '2026-02-03'],
        ], OpenCostMath::chunks('2026-01-20', '2026-02-03'));
        $this->assertSame([], OpenCostMath::chunks('2026-02-03', '2026-02-03'));
        $this->assertSame('2027-01-01', OpenCostMath::nextMonth('2026-12'));
    }
}
