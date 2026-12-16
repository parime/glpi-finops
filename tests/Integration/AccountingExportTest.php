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
use GlpiPlugin\Finops\AccountingExport;
use GlpiPlugin\Finops\ClosedMonth;
use GlpiPlugin\Finops\Config;
use GlpiPlugin\Finops\CostImport;
use GlpiPlugin\Finops\Import\CostImporter;
use GlpiPlugin\Finops\Import\CsvCostParser;
use GlpiPlugin\Finops\Install\AccountingExportTables;
use GlpiPlugin\Finops\Install\CostTables;
use PHPUnit\Framework\TestCase;
use Session;

/**
 * Export comptable (issue #22) sur des coûts importés dans la base de test : regroupement par
 * entité, centre de coût et devise, entités de la session seulement, formules neutralisées, format
 * réglé, journal, mois clos (import et suppression refusés) et réouverture. Mois isolé (2011-09).
 * Données fictives, supprimées à la fin. Aucun texte traduit comparé.
 */
final class AccountingExportTest extends TestCase
{
    private const PROVIDER = 'finops-test-compta';
    private const MONTH = '2011-09';

    /** @var array<string, string> */
    private array $config = [];
    /** @var list<int> */
    private array $imports = [];
    private int $parent = 0;
    private int $child = 0;

    protected function setUp(): void
    {
        $this->config = Config::load();
        Config::save([
            'cost_center_tag' => 'cost-center',
            'csv_separator' => 'semicolon', 'csv_decimal' => 'comma', 'csv_encoding' => 'utf-8',
        ] + $this->config);
        Session::changeActiveEntities(0, true);

        $suffix = bin2hex(random_bytes(3));
        $this->parent = (int) (new Entity())->add(['name' => 'FinOps compta ' . $suffix, 'entities_id' => 0]);
        $this->child = (int) (new Entity())->add([
            'name' => 'FinOps compta fille ' . $suffix, 'entities_id' => $this->parent,
        ]);
        $this->assertGreaterThan(0, $this->child);
        Session::changeActiveEntities(0, true);

        // Entité parente : CC1 100 + cc1 50 (même centre de coût), 20 sans étiquette, 5 sur un centre
        // de coût qui ressemble à une formule, 7 USD sur CC1. Entité fille : CC2 30.
        $p = self::PROVIDER;
        $this->imports[] = $this->import(
            "date,provider,account,service,resource,cost,currency,tags\n"
            . "2011-09-03,$p,acct-1,Compute,vm-1,100,EUR,cost-center=CC1\n"
            . "2011-09-04,$p,acct-1,Compute,vm-2,50.256,EUR,cost-center=cc1\n"
            . "2011-09-05,$p,acct-1,Network,net-1,20,EUR,\n"
            . "2011-09-06,$p,acct-1,Storage,disk-1,5,EUR,cost-center==HYPERLINK(1)\n"
            . "2011-09-07,$p,acct-1,Compute,vm-3,7,USD,cost-center=CC1\n",
            $this->parent
        );
        $this->imports[] = $this->import(
            "date,provider,account,service,resource,cost,currency,tags\n"
            . "2011-09-08,$p,acct-c,Compute,vm-c,30,EUR,cost-center=CC2\n",
            $this->child
        );
    }

    private function import(string $csv, int $entity): int
    {
        $parsed = (new CsvCostParser('EUR', 1048576))->parseString($csv);

        return (new CostImporter())->import($parsed, $entity, 'compta-' . $entity . '.csv')['import'];
    }

    protected function tearDown(): void
    {
        global $DB;

        Session::changeActiveEntities(0, true);
        $DB->delete(AccountingExportTables::CLOSED_MONTHS, ['usage_month' => self::MONTH]);
        $DB->delete(AccountingExportTables::EXPORTS, ['usage_month' => self::MONTH]);
        foreach ($this->imports as $import) {
            (new CostImport())->delete(['id' => $import], true);
        }
        $DB->delete(CostTables::LINES, ['provider' => self::PROVIDER]);
        $DB->delete(CostTables::RESOURCES, ['provider' => self::PROVIDER]);
        foreach ([$this->child, $this->parent] as $entity) {
            if ($entity > 0) {
                (new Entity())->delete(['id' => $entity], true);
            }
        }
        Config::save($this->config);
    }

    /**
     * Lignes de l'export pour les entités du test, indexées par « entité|centre de coût|devise ».
     *
     * @return array<string, array{amount: float, lines: int}>
     */
    private function rows(): array
    {
        $out = [];
        foreach (AccountingExport::rows(self::MONTH) as $row) {
            if (in_array($row['entity_id'], [$this->parent, $this->child], true)) {
                $key = ($row['entity_id'] === $this->parent ? 'parent' : 'child')
                    . '|' . $row['cost_center'] . '|' . $row['currency'];
                $out[$key] = ['amount' => round($row['amount'], 3), 'lines' => $row['lines']];
            }
        }
        ksort($out);

        return $out;
    }

    public function testRowsByEntityCostCenterAndCurrency(): void
    {
        // Clés triées par ksort() : « | » vient après les lettres et « = ».
        $this->assertSame([
            'child|CC2|EUR'               => ['amount' => 30.0, 'lines' => 1],
            'parent|=HYPERLINK(1)|EUR'    => ['amount' => 5.0, 'lines' => 1],
            'parent|CC1|EUR'              => ['amount' => 150.256, 'lines' => 2],
            'parent|CC1|USD'              => ['amount' => 7.0, 'lines' => 1],
            'parent||EUR'                 => ['amount' => 20.0, 'lines' => 1],
        ], $this->rows());
    }

    public function testRowsAreLimitedToTheSessionEntities(): void
    {
        Session::changeActiveEntities($this->child, false);
        $this->assertSame(['child|CC2|EUR'], array_keys($this->rows()));
        foreach (AccountingExport::rows(self::MONTH) as $row) {
            $this->assertSame($this->child, $row['entity_id']);
        }

        Session::changeActiveEntities($this->parent, false);
        $this->assertNotContains('child|CC2|EUR', array_keys($this->rows()));
    }

    public function testCsvNeutralizesFormulasAndFollowsTheFormat(): void
    {
        Session::changeActiveEntities($this->parent, false);
        $csv = AccountingExport::csv(self::MONTH, AccountingExport::rows(self::MONTH), Config::csvSettings());
        $lines = explode("\r\n", rtrim($csv, "\r\n"));
        $this->assertCount(5, $lines);
        $body = implode("\n", array_slice($lines, 1));
        $this->assertStringContainsString(";'=HYPERLINK(1);5,00;EUR;1", $body);
        $this->assertStringNotContainsString(';=HYPERLINK', $body);
        $this->assertStringContainsString(';CC1;150,26;EUR;2', $body);
        $this->assertStringContainsString(';' . $this->parent . ';', $body);
        $this->assertStringStartsWith(self::MONTH . ';', $lines[1]);

        $point = AccountingExport::csv(
            self::MONTH,
            AccountingExport::rows(self::MONTH),
            ['separator' => 'comma', 'decimal' => 'comma', 'encoding' => 'utf-8']
        );
        $this->assertStringContainsString(',CC1,150.26,EUR,2', $point);
    }

    public function testExportJournalCloseAndReopen(): void
    {
        global $DB;

        Session::changeActiveEntities($this->child, false);
        $export = AccountingExport::export(self::MONTH, true);
        $this->assertSame(1, $export['rows']);
        $this->assertStringContainsString('CC2', $export['content']);
        $this->assertStringNotContainsString('CC1', $export['content']);

        $journal = $DB->request([
            'FROM'  => AccountingExportTables::EXPORTS,
            'WHERE' => ['usage_month' => self::MONTH, 'action' => AccountingExport::ACTION_EXPORT],
        ]);
        $this->assertCount(1, $journal);
        $entry = $journal->current();
        $this->assertSame($this->child, (int) $entry['entities_id']);
        $this->assertSame((int) Session::getLoginUserID(), (int) $entry['users_id']);
        $this->assertSame(1, (int) $entry['is_closing']);
        $this->assertSame(1, (int) $entry['rows_count']);
        $this->assertEquals(['EUR' => 30.0], json_decode((string) $entry['totals'], true));
        $this->assertSame('semicolon|comma|utf-8', $entry['format']);

        // Mois clos dans l'entité exportée seulement.
        $this->assertTrue(ClosedMonth::isClosed($this->child, self::MONTH));
        $this->assertFalse(ClosedMonth::isClosed($this->parent, self::MONTH));

        // Import refusé dans le mois clos, accepté pour un autre mois et dans l'entité parente.
        $p = self::PROVIDER;
        $csv = "date,provider,account,service,resource,cost,currency,tags\n"
            . "2011-09-20,$p,acct-c,Compute,vm-late,9,EUR,cost-center=CC2\n"
            . "2011-10-01,$p,acct-c,Compute,vm-late,9,EUR,cost-center=CC2\n";
        $parsed = (new CsvCostParser('EUR', 1048576))->parseString($csv);
        $preview = (new CostImporter())->preview($parsed, $this->child);
        $this->assertSame(1, $preview['frozen']);
        $this->assertSame([self::MONTH], $preview['frozen_months']);
        $this->assertSame(1, $preview['new']);
        $result = (new CostImporter())->import($parsed, $this->child, 'compta-late.csv');
        $this->imports[] = $result['import'];
        $this->assertSame(1, $result['created']);
        $this->assertSame(1, $result['frozen']);
        $this->assertSame(1, countElementsInTable(CostTables::LINES, [
            'entities_id' => $this->child, 'usage_month' => self::MONTH,
        ]));
        Session::changeActiveEntities(0, true);
        $parent = (new CostImporter())->import(
            (new CsvCostParser('EUR', 1048576))->parseString(
                "date,provider,account,service,resource,cost,currency\n2011-09-21,$p,acct-1,Compute,vm-9,1,EUR\n"
            ),
            $this->parent,
            'compta-parent.csv'
        );
        $this->imports[] = $parent['import'];
        $this->assertSame(1, $parent['created']);

        // Suppression de l'import de la fille refusée tant que le mois est clos.
        $childImport = $this->imports[1];
        $this->assertTrue(ClosedMonth::importIsFrozen($childImport, $this->child));
        $this->assertFalse((new CostImport())->can($childImport, PURGE));
        $this->assertTrue((new CostImport())->can($parent['import'], PURGE));

        // Réouverture depuis l'entité parente seule : la fille n'est pas dans la session.
        Session::changeActiveEntities($this->parent, false);
        $this->assertSame(0, AccountingExport::reopen(self::MONTH));
        $this->assertTrue(ClosedMonth::isClosed($this->child, self::MONTH));

        Session::changeActiveEntities($this->child, false);
        $this->assertSame(1, AccountingExport::reopen(self::MONTH));
        $this->assertFalse(ClosedMonth::isClosed($this->child, self::MONTH));
        $this->assertSame(1, countElementsInTable(AccountingExportTables::EXPORTS, [
            'usage_month' => self::MONTH, 'action' => AccountingExport::ACTION_REOPEN,
        ]));
        $this->assertTrue((new CostImport())->can($childImport, PURGE));
    }

    public function testJournalAndClosedMonthsFollowTheSessionEntities(): void
    {
        Session::changeActiveEntities($this->child, false);
        AccountingExport::export(self::MONTH, true);

        Session::changeActiveEntities($this->parent, false);
        $this->assertSame([], array_filter(
            AccountingExport::journal(100),
            static fn (array $entry): bool => $entry['month'] === self::MONTH
        ));
        $this->assertSame([], array_filter(
            ClosedMonth::listing(),
            static fn (array $entry): bool => $entry['month'] === self::MONTH
        ));

        Session::changeActiveEntities($this->parent, true);
        $this->assertCount(1, array_filter(
            AccountingExport::journal(100),
            static fn (array $entry): bool => $entry['month'] === self::MONTH && $entry['closing']
        ));
        $this->assertCount(1, array_filter(
            ClosedMonth::listing(),
            static fn (array $entry): bool => $entry['month'] === self::MONTH && count($entry['entities']) === 1
        ));
    }
}
