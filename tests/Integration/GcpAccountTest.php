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

use GLPIKey;
use GlpiPlugin\Finops\CostImport;
use GlpiPlugin\Finops\Gcp\BillingLines;
use GlpiPlugin\Finops\Gcp\GcpException;
use GlpiPlugin\Finops\GcpAccount;
use GlpiPlugin\Finops\Import\CostImporter;
use GlpiPlugin\Finops\Import\CsvCostParser;
use GlpiPlugin\Finops\Install\AccountingExportTables;
use GlpiPlugin\Finops\Install\CostTables;
use GlpiPlugin\Finops\Install\GcpTables;
use GlpiPlugin\Finops\OvhAccount;
use GlpiPlugin\Finops\Source\CostSource;
use GlpiPlugin\Finops\Source\SourceRegistry;
use GlpiPlugin\Finops\Tests\Fake\FakeBigQuery;
use PHPUnit\Framework\TestCase;

/**
 * Lecture d'un export de facturation Google Cloud, contre le faux BigQuery, et import du même résultat
 * en CSV : clé, volume, lignes tardives, mois clos, autres sources (issue #5).
 */
final class GcpAccountTest extends TestCase
{
    private const NAME = 'finops-test-gcp';
    private const TODAY = '2026-09-04';

    protected function tearDown(): void
    {
        global $DB;

        foreach ($DB->request(['FROM' => CostTables::IMPORTS, 'WHERE' => ['filename' => self::NAME]]) as $row) {
            (new CostImport())->delete(['id' => (int) $row['id']], true);
        }
        $DB->delete(CostTables::RESOURCES, ['provider' => BillingLines::PROVIDER, 'resource' => 'site-web']);
        $DB->delete(GcpTables::ACCOUNTS, ['name' => self::NAME]);
        $DB->delete(AccountingExportTables::CLOSED_MONTHS, ['entities_id' => 0, 'usage_month' => '2026-09']);
        $_SESSION['MESSAGE_AFTER_REDIRECT'] = [];
    }

    /**
     * @return array<string, mixed>
     */
    private static function input(): array
    {
        return ['name' => self::NAME, 'entities_id' => 0, 'billing_table' => FakeBigQuery::TABLE,
            'service_key' => FakeBigQuery::key()];
    }

    /**
     * @param array<string, mixed> $changes
     */
    private function account(array $changes = []): GcpAccount
    {
        $account = new GcpAccount();
        $id = (int) $account->add($changes + self::input());
        $this->assertGreaterThan(0, $id);
        $this->assertTrue($account->getFromDB($id));

        return $account;
    }

    /**
     * @param list<array<string, string|null>>|null $rows
     */
    private static function api(?array $rows = null): FakeBigQuery
    {
        $api = new FakeBigQuery();
        $api->rows = $rows ?? FakeBigQuery::month();

        return $api;
    }

    /**
     * @return list<string> « jour mois compte service montant », triés.
     */
    private function lines(): array
    {
        global $DB;

        $lines = [];
        foreach ($DB->request(['FROM' => CostTables::LINES, 'WHERE' => ['provider' => 'gcp']]) as $row) {
            $this->assertSame('EUR', $row['currency']);
            $lines[] = implode(' ', [
                $row['usage_date'], $row['usage_month'], $row['account'], $row['service'], $row['cost'],
            ]);
        }
        sort($lines);

        return $lines;
    }

    private static function close(): void
    {
        global $DB;

        $DB->insert(AccountingExportTables::CLOSED_MONTHS, ['entities_id' => 0, 'usage_month' => '2026-09']);
    }

    public function testTheKeyIsEncryptedDeclaredAndNeverListed(): void
    {
        $account = $this->account();
        $clear = (string) (new GLPIKey())->decrypt($account->fields['service_key']);
        $this->assertStringContainsString('PRIVATE KEY', $clear);
        $this->assertStringNotContainsString('PRIVATE KEY', $account->fields['service_key']);
        // Seuls les champs utiles sont gardés ; l'adresse de jeton du fichier est ignorée.
        $this->assertStringNotContainsString('example.test', $clear);
        $this->assertContains(GcpTables::ACCOUNTS . '.service_key', (new GLPIKey())->getFields());
        $this->assertSame(FakeBigQuery::EMAIL, $account->fields['client_email']);
        $this->assertSame(GcpAccount::DEFAULT_GIB, (int) $account->fields['max_gib']);
        $this->assertSame(GcpAccount::DEFAULT_MONTHS, (int) $account->fields['months']);

        $listed = array_column(GcpAccount::listing(), null, 'id')[$account->getID()];
        $this->assertTrue($listed['keys_set']);
        $this->assertFalse($listed['detailed']);
        $this->assertFalse($listed['estimated']);
        $this->assertSame('', $listed['failure']);
        $this->assertArrayNotHasKey('service_key', $listed);
        $this->assertStringNotContainsString('PRIVATE KEY', (string) json_encode($listed));
    }

    public function testTheSavedKeyStaysWithItsTableAndProject(): void
    {
        $account = $this->account();
        $id = (int) $account->getID();
        $bounds = ['id' => $id, 'months' => 99, 'max_gib' => 0, 'service_key' => '',
            'billing_table' => FakeBigQuery::TABLE, 'job_project' => ''];
        $this->assertTrue($account->update($bounds));
        $account->getFromDB($id);
        $this->assertSame(GcpAccount::MAX_MONTHS, (int) $account->fields['months']);
        $this->assertSame(GcpAccount::MIN_GIB, (int) $account->fields['max_gib']);
        $this->assertNotSame('', $account->fields['service_key']);

        foreach (['billing_table' => FakeBigQuery::DETAILED, 'job_project' => 'autre-projet'] as $field => $value) {
            $change = ['id' => $id, $field => $value];
            $this->assertFalse($account->update($change), $field);
            $this->assertTrue($account->update($change + ['service_key' => FakeBigQuery::key()]), $field);
        }
    }

    public function testInvalidInputIsRefused(): void
    {
        $refused = [['name' => ' '], ['billing_table' => 'projet-fictif.facturation.ventes'],
            ['billing_table' => FakeBigQuery::TABLE . '` WHERE TRUE'], ['job_project' => 'Mon Projet'],
            ['service_key' => ''], ['service_key' => '{"type":"authorized_user"}']];
        foreach ($refused as $bad) {
            $this->assertFalse((new GcpAccount())->add($bad + self::input()), (string) json_encode($bad));
        }
    }

    public function testTheEstimateImportsNothingAndIsForgottenWhenTheSettingsChange(): void
    {
        $account = $this->account();
        $id = (int) $account->getID();
        $api = self::api();
        $result = $account->estimate($api, self::TODAY);
        $this->assertSame([true, 52428800, false], [$result['ok'], $result['bytes'], $result['over']]);
        $this->assertSame('token table dry', $api->steps());
        $this->assertSame([], $this->lines());
        $account->getFromDB($id);
        $this->assertSame(52428800, (int) $account->fields['estimated_bytes']);
        $this->assertTrue($account->update(['id' => $id, 'months' => 3]));
        $account->getFromDB($id);
        $this->assertNull($account->fields['estimated_bytes']);

        $api->volume = 11 * 1073741824;
        $over = $account->estimate($api, self::TODAY);
        $this->assertTrue($over['over']);
        $this->assertNotSame(GcpAccount::estimateSummary($result), GcpAccount::estimateSummary($over));
        $this->assertTrue(array_column(GcpAccount::listing(), null, 'id')[$id]['over']);

        // Au-delà du plafond, la requête facturée n'est jamais lancée.
        $refused = self::api();
        $refused->volume = $api->volume;
        $this->assertFalse($account->readCosts($refused, self::TODAY)['ok']);
        $this->assertSame('token table dry', $refused->steps());
        $account->getFromDB($id);
        $this->assertSame(GcpException::R_VOLUME, $account->fields['last_message']);
    }

    public function testATableWithoutArrivalPartitionIsRefusedBeforeAnyQuery(): void
    {
        $account = $this->account();
        foreach ([null, ['type' => 'DAY', 'field' => 'usage_start_time']] as $partitioning) {
            $api = self::api();
            $api->partitioning = $partitioning;
            $result = $account->estimate($api, self::TODAY);
            $this->assertFalse($result['ok']);
            $this->assertSame((new GcpException(GcpException::R_PARTITION))->label(), $result['message']);
            $this->assertSame('token table', $api->steps());
        }
    }

    public function testLateLinesCorrectTheMonthWithoutDuplicatesAndAClosedMonthStays(): void
    {
        $account = $this->account();
        $first = $account->readCosts(self::api(), self::TODAY);
        $this->assertSame([true, 4, 0, 0, 0], [
            $first['ok'], $first['created'], $first['known'], $first['corrected'], $first['skipped'],
        ]);
        $this->assertSame([
            '2026-08-31 2026-09 site-web Cloud Storage 0.750000',
            '2026-09-02 2026-09 ' . FakeBigQuery::BILLING_ACCOUNT . ' Invoice 2.150000',
            '2026-09-02 2026-09 site-web Compute Engine -2.500000',
            '2026-09-02 2026-09 site-web Compute Engine 12.500000',
        ], $this->lines());

        // Plus tard : un jour déjà importé a monté, une taxe est annulée, une ligne arrive.
        $rows = FakeBigQuery::month();
        $rows[0]['amount'] = '13.75';
        $rows[3]['amount'] = '0';
        $rows[] = FakeBigQuery::row(['usage_date' => '2026-09-03', 'amount' => '4']);
        $rows[] = FakeBigQuery::row(['usage_date' => '2026-09-03', 'service_id' => 'nul', 'amount' => '0']);
        $second = $account->readCosts(self::api($rows), self::TODAY);
        $this->assertSame([1, 3, 2], [$second['created'], $second['known'], $second['corrected']]);
        $expected = [
            '2026-08-31 2026-09 site-web Cloud Storage 0.750000',
            '2026-09-02 2026-09 ' . FakeBigQuery::BILLING_ACCOUNT . ' Invoice 0.000000',
            '2026-09-02 2026-09 site-web Compute Engine -2.500000',
            '2026-09-02 2026-09 site-web Compute Engine 13.750000',
            '2026-09-03 2026-09 site-web Compute Engine 4.000000',
        ];
        $this->assertSame($expected, $this->lines());
        $listed = array_column(GcpAccount::listing(), null, 'id')[$account->getID()];
        $this->assertNotSame('', $listed['billed']);

        self::close();
        $rows[] = FakeBigQuery::row(['usage_date' => '2026-09-04']);
        $rows[] = FakeBigQuery::row(['currency' => 'euro']);
        $closed = $account->readCosts(self::api($rows), self::TODAY);
        $this->assertSame([0, 0, 1, 1], [
            $closed['created'], $closed['corrected'], $closed['frozen'], $closed['rejected'],
        ]);
        $this->assertSame($expected, $this->lines());
        $this->assertNotSame(GcpAccount::readSummary($first), GcpAccount::readSummary($closed));
    }

    public function testAFailedReadWritesNothingAndKeepsTheLastSuccess(): void
    {
        $account = $this->account();
        $broken = self::api();
        $broken->status = 403;
        $broken->reason = 'quotaExceeded';
        $broken->failingStep = 'page';
        $this->assertFalse($account->readCosts($broken, self::TODAY)['ok']);
        $this->assertSame([], $this->lines());

        $account->readCosts(self::api(), self::TODAY);
        $success = $account->fields['last_success'];
        $denied = self::api();
        $denied->status = 403;
        $denied->reason = 'accessDenied';
        $account->readCosts($denied, self::TODAY);
        $account->getFromDB((int) $account->getID());
        $this->assertSame(OvhAccount::STATUS_ERROR, $account->fields['last_status']);
        $this->assertSame(GcpException::R_FORBIDDEN, $account->fields['last_message']);
        $this->assertSame($success, $account->fields['last_success']);
        $listed = array_column(GcpAccount::listing(), null, 'id')[$account->getID()];
        $this->assertSame((new GcpException(GcpException::R_FORBIDDEN))->label(), $listed['failure']);
        $this->assertCount(4, $this->lines());
    }

    /**
     * @param list<array<string, string|null>> $rows
     * @return array{rows: list<array<string, string>>, errors: list<array{line: int, code: string}>,
     *     rejected: int, fatal: ?string, missing: list<string>, format: string, variant: string}
     */
    private static function parsed(array $rows): array
    {
        return (new CsvCostParser())->parseString(FakeBigQuery::csv($rows));
    }

    public function testTheSavedCsvIsPreviewedThenCompletesWhatTheApiRead(): void
    {
        $this->account()->readCosts(self::api(), self::TODAY);
        $rows = FakeBigQuery::month();
        $rows[0]['amount'] = '13.5';
        $rows[] = FakeBigQuery::row(['usage_date' => '2026-09-03', 'amount' => '4']);
        $rows[] = FakeBigQuery::row(['usage_date' => '2026-09-03', 'service_id' => 'nul', 'amount' => '0']);

        $importer = new CostImporter();
        $parsed = self::parsed($rows);
        $this->assertSame(CsvCostParser::FORMAT_GCP, $parsed['format']);
        $prepared = $importer->prepare($parsed, 0);
        $preview = $importer->preview($prepared, 0);
        $this->assertSame([1, 4, 1, 0], [
            $preview['new'], $preview['known'], $preview['revised'], $prepared['skipped'],
        ]);
        $this->assertSame(['EUR' => 1.0], $preview['revised_totals']);
        $this->assertCount(4, $this->lines(), "l'aperçu n'écrit rien");

        $result = $importer->importFile($parsed, 0, self::NAME);
        $this->assertSame([1, 1, 0], [$result['created'], $result['corrected'], $result['skipped']]);
        $this->assertCount(5, $this->lines());
        $again = $importer->importFile($parsed, 0, self::NAME);
        $this->assertSame([0, 0], [$again['created'], $again['corrected']]);
    }

    public function testAMonthReadFromAnotherSourceIsNotCountedTwice(): void
    {
        $this->account()->readCosts(self::api(), self::TODAY);

        // Le même mois dans l'export détaillé : écarté, par fichier comme par API.
        $rows = array_map(
            static fn (array $row): array => $row + ['resource_name' => '', 'resource_global_name' => ''],
            FakeBigQuery::month()
        );
        $rows[] = array_replace($rows[0], ['invoice_month' => '202608', 'usage_date' => '2026-08-15']);
        $detailed = $this->account(['billing_table' => FakeBigQuery::DETAILED]);
        $file = (new CostImporter())->prepare(self::parsed($rows), 0);
        $this->assertSame([4, 1], [$file['skipped'], count($file['rows'])]);

        $read = $detailed->readCosts(self::api($rows), self::TODAY);
        $this->assertSame([1, 4], [$read['created'], $read['skipped']]);
        $this->assertStringContainsString(GcpAccount::skippedMessage(4), GcpAccount::readSummary($read));
        $this->assertCount(5, $this->lines());
    }

    public function testBothSourcesAreDeclaredWithTheirQueries(): void
    {
        $kinds = ['gcp-billing' => CostSource::KIND_FILE, 'gcp-bigquery' => CostSource::KIND_API];
        foreach ($kinds as $key => $kind) {
            $source = SourceRegistry::get($key);
            $this->assertNotNull($source, $key);
            $this->assertTrue($source->isAvailable());
            $this->assertSame($kind, $source->kind());
            $this->assertNotSame('', $source->label());
            $this->assertNotSame('', $source->description());
            $this->assertSame(GcpAccount::getIcon(), $source->icon());
        }
        $this->assertSame([false, true], array_column(GcpAccount::exampleQueries(self::TODAY), 'detailed'));
        $this->assertSame(GcpAccount::MAX_GIB, GcpAccount::limits()['max_gib']);
        $this->assertNotSame('', GcpAccount::getTypeName(1));
    }
}
