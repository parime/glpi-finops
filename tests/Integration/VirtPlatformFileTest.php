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

namespace GlpiPlugin\Finops\Tests\Integration;

use GlpiPlugin\Finops\CostImport;
use GlpiPlugin\Finops\Install\CostTables;
use GlpiPlugin\Finops\Install\VirtualTables;
use GlpiPlugin\Finops\Tests\Fake\FakeVsphere;
use GlpiPlugin\Finops\VirtPlatform;
use GlpiPlugin\Finops\Virtual\VmCsv;
use PHPUnit\Framework\TestCase;

/** Plateformes lues par un fichier CSV (issue #10) : Hyper-V, un fichier par hôte ; vSphere, API ou fichier. */
final class VirtPlatformFileTest extends TestCase
{
    private const NAME = 'finops-test-virt-fichier';
    private const FILE = 'finops-test-virt-fichier.csv';
    private const TODAY = '2026-12-10';

    private string $path = '';

    protected function setUp(): void
    {
        $this->path = (string) tempnam(GLPI_TMP_DIR, 'finops');
    }

    protected function tearDown(): void
    {
        global $DB;

        unlink($this->path);
        $names = [self::FILE, self::NAME];
        foreach ($DB->request(['FROM' => CostTables::IMPORTS, 'WHERE' => ['filename' => $names]]) as $row) {
            (new CostImport())->delete(['id' => (int) $row['id']], true);
        }
        $DB->delete(CostTables::RESOURCES, ['account' => self::NAME]);
        foreach ($DB->request(['FROM' => VirtualTables::PLATFORMS, 'WHERE' => ['name' => self::NAME]]) as $row) {
            (new VirtPlatform())->delete(['id' => (int) $row['id']], true);
        }
        $_SESSION['MESSAGE_AFTER_REDIRECT'] = [];
    }

    private function platform(string $kind = VirtPlatform::KIND_HYPERV): VirtPlatform
    {
        $platform = new VirtPlatform();
        // 31 jours en décembre : 1 par vCPU, 0,1 par Go de mémoire, 0,01 par Go de disque, chaque jour.
        $id = (int) $platform->add([
            'kind' => $kind, 'name' => self::NAME, 'entities_id' => 0, 'currency' => 'EUR',
            'price_vcpu' => '31', 'price_ram_gb' => '3.1', 'price_disk_gb' => '0.31',
        ]);
        $this->assertTrue($platform->getFromDB($id));

        return $platform;
    }

    /**
     * @param list<array{0: string, 1: string, 2: string}> $vms Hôte, identifiant, état.
     * @return array<string, mixed>
     */
    private function import(VirtPlatform $platform, string $day, array $vms): array
    {
        $lines = [implode(',', VmCsv::COLUMNS)];
        foreach ($vms as [$host, $id, $state]) {
            $lines[] = implode(',', [$day, $host, 'HVC', $id, '', 'vm-' . $id, $state, '2', '4096', '102400', '0']);
        }
        file_put_contents($this->path, implode("\n", $lines));

        return $platform->importFile($this->path, self::FILE, self::TODAY);
    }

    /**
     * @return array<string, string> Machine => coût du jour.
     */
    private function costs(string $day): array
    {
        global $DB;

        $costs = [];
        $where = ['account' => self::NAME, 'usage_date' => $day];
        foreach ($DB->request(['FROM' => CostTables::LINES, 'WHERE' => $where]) as $line) {
            $costs[(string) json_decode((string) $line['tags'], true)['name']] = (string) $line['cost'];
        }
        ksort($costs);

        return $costs;
    }

    public function testOneFilePerHostAddsUpWithoutDuplicates(): void
    {
        $platform = $this->platform();
        $first = [['HV-1', 'a', 'Running'], ['HV-1', 'b', 'Saved']];
        $this->assertSame(2, $this->import($platform, self::TODAY, $first)['created']);
        $this->assertSame(1, $this->import($platform, self::TODAY, [['HV-2', 'c', 'Off']])['created']);
        $this->assertSame(
            ['vm-a' => '3.400000', 'vm-b' => '1.000000', 'vm-c' => '1.000000'],
            $this->costs(self::TODAY)
        );
        $this->assertCount(3, $platform->inventory(self::TODAY)['vms']);
        $again = $this->import($platform, self::TODAY, $first);
        $this->assertSame([0, 2, 0], [$again['created'], $again['known'], $again['corrected']]);

        // Machine déplacée puis relue sur l'autre hôte le même jour : une seule ligne, un seul hôte.
        $this->import($platform, self::TODAY, [['HV-2', 'c', 'Off'], ['HV-2', 'a', 'Off']]);
        $this->assertSame('1.000000', $this->costs(self::TODAY)['vm-a']);
        $hosts = array_column($platform->inventory(self::TODAY)['vms'], 'host', 'name');
        $this->assertSame('HV-2', $hosts['vm-a']);
        $this->assertCount(3, $hosts, 'the file of HV-2 replaces its machines only');
    }

    public function testForgottenHostIsReportedDayByDay(): void
    {
        $platform = $this->platform();
        $this->import($platform, '2026-12-08', [['HV-1', 'a', 'Running'], ['HV-2', 'c', 'Running']]);
        $this->import($platform, '2026-12-09', [['HV-1', 'a', 'Running']]);
        $coverage = array_column($platform->inventory('2026-12-09')['coverage'], null, 'host');
        $this->assertSame([2, []], [$coverage['HV-1']['read'], $coverage['HV-1']['missing']]);
        $this->assertSame([1, ['2026-12-09']], [$coverage['HV-2']['read'], $coverage['HV-2']['missing']]);
        $this->assertSame(['vm-a'], array_keys($this->costs('2026-12-09')));
    }

    public function testOlderFileAddsItsDayAndKeepsTheInventory(): void
    {
        $platform = $this->platform();
        $this->import($platform, '2026-12-09', [['HV-1', 'a', 'Off']]);
        $this->assertSame(1, $this->import($platform, '2026-12-08', [['HV-1', 'a', 'Running']])['created']);
        $this->assertSame('off', $platform->inventory(self::TODAY)['vms'][0]['power']);
        $this->assertSame(['vm-a' => '3.400000'], $this->costs('2026-12-08'));
    }

    public function testRefusedFileWritesNothing(): void
    {
        $platform = $this->platform();
        $result = $this->import($platform, '2026-12-11', [['HV-1', 'a', 'Running']]);
        $this->assertFalse($result['ok']);
        $this->assertNotSame('', $result['message']);
        $this->assertSame('', $platform->present()['last_read']);
        $result = $this->import($platform, self::TODAY, [['HV-1', 'a', 'Running'], ['HV-1', 'a', 'Off']]);
        $this->assertSame([1, 1], [$result['created'], $result['rejected']]);
        $this->assertStringContainsString('1', VirtPlatform::summary($result));
    }

    public function testVsphereReadsTheSameMachinesByApiAndByFile(): void
    {
        $platform = $this->platform(VirtPlatform::KIND_VMWARE);
        $this->assertSame(['', false], [$platform->present()['url'], $platform->present()['keys_set']]);
        $this->assertFalse($platform->test(new FakeVsphere())['ok'], 'CSV file only');
        $id = (int) $platform->getID();
        $this->assertFalse($platform->update(['id' => $id, 'api_host' => FakeVsphere::HOST, 'login' => 'x']));
        $access = ['api_host' => FakeVsphere::HOST, 'login' => FakeVsphere::USER, 'secret' => FakeVsphere::password()];
        $this->assertTrue($platform->update(['id' => $id, 'api_port' => '443', '_form' => 1] + $access));
        $this->assertTrue($platform->getFromDB($id));

        // 2 disques sur 3 lus ; suspendue et éteinte : disque seul.
        $this->assertSame(3, $platform->read(new FakeVsphere(), self::TODAY)['created']);
        $costs = $this->costs(self::TODAY);
        $this->assertSame(['0.100000', '0.000000', '5.400000'], array_values($costs));

        // Le fichier du même jour corrige la même machine, sans seconde ligne.
        $result = $this->import($platform, self::TODAY, [['esx-1.example.test', 'vm-101', 'poweredOn']]);
        $this->assertSame([0, 1], [$result['created'], $result['corrected']]);
        $this->assertCount(3, $this->costs(self::TODAY));
        $this->assertCount(1, $platform->inventory(self::TODAY)['vms'], 'the file covers the whole vCenter');
        $this->assertSame([''], array_column($platform->inventory(self::TODAY)['coverage'], 'host'));
    }

    public function testFileAndApiAreNotMixedUp(): void
    {
        $platform = $this->platform();
        $this->assertSame([false, true], [$platform->present()['api'], $platform->present()['file']]);
        $this->assertFalse($platform->read()['ok'], 'no API for this type');
        $this->assertTrue($platform->savePrice(['scope' => 'cluster', 'name' => 'hvc', 'price_vcpu' => '62']));
        $this->import($platform, self::TODAY, [['HV-1', 'a', 'Running']]);
        $this->assertSame(['vm-a' => '5.400000'], $this->costs(self::TODAY));

        $proxmox = new VirtPlatform();
        $proxmox->fields = ['kind' => VirtPlatform::KIND_PROXMOX] + $platform->fields;
        $this->assertFalse($proxmox->importFile($this->path, self::FILE, self::TODAY)['ok']);
    }
}
