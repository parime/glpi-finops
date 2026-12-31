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
use GlpiPlugin\Finops\CostImport;
use GlpiPlugin\Finops\CostReport;
use GlpiPlugin\Finops\Display;
use GlpiPlugin\Finops\Import\CostImporter;
use GlpiPlugin\Finops\Import\CsvCostParser;
use GlpiPlugin\Finops\Install\CostTables;
use GlpiPlugin\Finops\Resource;
use PHPUnit\Framework\TestCase;

/**
 * Import réel dans la base de test (session du super-administrateur, entité racine) : aperçu,
 * idempotence, ressources, rattachement manuel, agrégats par devise, suppression d'un import.
 * Données fictives, supprimées à la fin.
 */
final class CostImporterTest extends TestCase
{
    private const PROVIDER = 'finops-test-cloud';

    /** @var list<int> */
    private array $imports = [];
    /** @var list<int> */
    private array $computers = [];

    protected function tearDown(): void
    {
        global $DB;

        foreach ($this->imports as $id) {
            (new CostImport())->delete(['id' => $id], true);
        }
        $DB->delete(CostTables::LINES, ['provider' => self::PROVIDER]);
        $DB->delete(CostTables::RESOURCES, ['provider' => self::PROVIDER]);
        foreach ($this->computers as $id) {
            (new Computer())->delete(['id' => $id], true);
        }
    }

    /**
     * @return array{rows: list<array<string, string>>, errors: list<array{line: int, code: string}>,
     *     rejected: int, fatal: ?string, missing: list<string>}
     */
    private function parsed(): array
    {
        $p = self::PROVIDER;

        return (new CsvCostParser('EUR', 1048576))->parseString(
            "date,provider,account,service,resource,cost,currency\n"
            . "2026-09-30,$p,acct-1,Compute,vm-test-1,10,EUR\n"
            . "2026-10-01,$p,acct-1,Compute,vm-test-1,11.5,EUR\n"
            . "2026-10-01,$p,acct-1,Storage,disk-test-1,2,USD\n"
            . "2026-10-01,$p,acct-1,Support,,1,EUR\n"
            . "bad-date,$p,acct-1,Compute,vm-test-1,1,EUR\n"
        );
    }

    public function testPreviewWritesNothingAndImportIsIdempotent(): void
    {
        $parsed = $this->parsed();
        $importer = new CostImporter();
        $before = countElementsInTable(CostTables::LINES);

        $preview = $importer->preview($parsed, 0);
        $this->assertSame(4, $preview['new']);
        $this->assertSame(0, $preview['known']);
        $this->assertSame(1, $preview['rejected']);
        $this->assertSame(['2026-09', '2026-10'], $preview['months']);
        $this->assertEqualsWithDelta(22.5, $preview['totals']['EUR'], 0.001);
        $this->assertSame($before, countElementsInTable(CostTables::LINES));

        $first = $importer->import($parsed, 0, 'costs-test.csv');
        $this->imports[] = $first['import'];
        $this->assertSame(4, $first['created']);
        $this->assertSame(1, $first['rejected']);

        $again = $importer->import($parsed, 0, 'costs-test.csv');
        $this->imports[] = $again['import'];
        $this->assertSame(0, $again['created']);
        $this->assertSame(4, $again['known']);
        $this->assertSame(4, countElementsInTable(CostTables::LINES, ['provider' => self::PROVIDER]));
        $this->assertSame(0, $importer->preview($parsed, 0)['new']);

        // Deux ressources nommées (la ligne sans ressource n'en crée pas), première et dernière date.
        $resources = getAllDataFromTable(CostTables::RESOURCES, ['provider' => self::PROVIDER]);
        $this->assertCount(2, $resources);
        $vm = array_values(array_filter($resources, static fn (array $r): bool => $r['resource'] === 'vm-test-1'))[0];
        $this->assertSame('2026-09-30', $vm['first_seen']);
        $this->assertSame('2026-10-01', $vm['last_seen']);
        $this->assertSame(0, (int) $vm['items_id']);
    }

    public function testReportKeepsOneTablePerCurrency(): void
    {
        $result = (new CostImporter())->import($this->parsed(), 0, 'costs-test.csv');
        $this->imports[] = $result['import'];

        $tables = [];
        foreach (CostReport::byProviderAndMonth() as $table) {
            $tables[$table['currency']] = $table;
        }
        $this->assertArrayHasKey('USD', $tables);
        $this->assertArrayHasKey('EUR', $tables);
        $this->assertEqualsWithDelta(22.5, $tables['EUR']['totals'][self::PROVIDER], 0.001);
        $this->assertEqualsWithDelta(2.0, $tables['USD']['totals'][self::PROVIDER], 0.001);
    }

    public function testManualLinkToAComputerAndTabContent(): void
    {
        global $DB;

        $result = (new CostImporter())->import($this->parsed(), 0, 'costs-test.csv');
        $this->imports[] = $result['import'];
        $computerId = (int) (new Computer())->add(['name' => 'VM finops test', 'entities_id' => 0]);
        $this->computers[] = $computerId;
        $resource = $DB->request([
            'FROM'  => CostTables::RESOURCES,
            'WHERE' => ['provider' => self::PROVIDER, 'resource' => 'vm-test-1'],
        ])->current();
        $this->assertNotNull($resource);
        $id = (int) $resource['id'];

        $this->assertFalse(Resource::link($id, 'User', 2), 'type d\'actif non autorisé');
        $this->assertTrue(Resource::link($id, 'Computer', $computerId));
        $linked = Resource::presentOne((new Resource())->find(['id' => $id])[$id]);
        $this->assertSame('VM finops test', $linked['asset']['name']);
        $this->assertEqualsWithDelta(21.5, $linked['costs']['EUR'], 0.001);

        $computer = new Computer();
        $computer->getFromDB($computerId);
        ob_start();
        Resource::displayTabContentForItem($computer);
        $html = (string) ob_get_clean();
        $this->assertStringContainsString('vm-test-1', $html);
        $this->assertStringContainsString(Display::month('2026-10'), $html);

        $this->assertTrue(Resource::link($id, '', 0));
        $this->assertSame(0, (int) (new Resource())->find(['id' => $id])[$id]['items_id']);
    }

    public function testDeletingAnImportDeletesItsLines(): void
    {
        $result = (new CostImporter())->import($this->parsed(), 0, 'costs-test.csv');
        $lines = ['plugin_finops_costimports_id' => $result['import']];
        $this->assertSame(4, countElementsInTable(CostTables::LINES, $lines));

        $this->assertTrue((new CostImport())->delete(['id' => $result['import']], true));
        $this->assertSame(0, countElementsInTable(CostTables::LINES, $lines));
    }

    /**
     * @return array{rows: list<array<string, string>>, errors: list<array{line: int, code: string}>,
     *     rejected: int, fatal: ?string, missing: list<string>}
     */
    private function oneLine(string $date, string $account, string $tags): array
    {
        $p = self::PROVIDER;

        return (new CsvCostParser('EUR', 1048576))->parseString(
            "date,provider,account,service,resource,cost,currency,tags\n"
            . "$date,$p,$account,Compute,vm-dates-1,3,EUR,$tags\n"
        );
    }

    /**
     * Ressource déjà connue : un import plus ancien n'avance que sa première date ; un import plus
     * récent avance la dernière date et reprend compte et étiquettes de la ligne la plus récente.
     */
    public function testLaterImportsMoveTheResourceDatesAndKeepTheLatestTags(): void
    {
        $importer = new CostImporter();
        $resource = static fn (): array => getAllDataFromTable(
            CostTables::RESOURCES,
            ['provider' => self::PROVIDER, 'resource' => 'vm-dates-1']
        );

        $june = $this->oneLine('2026-06-15', 'acct-june', 'env=prod');
        $this->imports[] = $importer->import($june, 0, 'june.csv')['import'];
        $rows = $resource();
        $this->assertCount(1, $rows);
        $row = reset($rows);
        $this->assertSame(['2026-06-15', '2026-06-15'], [$row['first_seen'], $row['last_seen']]);
        $this->assertSame('{"env":"prod"}', $row['tags']);

        // Ligne plus ancienne : première date reculée, le reste garde la ligne de juin.
        $may = $this->oneLine('2026-05-02', 'acct-may', 'env=old');
        $this->imports[] = $importer->import($may, 0, 'may.csv')['import'];
        $rows = $resource();
        $this->assertCount(1, $rows, 'toujours une seule ressource');
        $row = reset($rows);
        $this->assertSame(['2026-05-02', '2026-06-15'], [$row['first_seen'], $row['last_seen']]);
        $this->assertSame('acct-june', $row['account']);
        $this->assertSame('{"env":"prod"}', $row['tags']);

        // Ligne plus récente : dernière date avancée, étiquette corrigée chez le fournisseur reprise.
        $this->imports[] = $importer->import(
            $this->oneLine('2026-08-31', 'acct-august', 'env=staging;team=ops'),
            0,
            'august.csv'
        )['import'];
        $rows = $resource();
        $row = reset($rows);
        $this->assertSame(['2026-05-02', '2026-08-31'], [$row['first_seen'], $row['last_seen']]);
        $this->assertSame('acct-august', $row['account']);
        $this->assertSame('{"env":"staging","team":"ops"}', $row['tags']);
    }

    /**
     * Chaque code d'erreur du lecteur a son propre message (jamais le message générique), et
     * l'erreur de colonnes cite les colonnes manquantes. Pas de comparaison avec un texte traduit.
     */
    public function testEveryParserErrorCodeHasItsOwnMessage(): void
    {
        $codes = array_filter(
            (new \ReflectionClass(CsvCostParser::class))->getConstants(),
            static fn (string $name): bool => str_starts_with($name, 'E_'),
            ARRAY_FILTER_USE_KEY
        );
        $generic = CostImporter::errorLabel('finops-unknown-code');
        $labels = [];
        foreach ($codes as $name => $code) {
            $label = CostImporter::errorLabel((string) $code, ['usage_date', 'cost']);
            $this->assertNotSame('', $label, $name);
            if ($code !== CsvCostParser::E_UNREADABLE) {
                $this->assertNotSame($generic, $label, $name . ' : message générique');
            }
            $labels[$name] = $label;
        }
        $this->assertSame(count($labels), count(array_unique($labels)), 'un message par code');
        $this->assertStringContainsString('usage_date, cost', $labels['E_COLUMNS']);
    }
}
