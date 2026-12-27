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
use GlpiPlugin\Finops\AzureSubscription;
use GlpiPlugin\Finops\CostImport;
use GlpiPlugin\Finops\Import\CostImporter;
use GlpiPlugin\Finops\Install\AzureTables;
use GlpiPlugin\Finops\Install\CostTables;
use GlpiPlugin\Finops\Tests\Fake\FakeAzureCostManagement as Fake;
use PHPUnit\Framework\TestCase;

final class AzureSubscriptionTest extends TestCase
{
    private const NAME = 'finops-test-azure';
    private const FILE = 'finops-test-azure-export.csv';
    /** Octobre terminé depuis plus de 5 jours : septembre et octobre lisibles. */
    private const TODAY = '2026-11-10';

    protected function tearDown(): void
    {
        global $DB;

        foreach ([self::NAME, self::FILE] as $filename) {
            foreach ($DB->request(['FROM' => CostTables::IMPORTS, 'WHERE' => ['filename' => $filename]]) as $row) {
                (new CostImport())->delete(['id' => (int) $row['id']], true);
            }
        }
        $DB->delete(CostTables::RESOURCES, ['account' => Fake::SUBSCRIPTION]);
        $DB->delete(AzureTables::SUBSCRIPTIONS, ['name' => self::NAME]);
        $_SESSION['MESSAGE_AFTER_REDIRECT'] = [];
    }

    /**
     * @return array<string, mixed>
     */
    private static function input(): array
    {
        return [
            'name'            => self::NAME,
            'entities_id'     => 0,
            'tenant_id'       => Fake::TENANT,
            'client_id'       => Fake::CLIENT_ID,
            'client_secret'   => Fake::SECRET,
            'subscription_id' => Fake::SUBSCRIPTION,
        ];
    }

    private function subscription(int $months = 2): AzureSubscription
    {
        $subscription = new AzureSubscription();
        $id = (int) $subscription->add(['months' => $months, 'max_calls' => 999] + self::input());
        $this->assertGreaterThan(0, $id);
        $this->assertTrue($subscription->getFromDB($id));

        return $subscription;
    }

    private function lines(): int
    {
        global $DB;

        return count($DB->request(['FROM' => CostTables::LINES, 'WHERE' => ['account' => Fake::SUBSCRIPTION]]));
    }

    /**
     * @return array<string, mixed>
     */
    private function read(
        AzureSubscription $subscription,
        Fake $fake,
        string $today = self::TODAY,
        int $wait = 600
    ): array {
        return $subscription->readCosts($fake, $today, static function (int $seconds): void {
        }, $wait);
    }

    public function testSecretIsEncryptedAndNeverListed(): void
    {
        $subscription = $this->subscription();
        $this->assertNotSame(Fake::SECRET, $subscription->fields['client_secret']);
        $this->assertSame(Fake::SECRET, (new GLPIKey())->decrypt($subscription->fields['client_secret']));
        $this->assertSame(AzureSubscription::MAX_CALLS, (int) $subscription->fields['max_calls']);
        $this->assertSame(0, (int) $subscription->fields['is_scheduled']);
        $this->assertSame('ActualCost', $subscription->fields['metric']);
        $listed = array_values(array_filter(
            AzureSubscription::listing(),
            static fn (array $row): bool => $row['id'] === $subscription->getID()
        ));
        $this->assertCount(1, $listed);
        $this->assertTrue($listed[0]['keys_set']);
        $dump = (string) json_encode($listed);
        $this->assertStringNotContainsString(Fake::SECRET, $dump);
        $this->assertStringNotContainsString((string) $subscription->fields['client_secret'], $dump);
        $this->assertContains(AzureTables::SUBSCRIPTIONS . '.client_secret', (new GLPIKey())->getFields());
    }

    public function testInvalidInputIsRefusedAndEmptySecretKeepsTheSavedOne(): void
    {
        $this->assertFalse((new AzureSubscription())->add(['subscription_id' => 'not-a-guid'] + self::input()));
        $this->assertFalse((new AzureSubscription())->add(['client_id' => ''] + self::input()));
        $this->assertFalse((new AzureSubscription())->add(['tenant_id' => 'bad tenant'] + self::input()));
        $this->assertFalse((new AzureSubscription())->add(['client_secret' => ''] + self::input()));
        $this->assertFalse((new AzureSubscription())->add(['client_secret' => 'short'] + self::input()));

        $subscription = $this->subscription();
        $this->assertTrue($subscription->update([
            'id'            => $subscription->getID(),
            'client_secret' => '',
            'is_scheduled'  => '1',
            'metric'        => 'AmortizedCost',
        ]));
        $subscription->getFromDB($subscription->getID());
        $this->assertSame(Fake::SECRET, (new GLPIKey())->decrypt($subscription->fields['client_secret']));
        $this->assertSame(1, (int) $subscription->fields['is_scheduled']);
        $this->assertSame('AmortizedCost', $subscription->fields['metric']);
    }

    public function testReadImportsFinishedMonthsOnceThenAsksNothing(): void
    {
        global $DB;

        $this->assertSame(['2026-09', '2026-10'], $this->subscription()->months(self::TODAY));
        // Septembre est lisible à partir du 6 octobre (terminé depuis 5 jours pleins).
        $this->assertSame('2026-08', AzureSubscription::lastSettledMonth('2026-10-05'));
        $this->assertSame('2026-09', AzureSubscription::lastSettledMonth('2026-10-06'));
        $this->assertSame('2026-09', AzureSubscription::lastSettledMonth('2026-10-31'));

        $subscription = $this->subscription();
        $result = $this->read($subscription, new Fake());
        $this->assertTrue($result['ok']);
        $this->assertSame(2, $result['months']);
        $this->assertSame(122, $result['created']);
        $this->assertSame(11, $result['calls']);
        $this->assertSame(122, $this->lines());
        $import = $DB->request([
            'FROM'  => CostTables::IMPORTS,
            'WHERE' => ['id' => $subscription->fields['plugin_finops_costimports_id']],
        ])->current();
        $this->assertSame('azure-api', $import['source']);
        $subscription->getFromDB($subscription->getID());
        $this->assertSame('2026-11-01', $subscription->fields['read_until']);
        $this->assertSame(AzureSubscription::STATUS_OK, $subscription->fields['last_status']);

        // Rien de nouveau avant la fin de novembre : aucun appel.
        $none = new Fake();
        $second = $this->read($subscription, $none, '2026-12-05');
        $this->assertTrue($second['ok']);
        $this->assertSame(0, $second['calls']);
        $this->assertSame([], $none->requests);

        // Lecture en échec : rien d'écrit, la dernière réussite est gardée.
        $success = $subscription->fields['last_success'];
        $broken = new Fake();
        $broken->forced = Fake::error(503, 'ServiceUnavailable');
        $failed = $this->read($subscription, $broken, '2026-12-10');
        $this->assertFalse($failed['ok']);
        $this->assertSame(AzureSubscription::failureLabel('server'), $failed['message']);
        $this->assertSame(122, $this->lines());
        $subscription->getFromDB($subscription->getID());
        $this->assertSame(AzureSubscription::STATUS_ERROR, $subscription->fields['last_status']);
        $this->assertSame($success, $subscription->fields['last_success']);
        $this->assertSame('2026-11-01', $subscription->fields['read_until']);

        // Nouvelle période : la lecture suivante repart du début, sans doublon.
        $this->assertTrue($subscription->update(['id' => $subscription->getID(), 'months' => 3]));
        $subscription->getFromDB($subscription->getID());
        $this->assertNull($subscription->fields['read_until']);
        $again = $this->read($subscription, new Fake());
        // Août, sans coût (NoDataFound), n'ajoute rien.
        $this->assertSame(0, $again['created']);
        $this->assertSame(122, $again['known']);
    }

    public function testReportBeingPreparedIsResumedLater(): void
    {
        $subscription = $this->subscription(1);
        $fake = new Fake();
        $first = $this->read($subscription, $fake, self::TODAY, 10);
        $this->assertTrue($first['ok']);
        $this->assertTrue($first['pending']);
        $this->assertSame(0, $first['created']);
        $subscription->getFromDB($subscription->getID());
        $this->assertSame(AzureSubscription::STATUS_PENDING, $subscription->fields['last_status']);
        $this->assertSame('2026-10', $subscription->fields['pending_month']);
        $location = (string) $subscription->fields['pending_location'];
        $this->assertStringStartsWith('https://management.azure.com/', $location);

        // Avant l'heure indiquée par Azure : aucun appel.
        $calls = count($fake->requests);
        $waiting = $this->read($subscription, $fake, self::TODAY, 10);
        $this->assertTrue($waiting['pending']);
        $this->assertSame(0, $waiting['calls']);
        $this->assertCount($calls, $fake->requests);

        // Après l'attente : suivi de l'adresse gardée, rapport prêt, sans nouvelle demande.
        global $DB;
        $DB->update(
            AzureTables::SUBSCRIPTIONS,
            ['pending_after' => '2026-01-01 00:00:00'],
            ['id' => $subscription->getID()]
        );
        $subscription->getFromDB($subscription->getID());
        $fake->pollsBeforeReady = 0;
        $done = $this->read($subscription, $fake, self::TODAY, 10);
        $this->assertFalse($done['pending']);
        $this->assertSame(62, $done['created']);
        $posts = array_filter($fake->requests, static fn (array $r): bool => $r['method'] === 'POST'
            && str_contains($r['url'], 'generateCostDetailsReport'));
        $this->assertCount(1, $posts);
        $subscription->getFromDB($subscription->getID());
        $this->assertSame('', $subscription->fields['pending_month']);
    }

    public function testMonthAlreadyImportedFromAFileIsLeftOut(): void
    {
        $file = (new CostImporter())->import(['rows' => [[
            'usage_date'  => '2026-10-03',
            'usage_month' => '2026-10',
            'provider'    => 'azure',
            'account'     => Fake::SUBSCRIPTION,
            'service'     => 'Virtual Machines',
            'resource'    => 'vm-finops',
            'cost'        => '12.500000',
            'currency'    => 'EUR',
            'tags'        => '',
            'source_key'  => hash('sha256', 'finops-test-azure-export'),
        ]], 'rejected' => 0], 0, self::FILE, 'azure-cost');
        $this->assertSame(1, $file['created']);

        $result = $this->read($this->subscription(), new Fake());
        $this->assertTrue($result['ok']);
        $this->assertSame(62, $result['skipped']);
        $this->assertSame(60, $result['created']);
        $this->assertSame(61, $this->lines());
    }

    public function testConnectionTestExplainsTheFailure(): void
    {
        $subscription = $this->subscription();
        $fake = new Fake();
        $this->assertSame(['ok' => true, 'message' => ''], $subscription->testConnection($fake, self::TODAY));
        $this->assertCount(2, $fake->requests);
        $body = json_decode($fake->requests[1]['body'], true);
        $this->assertSame(['start' => '2026-11-09', 'end' => '2026-11-09'], $body['timePeriod']);

        $this->assertTrue($subscription->update([
            'id'            => $subscription->getID(),
            'client_secret' => 'wrong~Secret-0000000001',
        ]));
        $subscription->getFromDB($subscription->getID());
        $result = $subscription->testConnection(new Fake(), self::TODAY);
        $this->assertFalse($result['ok']);
        $this->assertSame(AzureSubscription::failureLabel('auth'), $result['message']);
    }

    public function testScheduledTaskIsRegisteredDisabledAndSkipsUpToDateSubscriptions(): void
    {
        global $DB;

        $task = new CronTask();
        $this->assertTrue($task->getFromDBbyName(AzureSubscription::class, AzureSubscription::CRON_NAME));
        $this->assertSame(CronTask::STATE_DISABLE, (int) $task->fields['state']);
        $this->assertArrayHasKey('description', AzureSubscription::cronInfo(AzureSubscription::CRON_NAME));
        $this->assertSame([], AzureSubscription::cronInfo('finops-unknown-task'));

        // Abonnement coché mais déjà lu jusqu'au mois en cours : aucun appel (ni réseau).
        $subscription = $this->subscription();
        $DB->update(AzureTables::SUBSCRIPTIONS, [
            'is_scheduled' => 1,
            'read_until'   => gmdate('Y-m-01'),
        ], ['id' => $subscription->getID()]);
        $this->assertSame(0, AzureSubscription::cronAzurecostdetails($task));
        $this->assertTrue($subscription->getFromDB($subscription->getID()));
        $this->assertSame('', (string) $subscription->fields['last_read']);
    }

    public function testReadSummaryAndListingWithoutTechnicalDetail(): void
    {
        global $DB;

        $result = ['created' => 7, 'known' => 8, 'skipped' => 0, 'months' => 1, 'remaining' => 0, 'pending' => false,
            'pending_after' => '', 'stopped' => false, 'calls' => 6];
        $plain = AzureSubscription::readSummary($result);
        $full = AzureSubscription::readSummary(['skipped' => 31, 'remaining' => 42, 'stopped' => true] + $result);
        foreach (['7', '8', '6'] as $number) {
            $this->assertStringContainsString($number, $plain);
        }
        foreach (['31', '42'] as $number) {
            $this->assertStringNotContainsString($number, $plain);
            $this->assertStringContainsString($number, $full);
        }

        $subscription = $this->subscription();
        $DB->update(AzureTables::SUBSCRIPTIONS, [
            'last_status'  => AzureSubscription::STATUS_ERROR,
            'last_message' => 'auth: finops-detail-7f3a',
        ], ['id' => $subscription->getID()]);
        $listed = array_values(array_filter(
            AzureSubscription::listing(),
            static fn (array $row): bool => $row['id'] === $subscription->getID()
        ));
        $this->assertNotSame('', $listed[0]['failure']);
        $this->assertStringNotContainsString('finops-detail-7f3a', $listed[0]['failure']);
    }
}
