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

use Computer;
use CronTask;
use GLPIKey;
use GlpiPlugin\Finops\CostImport;
use GlpiPlugin\Finops\Install\AccountingExportTables;
use GlpiPlugin\Finops\Install\CostTables;
use GlpiPlugin\Finops\Install\VirtualTables;
use GlpiPlugin\Finops\Tests\Fake\FakeProxmox;
use GlpiPlugin\Finops\VirtPlatform;
use GlpiPlugin\Finops\VmLinks;
use PHPUnit\Framework\TestCase;

final class VirtPlatformTest extends TestCase
{
    private const NAME = 'finops-test-virtualisation';
    private const PRICES = ['price_vcpu' => '31', 'price_ram_gb' => '3,1', 'price_disk_gb' => '0.31'];
    private const DAY = '2026-12-10';

    /** @var list<int> */
    private array $computers = [];

    /** @var array<string, mixed> */
    private array $session = [];

    protected function setUp(): void
    {
        $this->session = $_SESSION;
    }

    protected function tearDown(): void
    {
        global $DB;

        $_SESSION = $this->session;
        $DB->delete(AccountingExportTables::CLOSED_MONTHS, ['entities_id' => 0, 'usage_month' => '2026-12']);
        foreach ($DB->request(['FROM' => CostTables::IMPORTS, 'WHERE' => ['filename' => self::NAME]]) as $row) {
            (new CostImport())->delete(['id' => (int) $row['id']], true);
        }
        $DB->delete(CostTables::RESOURCES, ['account' => self::NAME]);
        foreach ($DB->request(['FROM' => VirtualTables::PLATFORMS, 'WHERE' => ['name' => self::NAME]]) as $row) {
            (new VirtPlatform())->delete(['id' => (int) $row['id']], true);
        }
        foreach ($this->computers as $id) {
            (new Computer())->delete(['id' => $id], true);
        }
        $_SESSION['MESSAGE_AFTER_REDIRECT'] = [];
    }

    /**
     * @param array<string, mixed> $extra
     */
    private function platform(array $extra = []): VirtPlatform
    {
        $platform = new VirtPlatform();
        $id = (int) $platform->add($extra + self::PRICES + [
            'kind'        => VirtPlatform::KIND_PROXMOX,
            'name'        => self::NAME,
            'entities_id' => 0,
            'api_host'    => FakeProxmox::HOST,
            'api_port'    => '8006',
            'login'       => FakeProxmox::TOKEN,
            'secret'      => FakeProxmox::secret(),
            'currency'    => 'eur',
        ]);
        $this->assertGreaterThan(0, $id);
        $this->assertTrue($platform->getFromDB($id));

        return $platform;
    }

    /**
     * @return array<string, string> Ressource ou nom du jour => coût.
     */
    private function costs(string $day = self::DAY): array
    {
        global $DB;

        $costs = [];
        $iterator = $DB->request([
            'FROM' => CostTables::LINES, 'WHERE' => ['account' => self::NAME, 'usage_date' => $day],
        ]);
        foreach ($iterator as $line) {
            $costs[(string) json_decode((string) $line['tags'], true)['name']] = (string) $line['cost'];
        }
        ksort($costs);

        return $costs;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function machines(VirtPlatform $platform): array
    {
        return array_column($platform->inventory(self::DAY)['vms'], null, 'name');
    }

    public function testLoginIsEncryptedAndSafeDefaultsApply(): void
    {
        $platform = $this->platform();
        $this->assertSame(FakeProxmox::BASE, $platform->fields['url']);
        $this->assertSame([0, 0], [
            (int) $platform->fields['allow_self_signed'], (int) $platform->fields['is_scheduled'],
        ]);
        $this->assertSame(['3.100000', 'EUR'], [$platform->fields['price_ram_gb'], $platform->fields['currency']]);
        $this->assertSame(FakeProxmox::secret(), (new GLPIKey())->decrypt($platform->fields['secret']));
        $listing = (string) json_encode(VirtPlatform::listing());
        $this->assertStringNotContainsString(FakeProxmox::secret(), $listing);
        $this->assertStringNotContainsString(FakeProxmox::TOKEN, $listing);
        foreach (VirtPlatform::SECURED_FIELDS as $field) {
            $this->assertContains($field, (new GLPIKey())->getFields());
        }
    }

    public function testInvalidInputIsRefused(): void
    {
        $valid = self::PRICES + [
            'kind' => VirtPlatform::KIND_PROXMOX, 'name' => self::NAME, 'api_host' => FakeProxmox::HOST,
            'login' => FakeProxmox::TOKEN, 'secret' => FakeProxmox::secret(),
        ];
        $wrong = [
            ['name' => ''], ['kind' => 'autre'], ['api_host' => 'pve.example.test/api2'], ['api_port' => '70000'],
            ['login' => 'glpi@pve'], ['login' => ''], ['secret' => ''], ['secret' => "a\nb"],
            ['secret' => str_repeat('x', 256)], ['price_vcpu' => '-1'],
        ];
        foreach ($wrong as $input) {
            $this->assertFalse((new VirtPlatform())->add($input + $valid), (string) json_encode($input));
        }
    }

    public function testSavedLoginStaysWithItsServer(): void
    {
        $platform = $this->platform();
        $id = (int) $platform->getID();
        $form = ['id' => $id, '_form' => 1, 'api_host' => strtoupper(FakeProxmox::HOST), 'api_port' => '8006'];
        $this->assertTrue($platform->update($form + ['price_vcpu' => '12', 'login' => '', 'secret' => '']));
        foreach (
            [['api_host' => 'autre.example.test'], ['api_port' => '8007'], ['allow_self_signed' => 1],
                ['api_host' => 'autre.example.test', 'secret' => 'nouveau-' . 'fictif']] as $change
        ) {
            $this->assertFalse($platform->update($change + $form));
            $this->assertTrue($platform->getFromDB($id));
            $this->assertStringEndsWith('.example.test:8006', $platform->fields['url']);
            $this->assertStringContainsString('pve', $platform->fields['url']);
        }
        $this->assertTrue($platform->update([
            'api_host' => 'autre.example.test', 'login' => 'glpi@pam!lecture', 'secret' => 'nouveau-' . 'fictif',
        ] + $form));
    }

    public function testEachMachineHasOneLinePerDay(): void
    {
        $platform = $this->platform();
        $result = $platform->read(new FakeProxmox(), self::DAY);
        $this->assertTrue($result['ok'], $result['message']);
        $this->assertSame([3, 3, 0, 0], [
            $result['vms'], $result['created'], $result['unpriced'], $result['unread'],
        ]);
        // Prix du mois / 31 jours. VM : 4 x 1 + 8 x 0,1 + 100 x 0,01 ; éteinte : 20 x 0,01.
        $costs = ['ancien-fictif-01' => '0.200000', 'dns-fictif-01' => '1.150000', 'web-fictif-01' => '5.800000'];
        $this->assertSame($costs, $this->costs());

        $again = $platform->read(new FakeProxmox(), self::DAY);
        $this->assertSame([0, 3, 0], [$again['created'], $again['known'], $again['corrected']]);
        $this->assertSame(1, countElementsInTable(CostTables::IMPORTS, ['filename' => self::NAME]));

        // VM arrêtée plus tard le même jour : montant corrigé, sans seconde ligne.
        $fake = new FakeProxmox();
        $fake->guests[0]['status'] = 'stopped';
        $this->assertSame(1, $platform->read($fake, self::DAY)['corrected']);
        $this->assertSame(array_replace($costs, ['web-fictif-01' => '1.000000']), $this->costs());

        $this->assertSame(3, $platform->read(new FakeProxmox(), '2026-12-12')['created']);
    }

    public function testDaysWithoutAReadingAreListedAndHaveNoCost(): void
    {
        global $DB;

        $platform = $this->platform();
        foreach (['2026-11-29', self::DAY] as $day) {
            $platform->read(new FakeProxmox(), $day);
        }
        [$december, $november] = $platform->inventory('2026-12-11')['coverage'];
        $this->assertSame(['2026-11', '', 1, ['2026-11-30']], array_values($november));
        $this->assertSame(1, $december['read']);
        $this->assertCount(10, $december['missing']);
        $this->assertNotContains(self::DAY, $december['missing']);
        $this->assertSame([], $this->costs('2026-12-09'));

        // Import du jour supprimé : le jour n'a plus de coût, il est de nouveau annoncé.
        $where = ['account' => self::NAME, 'usage_date' => self::DAY];
        $line = $DB->request(['FROM' => CostTables::LINES, 'WHERE' => $where])->current();
        (new CostImport())->delete(['id' => (int) $line['plugin_finops_costimports_id']], true);
        $this->assertContains(self::DAY, $platform->inventory('2026-12-11')['coverage'][0]['missing']);
        $this->assertSame(3, $platform->read(new FakeProxmox(), self::DAY)['created']);
        $this->assertNotContains(self::DAY, $platform->inventory('2026-12-11')['coverage'][0]['missing']);
    }

    public function testMissingPriceIsReportedAndHostPricesComeFirst(): void
    {
        $platform = $this->platform(['price_vcpu' => '']);
        $result = $platform->read(new FakeProxmox(), self::DAY);
        $this->assertSame([1, 2], [$result['created'], $result['unpriced']]);
        $this->assertSame(['ancien-fictif-01' => '0.200000'], $this->costs(), 'the powered off machine only');
        $this->assertNull($this->machines($platform)['web-fictif-01']['monthly_cost']);
        $this->assertSame(2, $platform->inventory(self::DAY)['totals']['without_cost']);

        $this->assertFalse($platform->savePrice(['scope' => 'host', 'name' => '', 'price_vcpu' => '1']));
        $this->assertFalse($platform->savePrice(['scope' => 'cluster', 'name' => 'x', 'price_vcpu' => '1']));
        $this->assertFalse($platform->savePrice(['scope' => 'host', 'name' => 'pve-a']));
        $this->assertFalse($platform->savePrice(['scope' => 'host', 'name' => 'pve-a', 'price_vcpu' => 'x']));
        $this->assertTrue($platform->savePrice(['scope' => 'host', 'name' => 'pve-a', 'price_vcpu' => '1']));
        $this->assertTrue($platform->savePrice(['scope' => 'host', 'name' => 'PVE-A', 'price_vcpu' => '62']));
        $this->assertCount(1, $platform->prices());
        $this->assertSame(1, $platform->read(new FakeProxmox(), self::DAY)['unpriced']);
        // 4 x 2 + 8 x 0,1 + 100 x 0,01 : mémoire et disque au prix général.
        $this->assertSame('9.800000', $this->costs()['web-fictif-01']);
        $this->assertSame(['pve-a', 'pve-b'], $platform->present()['known_names']);

        $platform->deletePrice((int) $platform->prices()[0]['id']);
        $this->assertSame([], $platform->prices());
    }

    public function testFailedReadKeepsTheInventoryAndWritesNoCost(): void
    {
        $platform = $this->platform();
        $platform->read(new FakeProxmox(), self::DAY);
        $fake = new FakeProxmox();
        $fake->failures['/cluster/resources'] = 503;
        $result = $platform->read($fake, '2026-12-11');
        $this->assertFalse($result['ok']);
        $this->assertCount(3, $this->machines($platform));
        $this->assertSame([], $this->costs('2026-12-11'));
        $this->assertSame('error', $platform->present()['status']);
        $this->assertNotSame('', $platform->present()['failure']);
        $this->assertNotSame('', $platform->present()['last_success']);

        $this->assertSame(['ok' => true, 'message' => '', 'vms' => 3], $platform->test(new FakeProxmox()));
        $this->assertFalse($platform->test($fake)['ok']);
    }

    public function testUnreadMachineIsShownWithoutACost(): void
    {
        $platform = $this->platform();
        $fake = new FakeProxmox();
        $fake->nodes['pve-b'] = 'offline';
        $result = $platform->read($fake, self::DAY);
        $this->assertSame([1, 2], [$result['created'], $result['unread']]);
        $this->assertSame(['web-fictif-01'], array_keys($this->costs()));
        $this->assertSame(0, (int) $this->machines($platform)['dns-fictif-01']['is_readable']);
        $this->assertStringContainsString('2', VirtPlatform::summary($result));
    }

    public function testClosedMonthDoesNotChange(): void
    {
        global $DB;

        $platform = $this->platform();
        $platform->read(new FakeProxmox(), self::DAY);
        $before = $this->costs();
        $DB->insert(AccountingExportTables::CLOSED_MONTHS, ['entities_id' => 0, 'usage_month' => '2026-12']);
        $platform->update(['id' => $platform->getID(), 'price_vcpu' => '310']);
        $platform->getFromDB($platform->getID());
        $this->assertSame(0, $platform->read(new FakeProxmox(), self::DAY)['corrected']);
        $this->assertSame($before, $this->costs());
        $result = $platform->read(new FakeProxmox(), '2026-12-11');
        $this->assertSame([0, 3], [$result['created'], $result['frozen']]);
        $this->assertSame([], $this->costs('2026-12-11'));
        $this->assertNotSame('', VirtPlatform::summary($result));
    }

    public function testComputersAreProposedByUuidThenNameAndLinkedOnlyOnRequest(): void
    {
        // UUID remonté avec les premiers blocs inversés, comme le fait dmidecode sur certains systèmes.
        $swapped = '3e0c1f5a-427d-7e4b-9c55-0d6f3a2b1c10';
        $byUuid = (int) (new Computer())->add([
            'name' => 'finops-test-autre-nom', 'entities_id' => 0, 'uuid' => strtoupper($swapped),
        ]);
        $byName = (int) (new Computer())->add(['name' => 'dns-fictif-01', 'entities_id' => 0]);
        $this->computers = [$byUuid, $byName];
        $platform = $this->platform();
        $platform->read(new FakeProxmox(), self::DAY);
        $vms = $this->machines($platform);
        $this->assertSame([$byUuid, 'uuid'], [
            $vms['web-fictif-01']['suggestion']['id'] ?? 0, $vms['web-fictif-01']['suggestion']['by'] ?? '',
        ]);
        $this->assertSame([$byName, 'name'], [
            $vms['dns-fictif-01']['suggestion']['id'] ?? 0, $vms['dns-fictif-01']['suggestion']['by'] ?? '',
        ]);
        $this->assertSame('', $vms['web-fictif-01']['linked'], 'nothing is linked by itself');
        $this->assertTrue(VirtPlatform::linkVm((int) $vms['web-fictif-01']['id'], $byUuid));
        $this->assertFalse(VirtPlatform::linkVm(0, $byUuid));
        $this->assertSame('finops-test-autre-nom', $this->machines($platform)['web-fictif-01']['linked']);
        $this->assertSame(1, $platform->inventory(self::DAY)['totals']['linked']);
    }

    public function testOnlyMatchingComputersAreReadFromAChildEntity(): void
    {
        global $DB;

        $entity = new \Entity();
        $child = (int) $entity->add(['name' => self::NAME . '-' . bin2hex(random_bytes(4)), 'entities_id' => 0]);
        $this->assertGreaterThan(0, $child);
        try {
            foreach (['dns-fictif-01', 'finops-test-sans-rapport'] as $name) {
                $this->computers[] = (int) (new Computer())->add(['name' => $name, 'entities_id' => $child]);
            }
            $this->assertTrue(\Session::changeActiveEntities($child, false));
            $rows = $DB->request([
                'SELECT' => ['id'],
                'FROM'   => 'glpi_computers',
                'WHERE'  => VmLinks::criteria(['dns-fictif-01'], []),
            ]);
            $ids = array_column(iterator_to_array($rows, false), 'id');
            $this->assertSame([$this->computers[0]], array_map('intval', $ids));
        } finally {
            foreach ($this->computers as $id) {
                (new Computer())->delete(['id' => $id], true);
            }
            $this->computers = [];
            $entity->delete(['id' => $child], true);
        }
    }

    public function testRightsAndEntity(): void
    {
        $platform = $this->platform();
        $id = (int) $platform->getID();
        $platform->read(new FakeProxmox(), self::DAY);
        $vm = (int) $this->machines($platform)['web-fictif-01']['id'];
        $this->assertFalse($platform->update(['id' => $id, 'entities_id' => 999999]), 'costs already read');

        $_SESSION['glpiactiveprofile'][VirtPlatform::RIGHTNAME] = READ;
        $_SESSION['glpiactiveprofile']['config'] = 0;
        $this->assertTrue((new VirtPlatform())->can($id, READ));
        $this->assertFalse((new VirtPlatform())->can($id, UPDATE));
        $this->assertFalse((new VirtPlatform())->can($id, PURGE));
        $this->assertFalse(VirtPlatform::canLaunchRead());

        $_SESSION['glpiactiveprofile'][VirtPlatform::RIGHTNAME] = READ | UPDATE;
        $_SESSION['glpiactiveentities'] = [999999 => 999999];
        $_SESSION['glpiactiveentities_string'] = "'999999'";
        $_SESSION['glpiparententities'] = [];
        $_SESSION['glpishowallentities'] = 0;
        $this->assertFalse((new VirtPlatform())->can($id, READ));
        $this->assertFalse(VirtPlatform::linkVm($vm, 1));
        $this->assertNotContains($id, array_column(VirtPlatform::listing(), 'id'));
    }

    public function testPurgeKeepsTheCosts(): void
    {
        $platform = $this->platform();
        $platform->read(new FakeProxmox(), self::DAY);
        $platform->savePrice(['scope' => 'host', 'name' => 'pve-a', 'price_vcpu' => '1']);
        $where = [VirtualTables::FOREIGN_KEY => (int) $platform->getID()];
        $this->assertTrue($platform->delete(['id' => $platform->getID()], true));
        foreach ([VirtualTables::VMS, VirtualTables::PRICES, VirtualTables::DAYS] as $table) {
            $this->assertSame(0, countElementsInTable($table, $where));
        }
        $this->assertCount(3, $this->costs());
    }

    public function testScheduledTaskIsOffAndReadsOnlyMarkedPlatforms(): void
    {
        $this->platform();
        $this->assertNotSame([], VirtPlatform::cronInfo(VirtPlatform::CRON_NAME));
        $this->assertSame([], VirtPlatform::cronInfo('other'));
        $task = new CronTask();
        $this->assertTrue($task->getFromDBbyName(VirtPlatform::class, VirtPlatform::CRON_NAME));
        $this->assertSame(CronTask::STATE_DISABLE, (int) $task->fields['state']);
        if (countElementsInTable(VirtualTables::PLATFORMS, ['is_scheduled' => 1]) === 0) {
            $this->assertSame(0, VirtPlatform::cronVirtplatforms($task), 'no platform is marked, no call');
        }
    }
}
