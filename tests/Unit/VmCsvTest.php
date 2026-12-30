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

use GlpiPlugin\Finops\Virtual\VmCsv;
use PHPUnit\Framework\TestCase;

final class VmCsvTest extends TestCase
{
    private const TODAY = '2026-12-10';
    private const ID = '1c0d5e2a-8f4b-4d37-9a61-2b7e5c9f0a01';
    private const UUID = '7e3a9c10-4b2d-4f86-8d15-6a0c3e9b7f21';

    /**
     * Fichier tel que l'écrit Export-Csv : marque d'ordre, guillemets partout, guillemets doublés.
     *
     * @param array<string, string> ...$rows Valeurs différentes de la machine de base.
     */
    private static function csv(array ...$rows): string
    {
        $lines = ['"' . implode('","', VmCsv::COLUMNS) . '"'];
        foreach ($rows as $row) {
            $values = array_replace(array_fill_keys(VmCsv::COLUMNS, ''), [
                'collected_on' => self::TODAY, 'host' => 'HV-1', 'cluster' => 'HVC', 'vm_id' => self::ID,
                'uuid' => '{' . strtoupper(self::UUID) . '}', 'name' => 'appli', 'state' => 'Running', 'vcpu' => '4',
                'memory_mb' => '8192', 'disk_mb' => '61440', 'unread_disks' => '1',
            ], $row);
            $lines[] = '"' . implode('","', str_replace('"', '""', $values)) . '"';
        }

        return "\xEF\xBB\xBF" . implode("\r\n", $lines) . "\r\n";
    }

    public function testMachinesAreRead(): void
    {
        $content = self::csv(['name' => 'appli; "fictive"'], ['vm_id' => 'b', 'host' => 'HV-2']);
        $file = VmCsv::parse($content, self::TODAY);
        $this->assertSame(['', self::TODAY, ['HV-1', 'HV-2'], 0], [
            $file['error'], $file['day'], $file['hosts'], $file['rejected'],
        ]);
        $this->assertSame([
            'ref' => self::ID, 'uuid' => self::UUID, 'name' => 'appli; "fictive"', 'type' => 'vm', 'power' => 'on',
            'host' => 'HV-1', 'cluster' => 'HVC', 'vcpu' => 4, 'memory_mb' => 8192, 'disk_mb' => 61440,
            'unknown_disks' => 1, 'readable' => true,
        ], $file['vms'][0]);
    }

    public function testSemicolonsAndOtherColumnOrderAreAccepted(): void
    {
        $header = array_reverse(VmCsv::COLUMNS);
        $row = ['0', '1024', '512', '1', 'Off', 'petite', '', 'x-1', '', 'HV-1', '09/12/2026'];
        $file = VmCsv::parse(implode(';', $header) . "\n\n" . implode(';', $row), self::TODAY);
        $this->assertSame(['2026-12-09', 'off', 1024], [
            $file['day'], $file['vms'][0]['power'], $file['vms'][0]['disk_mb'],
        ]);
    }

    public function testStatesTellWhatStaysAllocated(): void
    {
        $states = ['Running' => 'on', 'Paused' => 'on', 'Off' => 'off', 'Saved' => 'off', 'poweredOn' => 'on',
            'poweredOff' => 'off', 'suspended' => 'off', 'Starting' => 'unknown', '' => 'unknown'];
        foreach ($states as $state => $power) {
            $file = VmCsv::parse(self::csv(['state' => (string) $state]), self::TODAY);
            $this->assertSame($power, $file['vms'][0]['power'], (string) $state);
        }
    }

    public function testUnreadableAllocationsAreNeverGuessed(): void
    {
        foreach (['vcpu' => '0', 'memory_mb' => '', 'disk_mb' => '-1', 'unread_disks' => 'x'] as $column => $value) {
            $file = VmCsv::parse(self::csv([$column => $value]), self::TODAY);
            $this->assertFalse($file['vms'][0]['readable'], $column);
        }
    }

    public function testWrongLinesAreRejectedAndCounted(): void
    {
        $file = VmCsv::parse(
            self::csv([], ['name' => 'doublon'], ['vm_id' => ''], ['vm_id' => 'c', 'host' => ''], [
                'vm_id' => 'd', 'collected_on' => 'hier',
            ]),
            self::TODAY
        );
        $this->assertSame([1, 4, 'appli'], [count($file['vms']), $file['rejected'], $file['vms'][0]['name']]);
    }

    public function testWholeFileIsRefused(): void
    {
        $files = [
            '', "\0binaire", '<?php echo 1;', "name,host\na,b\n", self::csv(), self::csv(['vm_id' => '']),
            self::csv([], ['vm_id' => 'b', 'collected_on' => '2026-12-09']),
            self::csv(['collected_on' => '2026-12-11']),
        ];
        $errors = [];
        foreach ($files as $content) {
            $file = VmCsv::parse($content, self::TODAY);
            $this->assertNotSame('', $file['error']);
            $this->assertSame([], $file['vms']);
            $errors[] = $file['error'];
        }
        $this->assertStringContainsString('collected_on', $errors[3]);
        $this->assertNotSame($errors[6], $errors[7]);
        $this->assertNotSame('', VmCsv::parseFile(__DIR__ . '/absent.csv', 1000, self::TODAY)['error']);
    }
}
