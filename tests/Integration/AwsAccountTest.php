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

use CronTask;
use GLPIKey;
use GlpiPlugin\Finops\AwsAccount;
use GlpiPlugin\Finops\CostImport;
use GlpiPlugin\Finops\Import\CostImporter;
use GlpiPlugin\Finops\Install\AwsTables;
use GlpiPlugin\Finops\Install\CostTables;
use GlpiPlugin\Finops\Tests\Fake\FakeCostExplorer;
use PHPUnit\Framework\TestCase;

final class AwsAccountTest extends TestCase
{
    private const NAME = 'finops-test-aws';
    private const CUR_FILE = 'finops-test-aws-cur.csv';
    private const TODAY = '2026-10-15';

    protected function tearDown(): void
    {
        global $DB;

        foreach ([self::NAME, self::CUR_FILE] as $filename) {
            foreach ($DB->request(['FROM' => CostTables::IMPORTS, 'WHERE' => ['filename' => $filename]]) as $row) {
                (new CostImport())->delete(['id' => (int) $row['id']], true);
            }
        }
        $DB->delete(CostTables::RESOURCES, ['provider' => 'aws', 'account' => FakeCostExplorer::ACCOUNT_A]);
        $DB->delete(AwsTables::ACCOUNTS, ['name' => self::NAME]);
        $_SESSION['MESSAGE_AFTER_REDIRECT'] = [];
    }

    private function account(int $months = 2): AwsAccount
    {
        $account = new AwsAccount();
        $id = (int) $account->add([
            'name'              => self::NAME,
            'entities_id'       => 0,
            'access_key_id'     => FakeCostExplorer::ACCESS_KEY,
            'secret_access_key' => FakeCostExplorer::SECRET,
            'months'            => $months,
            'max_calls'         => 99,
        ]);
        $this->assertGreaterThan(0, $id);
        $this->assertTrue($account->getFromDB($id));

        return $account;
    }

    private function lines(): int
    {
        global $DB;

        return count($DB->request([
            'FROM'  => CostTables::LINES,
            'WHERE' => ['provider' => 'aws', 'account' => FakeCostExplorer::ACCOUNT_A],
        ]));
    }

    public function testKeysAreEncryptedAndNeverListed(): void
    {
        $account = $this->account();
        $this->assertNotSame(FakeCostExplorer::SECRET, $account->fields['secret_access_key']);
        $key = new GLPIKey();
        $this->assertSame(FakeCostExplorer::SECRET, $key->decrypt($account->fields['secret_access_key']));
        $this->assertSame(FakeCostExplorer::ACCESS_KEY, $key->decrypt($account->fields['access_key_id']));
        $this->assertSame(AwsAccount::MAX_CALLS, (int) $account->fields['max_calls']);
        $this->assertSame(0, (int) $account->fields['is_scheduled']);
        $listed = array_values(array_filter(
            AwsAccount::listing(),
            static fn (array $row): bool => $row['id'] === $account->getID()
        ));
        $this->assertCount(1, $listed);
        $this->assertTrue($listed[0]['keys_set']);
        $dump = (string) json_encode($listed);
        $secrets = [FakeCostExplorer::ACCESS_KEY, FakeCostExplorer::SECRET, $account->fields['secret_access_key']];
        foreach ($secrets as $secret) {
            $this->assertStringNotContainsString($secret, $dump);
        }
    }

    /** Les deux colonnes chiffrées suivent la commande de changement de clé de GLPI. */
    public function testKeyColumnsFollowTheGlpiKeyChange(): void
    {
        $fields = (new GLPIKey())->getFields();
        foreach (AwsAccount::SECRETS as $column) {
            $this->assertContains(AwsTables::ACCOUNTS . '.' . $column, $fields);
        }
    }

    public function testInvalidInputIsRefusedAndEmptyKeyKeepsTheSavedOne(): void
    {
        $base = [
            'name'              => self::NAME,
            'entities_id'       => 0,
            'access_key_id'     => FakeCostExplorer::ACCESS_KEY,
            'secret_access_key' => FakeCostExplorer::SECRET,
        ];
        $this->assertFalse((new AwsAccount())->add(['access_key_id' => 'AKIA-bad key'] + $base));
        $this->assertFalse((new AwsAccount())->add(['secret_access_key' => ''] + $base));
        $this->assertFalse((new AwsAccount())->add(['secret_access_key' => 'short'] + $base));

        $account = $this->account();
        $this->assertTrue($account->update([
            'id'                => $account->getID(),
            'secret_access_key' => '',
            'is_scheduled'      => '1',
        ]));
        $account->getFromDB($account->getID());
        $this->assertSame(
            FakeCostExplorer::SECRET,
            (new GLPIKey())->decrypt($account->fields['secret_access_key'])
        );
        $this->assertSame(1, (int) $account->fields['is_scheduled']);
    }

    public function testReadImportsFinalDaysOnceThenAsksOnlyForNewDays(): void
    {
        global $DB;

        $account = $this->account();
        $fake = new FakeCostExplorer();
        $result = $account->readCosts($fake, self::TODAY);
        $this->assertTrue($result['ok']);
        $this->assertSame(60, $result['created']);
        $this->assertSame(14, $result['estimated']);
        $this->assertSame(5, $result['calls']);
        $this->assertSame(60, $this->lines());
        $import = $DB->request([
            'FROM'  => CostTables::IMPORTS,
            'WHERE' => ['id' => $account->fields['plugin_finops_costimports_id']],
        ])->current();
        $this->assertSame('aws-ce', $import['source']);
        $this->assertSame(self::NAME, $import['filename']);
        $account->getFromDB($account->getID());
        $this->assertSame('2026-10-01', $account->fields['read_until']);
        $this->assertSame(5, (int) $account->fields['last_calls']);

        // Seconde lecture : seulement les 14 jours d'octobre, encore estimés (deux pages).
        $again = new FakeCostExplorer();
        $second = $account->readCosts($again, self::TODAY);
        $this->assertSame(0, $second['created']);
        $this->assertSame(2, $second['calls']);
        $this->assertSame('2026-10-01', $again->requests[0]['TimePeriod']['Start']);

        // Rien de nouveau à demander : aucun appel.
        $none = new FakeCostExplorer();
        $third = $account->readCosts($none, '2026-10-01');
        $this->assertTrue($third['ok']);
        $this->assertSame(0, $third['calls']);
        $this->assertSame([], $none->requests);

        // Lecture en échec : rien d'écrit, la dernière réussite est gardée.
        $success = $account->fields['last_success'];
        $broken = new FakeCostExplorer();
        $broken->forced = FakeCostExplorer::error(500, 'InternalFailure');
        $failed = $account->readCosts($broken, self::TODAY);
        $this->assertFalse($failed['ok']);
        $this->assertNotSame('', $failed['message']);
        $this->assertSame(60, $this->lines());
        $account->getFromDB($account->getID());
        $this->assertSame(AwsAccount::STATUS_ERROR, $account->fields['last_status']);
        $this->assertSame($success, $account->fields['last_success']);
        $this->assertSame('2026-10-01', $account->fields['read_until']);

        // Nouvelle période : la lecture suivante repart du début.
        $this->assertTrue($account->update(['id' => $account->getID(), 'months' => 3]));
        $account->getFromDB($account->getID());
        $this->assertNull($account->fields['read_until']);
        $this->assertSame(['2026-08-01', self::TODAY], $account->period(self::TODAY));
    }

    public function testMonthAlreadyImportedFromACurFileIsLeftOut(): void
    {
        $cur = (new CostImporter())->import(['rows' => [[
            'usage_date'  => '2026-09-03',
            'usage_month' => '2026-09',
            'provider'    => 'aws',
            'account'     => FakeCostExplorer::ACCOUNT_A,
            'service'     => 'Amazon Elastic Compute Cloud',
            'resource'    => 'i-0fictive000000001',
            'cost'        => '12.000000',
            'currency'    => 'USD',
            'tags'        => '',
            'source_key'  => hash('sha256', 'finops-test-aws-cur'),
        ]], 'rejected' => 0], 0, self::CUR_FILE, 'aws-cur');
        $this->assertSame(1, $cur['created']);

        $result = $this->account(1)->readCosts(new FakeCostExplorer(), '2026-10-15');
        $this->assertTrue($result['ok']);
        $this->assertSame(0, $result['created']);
        $this->assertSame(0, $result['skipped']);

        $result = $this->account()->readCosts(new FakeCostExplorer(), self::TODAY);
        $this->assertSame(60, $result['skipped']);
        $this->assertSame(0, $result['created']);
        $this->assertSame(1, $this->lines());
    }

    public function testConnectionTestMakesOneCallAndExplainsTheFailure(): void
    {
        $account = $this->account();
        $fake = new FakeCostExplorer();
        $this->assertSame(['ok' => true, 'message' => ''], $account->testConnection($fake, self::TODAY));
        $this->assertCount(1, $fake->requests);
        $this->assertSame(['Start' => '2026-10-14', 'End' => self::TODAY], $fake->requests[0]['TimePeriod']);

        $denied = new FakeCostExplorer();
        $denied->forced = FakeCostExplorer::error(403, 'AccessDeniedException');
        $result = $account->testConnection($denied, self::TODAY);
        $this->assertFalse($result['ok']);
        $this->assertSame(AwsAccount::failureLabel('denied'), $result['message']);
    }

    public function testScheduledTaskIsRegisteredDisabled(): void
    {
        $task = new CronTask();
        $this->assertTrue($task->getFromDBbyName(AwsAccount::class, AwsAccount::CRON_NAME));
        $this->assertSame(CronTask::STATE_DISABLE, (int) $task->fields['state']);
        $this->assertArrayHasKey('description', AwsAccount::cronInfo(AwsAccount::CRON_NAME));
        $this->assertSame([], AwsAccount::cronInfo('finops-unknown-task'));
    }

    public function testScheduledTaskSkipsAccountsAlreadyReadUpToThisMonth(): void
    {
        global $DB;

        // Compte coché mais déjà lu jusqu'au mois en cours : aucun appel payant (ni réseau).
        $account = $this->account();
        $DB->update(AwsTables::ACCOUNTS, [
            'is_scheduled' => 1,
            'read_until'   => gmdate('Y-m-01'),
        ], ['id' => $account->getID()]);
        $task = new CronTask();
        $this->assertTrue($task->getFromDBbyName(AwsAccount::class, AwsAccount::CRON_NAME));
        $this->assertSame(0, AwsAccount::cronAwscostexplorer($task));
        $this->assertTrue($account->getFromDB($account->getID()));
        $this->assertSame('', (string) $account->fields['last_read']);
        $this->assertSame(0, $this->lines());
    }

    public function testSettingsBoundsAndReadSummaryNumbers(): void
    {
        $limits = AwsAccount::limits();
        $this->assertSame(AwsAccount::DEFAULT_CALLS, $limits['default_calls']);
        $this->assertLessThan($limits['max_calls'], $limits['min_calls']);
        $this->assertLessThan($limits['max_months'], $limits['min_months']);
        $this->assertNotSame('', AwsAccount::getTypeName(2));
        $this->assertNotSame('', AwsAccount::getIcon());

        $result = ['created' => 7, 'known' => 8, 'skipped' => 0, 'estimated' => 0, 'calls' => 1];
        $plain = AwsAccount::readSummary($result);
        $full = AwsAccount::readSummary(['skipped' => 31, 'estimated' => 42, 'calls' => 2] + $result);
        foreach (['7', '8'] as $number) {
            $this->assertStringContainsString($number, $plain);
        }
        foreach (['31', '42'] as $number) {
            $this->assertStringNotContainsString($number, $plain);
            $this->assertStringContainsString($number, $full);
        }
    }

    public function testListingShowsAFailureWithoutItsTechnicalDetail(): void
    {
        global $DB;

        $account = $this->account();
        $DB->update(AwsTables::ACCOUNTS, [
            'last_status'  => AwsAccount::STATUS_ERROR,
            'last_message' => 'auth: finops-detail-7f3a',
        ], ['id' => $account->getID()]);
        $listed = array_values(array_filter(
            AwsAccount::listing(),
            static fn (array $row): bool => $row['id'] === $account->getID()
        ));
        $this->assertCount(1, $listed);
        $this->assertTrue($listed[0]['keys_set']);
        $this->assertNotSame('', $listed[0]['failure']);
        $this->assertStringNotContainsString('finops-detail-7f3a', $listed[0]['failure']);
    }
}
