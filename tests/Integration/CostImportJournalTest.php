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

use Entity;
use GlpiPlugin\Finops\CostImport;
use GlpiPlugin\Finops\Import\CostImporter;
use GlpiPlugin\Finops\Import\CsvCostParser;
use GlpiPlugin\Finops\Install\CostTables;
use PHPUnit\Framework\TestCase;
use Session;

/**
 * Journal des imports de la page d'import : seulement les imports des entités de la session, du
 * plus récent au plus ancien, avec leurs compteurs ; supprimer un import supprime ses lignes de
 * coût. Données fictives dans deux entités sœurs, supprimées à la fin.
 */
final class CostImportJournalTest extends TestCase
{
    private const PROVIDER = 'finops-test-journal';

    private int $first = 0;
    private int $second = 0;
    /** @var list<int> */
    private array $imports = [];

    protected function setUp(): void
    {
        Session::changeActiveEntities(0, true);
        $suffix = bin2hex(random_bytes(3));
        $this->first = (int) (new Entity())->add(['name' => 'FinOps journal A ' . $suffix, 'entities_id' => 0]);
        $this->second = (int) (new Entity())->add(['name' => 'FinOps journal B ' . $suffix, 'entities_id' => 0]);
        $this->assertGreaterThan(0, $this->second);
        Session::changeActiveEntities(0, true);
    }

    protected function tearDown(): void
    {
        global $DB;

        Session::changeActiveEntities(0, true);
        foreach ($this->imports as $import) {
            (new CostImport())->delete(['id' => $import], true);
        }
        $DB->delete(CostTables::LINES, ['provider' => self::PROVIDER]);
        $DB->delete(CostTables::RESOURCES, ['provider' => self::PROVIDER]);
        foreach ([$this->first, $this->second] as $entity) {
            if ($entity > 0) {
                (new Entity())->delete(['id' => $entity], true);
            }
        }
    }

    /**
     * @return array{import: int, created: int}
     */
    private function import(string $rows, int $entity, string $filename): array
    {
        $csv = "date,provider,account,service,resource,cost,currency\n" . $rows;
        $result = (new CostImporter())->import(
            (new CsvCostParser('EUR', 1048576))->parseString($csv),
            $entity,
            $filename
        );
        $this->imports[] = (int) $result['import'];

        return ['import' => (int) $result['import'], 'created' => (int) $result['created']];
    }

    /**
     * @return array<int, array<string, mixed>> Imports du test listés par le journal, par identifiant.
     */
    private function journal(): array
    {
        $rows = [];
        foreach (CostImport::recent(100) as $row) {
            if (in_array($row['id'], $this->imports, true)) {
                $rows[$row['id']] = $row;
            }
        }

        return $rows;
    }

    public function testJournalFollowsTheSessionEntitiesAndPurgeRemovesTheLines(): void
    {
        $p = self::PROVIDER;
        $a = $this->import(
            "2012-05-01,$p,acct-a,Compute,vm-a1,10,EUR\n2012-05-02,$p,acct-a,Compute,vm-a2,5,EUR\n"
            . "not-a-date,$p,acct-a,Compute,vm-a3,1,EUR\n",
            $this->first,
            'demo-a.csv'
        );
        $b = $this->import("2012-05-03,$p,acct-b,Storage,disk-b,2,EUR\n", $this->second, 'demo-b.csv');
        $this->assertSame(2, $a['created']);
        $this->assertSame(1, $b['created']);

        // Toutes les entités : les deux imports, le plus récent d'abord, avec leurs compteurs.
        Session::changeActiveEntities(0, true);
        $journal = $this->journal();
        $this->assertSame([$b['import'], $a['import']], array_keys($journal));
        $entry = $journal[$a['import']];
        $this->assertSame('demo-a.csv', $entry['filename']);
        $this->assertSame([2, 0, 1], [$entry['created'], $entry['known'], $entry['rejected']]);
        $this->assertFalse($entry['frozen']);
        $this->assertNotSame('', $entry['user']);
        $this->assertNotSame('', $entry['entity']);

        // Le même fichier importé de nouveau : lignes déjà connues, rien de créé.
        $again = $this->import("2012-05-03,$p,acct-b,Storage,disk-b,2,EUR\n", $this->second, 'demo-b.csv');
        $this->assertSame(0, $again['created']);
        $this->assertSame([0, 1], [
            $this->journal()[$again['import']]['created'], $this->journal()[$again['import']]['known'],
        ]);

        // Session limitée à l'entité A : les imports de B n'apparaissent pas.
        Session::changeActiveEntities($this->first, false);
        $this->assertSame([$a['import']], array_keys($this->journal()));
        // Ni lisibles ni supprimables depuis cette session.
        $this->assertFalse((new CostImport())->can($b['import'], READ));
        $this->assertFalse((new CostImport())->can($b['import'], PURGE));

        // Suppression : les lignes de l'import partent avec lui, celles de B restent.
        $this->assertTrue((new CostImport())->can($a['import'], PURGE));
        $this->assertTrue((new CostImport())->delete(['id' => $a['import']], true));
        $this->assertSame(0, countElementsInTable(CostTables::LINES, ['plugin_finops_costimports_id' => $a['import']]));
        $this->assertSame(1, countElementsInTable(CostTables::LINES, ['plugin_finops_costimports_id' => $b['import']]));
        $this->assertSame([], $this->journal());
    }
}
