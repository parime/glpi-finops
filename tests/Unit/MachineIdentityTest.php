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

use GlpiPlugin\Finops\MachineIdentity;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Machines virtuelles reconnues parmi les ressources facturées (issue #261). Données fictives.
 */
final class MachineIdentityTest extends TestCase
{
    private const AZURE = '/subscriptions/11111111-1111-1111-1111-111111111111/resourceGroups/rg-demo/providers/';
    private const UUID = '4c4c4544-0000-2010-8020-80c04f202020';

    /**
     * @return array<string, array{0: bool, 1: string, 2: string, 3: string}>
     */
    public static function resources(): array
    {
        return [
            'aws'              => [true, 'aws', 'AmazonEC2', 'i-0abc123456789def0'],
            'aws arn'          => [true, 'aws', '', 'arn:aws:ec2:eu-west-3:123456789012:instance/i-0abc123456789def0'],
            'outscale'         => [true, 'outscale', 'TinaOS-FCU', 'i-12345678'],
            'aws volume'       => [false, 'aws', 'AmazonEC2', 'vol-0abc123456789def0'],
            'aws wrong length' => [false, 'aws', 'AmazonEC2', 'i-0abc'],
            'azure'            => [true, 'azure', '', self::AZURE . 'Microsoft.Compute/virtualMachines/vm-1'],
            'azure lower case' => [true, 'azure', '', self::AZURE . 'microsoft.compute/virtualmachines/vm-1'],
            'azure extension'  => [
                false, 'azure', '', self::AZURE . 'Microsoft.Compute/virtualMachines/vm-1/extensions/agent',
            ],
            'azure disk'       => [false, 'azure', '', self::AZURE . 'Microsoft.Compute/disks/disk-1'],
            'gcp'              => [true, 'gcp', '', '//compute.googleapis.com/projects/1/zones/z/instances/42'],
            'gcp singular'     => [true, 'gcp', '', '//compute.googleapis.com/projects/1/zones/z/instance/42'],
            'gcp database'     => [false, 'gcp', '', '//sqladmin.googleapis.com/projects/1/instances/42'],
            'ovh'              => [true, 'ovhcloud', 'Public Cloud instance b3-8', self::UUID],
            'ovh bandwidth'    => [false, 'ovhcloud', 'Public Cloud instanceBandwidth', self::UUID],
            'proxmox'          => [true, 'proxmox', 'Proxmox VE virtual machine', '1/qemu/100/web'],
            'lxc'              => [false, 'proxmox', 'Proxmox VE container (LXC)', '1/lxc/101/dns'],
            'no resource'      => [false, 'proxmox', 'Proxmox VE virtual machine', ''],
        ];
    }

    #[DataProvider('resources')]
    public function testOnlyDocumentedFormatsAreMachines(
        bool $expected,
        string $provider,
        string $service,
        string $resource
    ): void {
        $this->assertSame($expected, MachineIdentity::isMachine($provider, $service, $resource));
    }

    public function testNameComesFromTheProviderThenFromTheIdentifier(): void
    {
        $azure = self::AZURE . 'Microsoft.Compute/virtualMachines/vm-1';
        $this->assertSame('web-01', MachineIdentity::name('i-12345678', ['Name' => 'web-01']));
        $this->assertSame('scp-01', MachineIdentity::name(self::UUID, ['vm' => 'scp-01']));
        $this->assertSame('vm-1', MachineIdentity::name($azure, []));
        $this->assertSame('i-12345678', MachineIdentity::name('i-12345678', []));
        $this->assertSame(255, mb_strlen(MachineIdentity::name('i-12345678', ['name' => str_repeat('é', 300)])));
    }

    public function testUuidOnlyWhenTheIdentifierIsOne(): void
    {
        $this->assertSame(self::UUID, MachineIdentity::uuid(strtoupper(self::UUID)));
        $this->assertSame('', MachineIdentity::uuid('i-12345678'));
    }
}
