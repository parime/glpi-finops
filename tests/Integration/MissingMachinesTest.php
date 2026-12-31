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
use Entity;
use GlpiPlugin\Finops\CostImport;
use GlpiPlugin\Finops\Import\CostImporter;
use GlpiPlugin\Finops\Import\CsvCostParser;
use GlpiPlugin\Finops\Install\CostTables;
use GlpiPlugin\Finops\Menu;
use GlpiPlugin\Finops\MissingMachines;
use PHPUnit\Framework\TestCase;
use Session;
use State;

/**
 * Machines facturées absentes du parc (issue #261) : liste, création dans la bonne entité,
 * rattachement, aucun doublon, droits et entités. Données fictives, supprimées à la fin.
 */
final class MissingMachinesTest extends TestCase
{
    private const PROVIDER = 'finops-test-missing';
    private const TODAY = '2026-03-20';
    private const UUID = '4c4c4544-0000-2010-8020-80c04f2026aa';

    /** @var array<string, mixed> */
    private array $profile = [];
    private int $entity = 0;
    private int $other = 0;
    /** @var list<int> */
    private array $imports = [];

    protected function setUp(): void
    {
        $this->profile = $_SESSION['glpiactiveprofile'];
        $_SESSION['glpiactiveprofile'][Menu::RIGHTNAME] = ALLSTANDARDRIGHT;
        $_SESSION['glpiactiveprofile']['computer'] = ALLSTANDARDRIGHT;
        Session::changeActiveEntities(0, true);
        $suffix = bin2hex(random_bytes(3));
        foreach (['entity', 'other'] as $key) {
            $this->$key = (int) (new Entity())->add(['name' => "FinOps missing $key $suffix", 'entities_id' => 0]);
            $this->assertGreaterThan(0, $this->$key);
        }
        Session::changeActiveEntities(0, true);

        // Un ordinateur au nom de la troisième machine existe déjà.
        $this->computer(['name' => 'finops-known-vm', 'entities_id' => $this->entity]);
        $p = self::PROVIDER;
        $head = "date,provider,account,service,resource,cost,currency,tags\n";
        $this->import($head
            . "2026-03-09,$p,acct,AmazonEC2,i-0abc123456789de01,4,EUR,name=finops-new-vm\n"
            . "2026-03-10,$p,acct,AmazonEC2,i-0abc123456789de01,6,EUR,name=finops-new-vm\n"
            . "2026-03-08,$p,acct,Demo virtual machine," . self::UUID . ",1,EUR,name=finops-uuid-vm\n"
            . "2026-03-10,$p,acct,AmazonEC2,i-0abc123456789de02,2,EUR,name=finops-known-vm\n"
            . "2026-03-10,$p,acct,AmazonEC2,vol-0abc123456789de0,2,EUR,name=finops-disk\n"
            . "2025-12-01,$p,acct,AmazonEC2,i-0abc123456789de03,2,EUR,name=finops-old-vm\n", $this->entity);
        $line = "2026-03-10,$p,acct,AmazonEC2,i-0abc123456789de04,2,EUR,name=finops-other-vm\n";
        $this->import($head . $line, $this->other);
        Session::changeActiveEntities($this->entity, false);
    }

    protected function tearDown(): void
    {
        global $DB;

        $_SESSION['glpiactiveprofile'] = $this->profile;
        Session::changeActiveEntities(0, true);
        foreach ($this->imports as $import) {
            (new CostImport())->delete(['id' => $import], true);
        }
        $DB->delete(CostTables::LINES, ['provider' => self::PROVIDER]);
        $DB->delete(CostTables::RESOURCES, ['provider' => self::PROVIDER]);
        foreach ((new Computer())->find(['entities_id' => [$this->entity, $this->other]]) as $row) {
            (new Computer())->delete(['id' => $row['id']], true);
        }
        foreach ([$this->entity, $this->other] as $entity) {
            (new Entity())->delete(['id' => $entity], true);
        }
    }

    private function import(string $csv, int $entity): void
    {
        $parsed = (new CsvCostParser('EUR', 1048576))->parseString($csv);
        $this->assertNull($parsed['fatal']);
        $this->imports[] = (int) (new CostImporter())->import($parsed, $entity, 'missing.csv')['import'];
    }

    /**
     * @param array<string, mixed> $input
     */
    private function computer(array $input): int
    {
        $id = (int) (new Computer())->add($input);
        $this->assertGreaterThan(0, $id);

        return $id;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function rows(): array
    {
        return array_column(MissingMachines::listing(self::TODAY)['rows'], null, 'name');
    }

    /**
     * @return array<string, mixed>
     */
    private function resource(string $resource): array
    {
        global $DB;

        $row = $DB->request([
            'FROM'  => CostTables::RESOURCES,
            'WHERE' => ['provider' => self::PROVIDER, 'resource' => $resource],
        ])->current();
        $this->assertIsArray($row);

        return $row;
    }

    public function testListsOnlyTheMissingMachinesOfTheSession(): void
    {
        $listing = MissingMachines::listing(self::TODAY);
        $rows = array_column($listing['rows'], null, 'name');
        // Ni le disque, ni la machine plus facturée, ni celle d'une autre entité, ni celle déjà connue.
        $this->assertSame(['finops-new-vm', 'finops-uuid-vm'], array_keys($rows));
        $this->assertSame(1, $listing['matched']);
        $this->assertFalse($listing['more']);
        $this->assertSame(10.0, $rows['finops-new-vm']['monthly_cost']);
        $this->assertSame('EUR', $rows['finops-new-vm']['currency']);
    }

    public function testCreatesTheComputerInItsEntityAndLinksIt(): void
    {
        $rows = $this->rows();
        $state = (int) (new State())->add(['name' => 'FinOps missing', 'entities_id' => 0, 'is_recursive' => 1]);
        $ids = [$rows['finops-new-vm']['id'], (string) $rows['finops-uuid-vm']['id']];
        $result = MissingMachines::create($ids, $state, 0, self::TODAY);
        (new State())->delete(['id' => $state], true);
        $this->assertSame(['created' => 2, 'skipped' => 0], $result);

        $link = $this->resource(self::UUID);
        $this->assertSame('Computer', $link['itemtype']);
        $computer = new Computer();
        $this->assertTrue($computer->getFromDB((int) $link['items_id']));
        $this->assertSame('finops-uuid-vm', $computer->fields['name']);
        $this->assertSame(self::UUID, $computer->fields['uuid']);
        $this->assertSame($this->entity, (int) $computer->fields['entities_id']);
        $this->assertStringContainsString(self::UUID, (string) $computer->fields['comment']);
        $this->assertSame([], $this->rows());

        // Rejoué : aucun doublon.
        $this->assertSame(['created' => 0, 'skipped' => 2], MissingMachines::create($ids, 0, 0, self::TODAY));
        $this->assertCount(1, $computer->find(['name' => 'finops-uuid-vm']));
    }

    public function testRefusesOtherEntitiesKnownMachinesAndOtherResources(): void
    {
        $refused = [
            'i-0abc123456789de02', 'i-0abc123456789de03', 'i-0abc123456789de04', 'vol-0abc123456789de0',
        ];
        $ids = array_map(fn (string $resource): int => (int) $this->resource($resource)['id'], $refused);
        $result = MissingMachines::create([...$ids, ['x'], 0], 0, 0, self::TODAY);
        $this->assertSame(0, $result['created']);
        foreach ($refused as $resource) {
            $this->assertSame(0, (int) $this->resource($resource)['items_id']);
        }
    }

    public function testRequiresBothRights(): void
    {
        $id = $this->rows()['finops-new-vm']['id'];
        $_SESSION['glpiactiveprofile']['computer'] = READ;
        $this->assertFalse(MissingMachines::canCreate());
        $this->assertSame(['created' => 0, 'skipped' => 1], MissingMachines::create([$id], 0, 0, self::TODAY));
        $_SESSION['glpiactiveprofile']['computer'] = ALLSTANDARDRIGHT;
        $_SESSION['glpiactiveprofile'][Menu::RIGHTNAME] = READ;
        $this->assertFalse(MissingMachines::canCreate());
        $this->assertSame(['created' => 0, 'skipped' => 1], MissingMachines::create([$id], 0, 0, self::TODAY));
        $this->assertSame(0, (int) $this->resource('i-0abc123456789de01')['items_id']);
    }
}
