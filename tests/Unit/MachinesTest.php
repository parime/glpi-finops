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

use GlpiPlugin\Finops\Virtual\Machines;
use GlpiPlugin\Finops\Virtual\PriceGrid;
use PHPUnit\Framework\TestCase;

/**
 * @phpstan-import-type Vm from Machines
 */
final class MachinesTest extends TestCase
{
    private const UUID = '5a1f0c3e-7d42-4b7e-9c55-0d6f3a2b1c10';

    /**
     * @param array<string, mixed> $values
     * @return Vm
     */
    private static function vm(array $values = []): array
    {
        /** @var Vm $vm */
        $vm = $values + [
            'ref' => 'qemu/100', 'uuid' => self::UUID, 'name' => 'web', 'type' => 'vm', 'power' => 'on',
            'host' => 'pve-a', 'cluster' => '', 'vcpu' => 4, 'memory_mb' => 8192, 'disk_mb' => 102400,
            'unknown_disks' => 0, 'readable' => true,
        ];

        return $vm;
    }

    public function testMissingPriceIsNeverZero(): void
    {
        $vm = self::vm();
        $this->assertSame(66.0, (new PriceGrid(10.0, 2.0, 0.1))->monthlyCost($vm));
        $this->assertSame(0.0, (new PriceGrid(0.0, 0.0, 0.0))->monthlyCost($vm));
        $this->assertNull((new PriceGrid(10.0, 2.0, null))->monthlyCost($vm));
        $this->assertNull((new PriceGrid(null, 2.0, 0.1))->monthlyCost($vm));
        // Éteinte : seul le prix du disque est nécessaire.
        $this->assertSame(10.0, (new PriceGrid(null, null, 0.1))->monthlyCost(self::vm(['power' => 'off'])));
        // État inconnu : la machine n'est pas éteinte, tout compte.
        $this->assertSame(66.0, (new PriceGrid(10.0, 2.0, 0.1))->monthlyCost(self::vm(['power' => 'unknown'])));
    }

    public function testSpecificPricesCompleteTheGeneralGrid(): void
    {
        $grid = (new PriceGrid(20.0, null, null))->orElse(new PriceGrid(10.0, 2.0, null));
        $this->assertSame([20.0, 2.0, null], [$grid->vcpu, $grid->ramGb, $grid->diskGb]);
        $row = PriceGrid::fromRow(['price_vcpu' => '1.500000', 'price_ram_gb' => null]);
        $this->assertSame([1.5, null, null], [$row->vcpu, $row->ramGb, $row->diskGb]);
    }

    public function testPricesAreParsed(): void
    {
        $this->assertNull(PriceGrid::parse('  '));
        $this->assertSame('0.000000', PriceGrid::parse('0'));
        $this->assertSame('2.500000', PriceGrid::parse('2,5'));
        foreach (['-1', 'abc', '1000001'] as $wrong) {
            $this->assertFalse(PriceGrid::parse($wrong));
        }
    }

    public function testDaysOfAMonthAddUpToTheMonthlyPrice(): void
    {
        $this->assertSame(1.0, PriceGrid::dailyCost(31.0, '2026-12-05'));
        $this->assertSame(1.0, PriceGrid::dailyCost(28.0, '2026-02-05'));
        $this->assertEqualsWithDelta(66.0, 30 * PriceGrid::dailyCost(66.0, '2026-11-01'), 0.001);
    }

    public function testRowsAreKeyedPerPlatformMachineAndDay(): void
    {
        $grid = static fn (array $vm): PriceGrid => new PriceGrid(10.0, 2.0, 0.1);
        $rows = static fn (array $vm, int $platform, string $day): array => Machines::costRows(
            Machines::price([$vm], $platform, $grid),
            'proxmox',
            'Proxmox VE',
            'Site A',
            $platform,
            'EUR',
            $day
        );
        $row = $rows(self::vm(), 7, '2026-11-03')[0];
        $this->assertSame(['2026-11-03', '2026-11', 'proxmox', 'Proxmox VE virtual machine', self::UUID, '2.200000'], [
            $row['usage_date'], $row['usage_month'], $row['provider'], $row['service'], $row['resource'], $row['cost'],
        ]);
        $this->assertStringContainsString('"power":"on"', $row['tags']);
        $renamed = $rows(self::vm(['name' => 'autre']), 7, '2026-11-03')[0];
        $this->assertSame($row['source_key'], $renamed['source_key']);
        $this->assertNotSame($row['source_key'], $rows(self::vm(), 7, '2026-11-04')[0]['source_key']);
        $this->assertNotSame($row['source_key'], $rows(self::vm(), 8, '2026-11-03')[0]['source_key']);
        $container = self::vm(['type' => 'lxc', 'uuid' => '', 'ref' => 'lxc/200', 'name' => 'dns']);
        $lxc = $rows($container, 7, '2026-11-03')[0];
        $this->assertSame(['7/lxc/200/dns', 'Proxmox VE container (LXC)'], [$lxc['resource'], $lxc['service']]);
        $this->assertSame([], $rows(self::vm(['readable' => false]), 7, '2026-11-03'), 'nothing is estimated');
    }

    public function testSharedUuidIdentifiesNoMachine(): void
    {
        $priced = Machines::price(
            [self::vm(), self::vm(['ref' => 'qemu/101', 'name' => 'copie'])],
            7,
            static fn (array $vm): PriceGrid => new PriceGrid(null, null, null)
        );
        $this->assertSame(['7/qemu/100/web', '7/qemu/101/copie'], array_column($priced, 'resource'));
        $this->assertSame(['', ''], array_column($priced, 'uuid'));
        $this->assertSame([null, null], array_column($priced, 'monthly'));
    }

    public function testUuidIsNormalizedOrEmpty(): void
    {
        $this->assertSame(self::UUID, Machines::uuid('{' . strtoupper(self::UUID) . '}'));
        $this->assertSame('', Machines::uuid('00000000-0000-0000-0000-000000000000'));
        $this->assertSame('', Machines::uuid('host-12'));
    }

    public function testMissingDaysStartAtTheFirstReading(): void
    {
        $read = ['2026-11-28', '2026-11-30', '2026-12-02'];
        $this->assertSame(['2026-11-29'], Machines::missingDays($read, '2026-11', $read[0], '2026-12-03'));
        $this->assertSame(
            ['2026-12-01', '2026-12-03'],
            Machines::missingDays($read, '2026-12', $read[0], '2026-12-03')
        );
    }
}
