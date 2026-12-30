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
use GlpiPlugin\Finops\CostAnomaly;
use GlpiPlugin\Finops\CostImport;
use GlpiPlugin\Finops\Install\AccountingExportTables;
use GlpiPlugin\Finops\Install\AnomalyTables;
use GlpiPlugin\Finops\Install\CostTables;
use GlpiPlugin\Finops\Install\ScalewayTables;
use GlpiPlugin\Finops\OvhAccount;
use GlpiPlugin\Finops\Scaleway\ScalewayException;
use GlpiPlugin\Finops\ScalewayAccount;
use GlpiPlugin\Finops\Source\ScalewaySource;
use GlpiPlugin\Finops\Source\SourceRegistry;
use GlpiPlugin\Finops\Tests\Fake\FakeScaleway;
use PHPUnit\Framework\TestCase;

final class ScalewayAccountTest extends TestCase
{
    private const NAME = 'finops-test-scaleway';
    private const TODAY = '2026-09-04';

    protected function tearDown(): void
    {
        global $DB;

        foreach ($DB->request(['FROM' => CostTables::IMPORTS, 'WHERE' => ['filename' => self::NAME]]) as $row) {
            (new CostImport())->delete(['id' => (int) $row['id']], true);
        }
        $DB->delete(CostTables::RESOURCES, ['resource' => FakeScaleway::PROJECT]);
        $DB->delete(ScalewayTables::ACCOUNTS, ['name' => self::NAME]);
        $DB->delete(AccountingExportTables::CLOSED_MONTHS, ['entities_id' => 0, 'usage_month' => '2026-09']);
        $_SESSION['MESSAGE_AFTER_REDIRECT'] = [];
    }

    /**
     * @return array<string, mixed>
     */
    private static function input(): array
    {
        return ['name' => self::NAME, 'entities_id' => 0, 'organization' => FakeScaleway::ORGANIZATION,
            'secret_key' => FakeScaleway::SECRET, 'months' => 1];
    }

    private function account(): ScalewayAccount
    {
        $account = new ScalewayAccount();
        $id = (int) $account->add(self::input());
        $this->assertGreaterThan(0, $id);
        $this->assertTrue($account->getFromDB($id));

        return $account;
    }

    /**
     * @return array<string, array{0: string, 1: string}> Catégorie => montant et jour.
     */
    private function lines(): array
    {
        global $DB;

        $lines = [];
        foreach ($DB->request(['FROM' => CostTables::LINES, 'WHERE' => ['provider' => 'scaleway']]) as $row) {
            $this->assertSame('EUR', $row['currency']);
            $lines[(string) $row['service']] = [(string) $row['cost'], (string) $row['usage_date']];
        }
        ksort($lines);

        return $lines;
    }

    public function testTheKeyIsEncryptedDeclaredAndNeverListed(): void
    {
        $account = $this->account();
        $this->assertNotSame(FakeScaleway::SECRET, $account->fields['secret_key']);
        $this->assertSame(FakeScaleway::SECRET, (new GLPIKey())->decrypt($account->fields['secret_key']));
        $this->assertContains(ScalewayTables::ACCOUNTS . '.secret_key', (new GLPIKey())->getFields());

        $listed = array_column(ScalewayAccount::listing(), null, 'id')[$account->getID()];
        $this->assertTrue($listed['keys_set']);
        $this->assertSame('', $listed['failure']);
        $this->assertArrayNotHasKey('secret_key', $listed);
        $this->assertStringNotContainsString(FakeScaleway::SECRET, (string) json_encode($listed));
    }

    public function testTheSavedKeyStaysWithItsOrganization(): void
    {
        $account = $this->account();
        $id = (int) $account->getID();
        $same = ['id' => $id, 'organization' => strtoupper(FakeScaleway::ORGANIZATION), 'secret_key' => '',
            'months' => 99];
        $this->assertTrue($account->update($same));
        $account->getFromDB($id);
        $this->assertSame(ScalewayAccount::MAX_MONTHS, (int) $account->fields['months']);
        $this->assertSame(FakeScaleway::SECRET, (new GLPIKey())->decrypt($account->fields['secret_key']));

        $other = ['id' => $id, 'organization' => FakeScaleway::PROJECT];
        $this->assertFalse($account->update($other));
        $this->assertTrue($account->update($other + ['secret_key' => FakeScaleway::PROJECT]));
    }

    public function testInvalidInputIsRefused(): void
    {
        $refused = [['name' => ' '], ['organization' => 'mon-organisation'], ['secret_key' => ''],
            ['secret_key' => 'SCWFICTIF']];
        foreach ($refused as $bad) {
            $this->assertFalse((new ScalewayAccount())->add($bad + self::input()), (string) json_encode($bad));
        }
    }

    public function testReadImportsOnceCorrectsTheCurrentMonthAndKeepsAClosedOne(): void
    {
        global $DB;

        $account = $this->account();
        $result = $account->readCosts(new FakeScaleway(), self::TODAY);
        $this->assertSame([true, 2, 0, 0, 1], [
            $result['ok'], $result['created'], $result['known'], $result['corrected'], $result['rejected'],
        ]);
        $expected = ['Compute' => ['11.250000', '2026-09-03'], 'Subscription' => ['-1.750000', '2026-09-03']];
        $this->assertSame($expected, $this->lines());
        $this->assertSame(1, countElementsInTable(CostTables::RESOURCES, ['resource' => FakeScaleway::PROJECT]));

        $later = new FakeScaleway();
        $later->units = 30;
        $later->updatedAt = '2026-09-10T00:00:00Z';
        $again = $account->readCosts($later, '2026-09-10');
        $this->assertSame([0, 2, 1], [$again['created'], $again['known'], $again['corrected']]);
        $corrected = ['Compute' => ['31.250000', '2026-09-10'], 'Subscription' => ['-1.750000', '2026-09-10']];
        $this->assertSame($corrected, $this->lines());
        $this->assertNotSame(ScalewayAccount::readSummary($result), ScalewayAccount::readSummary($again));
        $this->assertStringNotContainsString(
            'Unreadable',
            ScalewayAccount::readSummary(['rejected' => 0] + $again)
        );

        $DB->insert(AccountingExportTables::CLOSED_MONTHS, ['entities_id' => 0, 'usage_month' => '2026-09']);
        $this->assertSame(0, $account->readCosts(new FakeScaleway(), self::TODAY)['corrected']);
        $this->assertSame($corrected, $this->lines());
    }

    public function testMonthlyTotalsAreNeverAnomalies(): void
    {
        $account = $this->account();
        $account->update(['id' => $account->getID(), 'months' => 3]);
        $account->getFromDB((int) $account->getID());
        $account->readCosts(new FakeScaleway(), self::TODAY);
        CostAnomaly::detect(self::TODAY);
        $this->assertSame(0, countElementsInTable(AnomalyTables::ANOMALIES, ['provider' => 'scaleway']));
    }

    public function testAFailedReadWritesNothingAndKeepsTheLastSuccess(): void
    {
        $account = $this->account();
        $broken = new FakeScaleway();
        $broken->secondPageStatus = 500;
        $this->assertFalse($account->readCosts($broken, self::TODAY)['ok']);
        $this->assertSame([], $this->lines());

        $account->readCosts(new FakeScaleway(), self::TODAY);
        $success = $account->fields['last_success'];
        $broken->status = 403;
        $account->readCosts($broken, self::TODAY);
        $account->getFromDB((int) $account->getID());
        $this->assertSame(OvhAccount::STATUS_ERROR, $account->fields['last_status']);
        $this->assertSame(ScalewayException::R_FORBIDDEN, $account->fields['last_message']);
        $this->assertSame($success, $account->fields['last_success']);
        $listed = array_column(ScalewayAccount::listing(), null, 'id')[$account->getID()];
        $this->assertStringContainsString('BillingReadOnly', $listed['failure']);
    }

    public function testTheConnectionTestImportsNothing(): void
    {
        $account = $this->account();
        $api = new FakeScaleway();
        $this->assertTrue($account->testConnection($api)['ok']);
        $this->assertCount(1, $api->requests);
        $this->assertSame([], $this->lines());
        $refusing = new FakeScaleway();
        $refusing->status = 401;
        $result = $account->testConnection($refusing);
        $this->assertFalse($result['ok']);
        $this->assertNotSame('', $result['message']);
    }

    public function testTheSourceIsDeclared(): void
    {
        $source = SourceRegistry::get('scaleway-billing');
        $this->assertInstanceOf(ScalewaySource::class, $source);
        $this->assertTrue($source->isAvailable());
        $this->assertSame(ScalewaySource::KIND_API, $source->kind());
        $this->assertSame('Scaleway', $source->label());
        $this->assertNotSame('', $source->description());
        $this->assertSame(ScalewayAccount::getIcon(), $source->icon());
        $this->assertNotSame('', ScalewayAccount::getTypeName(1));
    }
}
