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

use GlpiPlugin\Finops\Tests\Fake\FakeVsphere;
use GlpiPlugin\Finops\Virtual\VirtException;
use GlpiPlugin\Finops\Virtual\VsphereReader;
use PHPUnit\Framework\TestCase;

final class VsphereReaderTest extends TestCase
{
    private static function reader(FakeVsphere $fake, ?string $password = null): VsphereReader
    {
        return new VsphereReader($fake, FakeVsphere::BASE, FakeVsphere::USER, $password ?? FakeVsphere::password());
    }

    public function testMachinesHaveTheirAllocationsHostAndCluster(): void
    {
        $fake = new FakeVsphere();
        $vms = array_column(self::reader($fake)->machines(), null, 'ref');
        $this->assertSame([
            'ref' => 'vm-101', 'uuid' => FakeVsphere::UUID_WEB, 'name' => 'web-vsphere-01', 'type' => 'vm',
            'power' => 'on', 'host' => 'esx-1.example.test', 'cluster' => 'CL-A', 'vcpu' => 4, 'memory_mb' => 8192,
            'disk_mb' => 61440, 'unknown_disks' => 0, 'readable' => true,
        ], $vms['vm-101']);
        $this->assertSame(['off', 4096, 10240, 1], [
            $vms['vm-102']['power'], $vms['vm-102']['memory_mb'], $vms['vm-102']['disk_mb'],
            $vms['vm-102']['unknown_disks'],
        ]);
        $this->assertSame(['off', 'esx-2.example.test', '', ''], [
            $vms['vm-103']['power'], $vms['vm-103']['host'], $vms['vm-103']['cluster'], $vms['vm-103']['uuid'],
        ]);
        // Lecture seule : hors ouverture et fermeture de la session, uniquement des GET.
        $others = array_filter($fake->calls, static fn (array $call): bool => $call[0] !== 'GET');
        $this->assertSame(
            [['POST', FakeVsphere::BASE . '/api/session'], ['DELETE', FakeVsphere::BASE . '/api/session']],
            array_values($others)
        );
        $this->assertSame(0, $fake->sessions, 'the session is closed');
    }

    public function testConnectionTestReadsNoDetail(): void
    {
        $fake = new FakeVsphere();
        $this->assertSame(3, self::reader($fake)->count());
        $this->assertNotContains(['GET', FakeVsphere::BASE . '/api/vcenter/vm/vm-101'], $fake->calls);
    }

    public function testMachineMovedDuringTheReadingIsSeenOnce(): void
    {
        $fake = new FakeVsphere();
        $fake->hosts['host-11']['vms'][] = 'vm-101';
        $this->assertCount(3, self::reader($fake)->machines());
    }

    public function testOneUnreadableMachineDoesNotStopTheOthers(): void
    {
        $fake = new FakeVsphere();
        $fake->failures['/api/vcenter/vm/vm-101'] = 403;
        unset($fake->vms['vm-103']['cpu']);
        $vms = array_column(self::reader($fake)->machines(), null, 'ref');
        $this->assertSame([false, true, false], [
            $vms['vm-101']['readable'], $vms['vm-102']['readable'], $vms['vm-103']['readable'],
        ]);
        $this->assertSame('on', $vms['vm-101']['power']);
    }

    public function testFailuresAreExplainedAndTheSessionIsClosed(): void
    {
        $empty = new FakeVsphere();
        $empty->hosts = [];
        $list = new FakeVsphere();
        $list->failures['/api/vcenter/host'] = 503;
        $old = new FakeVsphere();
        $old->failures['/api/session'] = 404;
        $cases = [
            [new FakeVsphere(), 'autre-' . 'secret', VirtException::R_AUTH],
            [$empty, null, VirtException::R_EMPTY],
            [$list, null, VirtException::R_SERVER],
            [$old, null, VirtException::R_NOT_FOUND],
        ];
        foreach ($cases as [$fake, $password, $reason]) {
            try {
                self::reader($fake, $password)->machines();
                $this->fail('A refused read must throw.');
            } catch (VirtException $e) {
                $this->assertSame($reason, $e->reason);
                $this->assertStringNotContainsString('panne', $e->getMessage() . $e->label());
            }
            $this->assertSame(0, $fake->sessions);
        }
    }

    public function testMissingAccessIsRefusedBeforeAnyCall(): void
    {
        $this->expectException(VirtException::class);
        new VsphereReader(new FakeVsphere(), FakeVsphere::BASE, '', FakeVsphere::password());
    }
}
