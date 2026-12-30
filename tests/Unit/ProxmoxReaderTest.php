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

use GlpiPlugin\Finops\Tests\Fake\FakeProxmox;
use GlpiPlugin\Finops\Virtual\ProxmoxReader;
use GlpiPlugin\Finops\Virtual\VirtException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ProxmoxReaderTest extends TestCase
{
    private static function reader(FakeProxmox $fake, ?string $secret = null): ProxmoxReader
    {
        return new ProxmoxReader($fake, FakeProxmox::BASE, FakeProxmox::TOKEN, $secret ?? FakeProxmox::secret());
    }

    public function testMachinesHaveTheirAllocationsWithoutTheTemplates(): void
    {
        $fake = new FakeProxmox();
        $vms = array_column(self::reader($fake)->machines(), null, 'ref');
        $this->assertSame(['qemu/100', 'qemu/101', 'lxc/200'], array_keys($vms));
        $this->assertSame([
            'ref' => 'qemu/100', 'uuid' => FakeProxmox::UUID_WEB, 'name' => 'web-fictif-01', 'type' => 'vm',
            'power' => 'on', 'host' => 'pve-a', 'cluster' => '', 'vcpu' => 4, 'memory_mb' => 8192,
            // 32 + 68 Go : ni le CD-ROM, ni le volume détaché, ni les variables EFI.
            'disk_mb' => 102400, 'unknown_disks' => 0, 'readable' => true,
        ], $vms['qemu/100']);
        $this->assertSame(['off', 20480], [$vms['qemu/101']['power'], $vms['qemu/101']['disk_mb']]);
        // Conteneur : 8 + 2 Go, sans le dossier de l'hôte ; pas d'UUID.
        $this->assertSame(['lxc', '', 10240, 0], [
            $vms['lxc/200']['type'], $vms['lxc/200']['uuid'], $vms['lxc/200']['disk_mb'],
            $vms['lxc/200']['unknown_disks'],
        ]);
        foreach ($fake->calls as [$method, $url]) {
            $this->assertSame('GET', $method);
            $this->assertStringStartsWith(FakeProxmox::BASE . '/api2/json/', $url);
        }
    }

    public function testMachineOfAnOfflineNodeIsNotRead(): void
    {
        $fake = new FakeProxmox();
        $fake->nodes['pve-b'] = 'offline';
        $fake->guests[2]['status'] = 'unknown';
        $vms = array_column(self::reader($fake)->machines(), null, 'ref');
        $this->assertTrue($vms['qemu/100']['readable']);
        $this->assertFalse($vms['lxc/200']['readable']);
        $this->assertSame('unknown', $vms['lxc/200']['power']);
        $this->assertSame([], array_filter($fake->calls, static fn ($call) => str_contains($call[1], '/lxc/200/')));
    }

    public function testOneUnreadableMachineDoesNotStopTheOthers(): void
    {
        foreach ([403, 404, 500] as $status) {
            $fake = new FakeProxmox();
            $fake->failures['/nodes/pve-a/qemu/100/config'] = $status;
            $vms = array_column(self::reader($fake)->machines(), null, 'ref');
            $this->assertFalse($vms['qemu/100']['readable']);
            $this->assertTrue($vms['qemu/101']['readable']);
        }
    }

    /**
     * @return array<string, array{array<string, mixed>, int, int}>
     */
    public static function diskConfigurations(): array
    {
        return [
            'units'        => [['scsi0' => 'a:b,size=1T', 'sata1' => 'a:c,size=512M', 'ide0' => 'a:d,size=1048576K'],
                1048576 + 512 + 1024, 0],
            'file key'     => [['virtio0' => 'file=a:b,size=1.5G'], 1536, 0],
            'physical'     => [['scsi0' => '/dev/disk/by-id/fictif', 'scsi1' => 'a:b,size=1G'], 1024, 1],
            'empty cdrom'  => [['ide2' => 'none,media=cdrom', 'scsihw' => 'virtio-scsi-pci'], 0, 0],
            'bind mount'   => [['rootfs' => 'a:b,size=4G', 'mp0' => 'volume=/srv,mp=/srv'], 4096, 0],
        ];
    }

    /**
     * @param array<string, mixed> $config
     */
    #[DataProvider('diskConfigurations')]
    public function testDiskSizesAreAdded(array $config, int $megabytes, int $unknown): void
    {
        $this->assertSame([$megabytes, $unknown], ProxmoxReader::disks($config));
    }

    public function testFailuresAreExplained(): void
    {
        $cases = [
            [new FakeProxmox(), 'autre-' . 'secret', VirtException::R_AUTH],
            [self::failing('/cluster/resources', 403), null, VirtException::R_FORBIDDEN],
            [self::failing('/cluster/resources', 404), null, VirtException::R_NOT_FOUND],
            [self::failing('/cluster/resources', 503), null, VirtException::R_SERVER],
            [self::failing('/cluster/resources', 400), null, VirtException::R_RESPONSE],
        ];
        $empty = new FakeProxmox();
        $empty->guests = [$empty->guests[3]];
        $cases[] = [$empty, null, VirtException::R_EMPTY];
        foreach ($cases as [$fake, $secret, $reason]) {
            try {
                self::reader($fake, $secret)->count();
                $this->fail('A refused read must throw.');
            } catch (VirtException $e) {
                $this->assertSame($reason, $e->reason);
                $this->assertStringNotContainsString('panne', $e->getMessage() . $e->label());
            }
        }
    }

    public function testMissingAccessIsRefusedBeforeAnyCall(): void
    {
        $this->expectException(VirtException::class);
        new ProxmoxReader(new FakeProxmox(), '', FakeProxmox::TOKEN, FakeProxmox::secret());
    }

    private static function failing(string $path, int $status): FakeProxmox
    {
        $fake = new FakeProxmox();
        $fake->failures[$path] = $status;

        return $fake;
    }
}
