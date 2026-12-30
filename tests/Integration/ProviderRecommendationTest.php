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
use GlpiPlugin\Finops\AwsAccount;
use GlpiPlugin\Finops\AzureSubscription;
use GlpiPlugin\Finops\DashboardCards;
use GlpiPlugin\Finops\Install\AwsTables;
use GlpiPlugin\Finops\Install\AzureTables;
use GlpiPlugin\Finops\Install\CostTables;
use GlpiPlugin\Finops\Install\RecommendationTables;
use GlpiPlugin\Finops\ProviderRecommendation;
use GlpiPlugin\Finops\RecommendationMath;
use GlpiPlugin\Finops\Resource;
use GlpiPlugin\Finops\Tests\Fake\FakeAzureAdvisor;
use GlpiPlugin\Finops\Tests\Fake\FakeAzureCostManagement;
use GlpiPlugin\Finops\Tests\Fake\FakeCostOptimizationHub;
use PHPUnit\Framework\TestCase;
use Ticket;

/**
 * Recommandations d'économies des fournisseurs (issue #132), lues contre les faux serveurs bâtis sur
 * la documentation officielle (tests/Fake/FakeCostOptimizationHub.php et FakeAzureAdvisor.php) :
 * https://docs.aws.amazon.com/aws-cost-management/latest/APIReference/API_CostOptimizationHub_ListRecommendations.html
 * https://learn.microsoft.com/en-us/rest/api/advisor/recommendations/list
 * Seules les données créées par le test sont lues et supprimées.
 */
final class ProviderRecommendationTest extends TestCase
{
    private const NAME = 'finops-test-reco';
    private const COMPUTER = 'finops-test-reco-pc';
    private const AWS_ACCOUNT = FakeCostOptimizationHub::ACCOUNT . '-reco';
    private const AZURE_ACCOUNT = FakeAzureAdvisor::SUBSCRIPTION . '-reco';

    /** @var list<int> */
    private array $tickets = [];

    protected function tearDown(): void
    {
        global $DB;

        $sources = [
            AwsTables::ACCOUNTS        => ProviderRecommendation::SOURCE_AWS,
            AzureTables::SUBSCRIPTIONS => ProviderRecommendation::SOURCE_AZURE,
        ];
        foreach ($sources as $table => $source) {
            foreach ($DB->request(['FROM' => $table, 'WHERE' => ['name' => self::NAME]]) as $row) {
                $DB->delete(
                    RecommendationTables::RECOMMENDATIONS,
                    ['source' => $source, 'source_id' => (int) $row['id']]
                );
            }
            $DB->delete($table, ['name' => self::NAME]);
        }
        $DB->delete(CostTables::RESOURCES, ['account' => [self::AWS_ACCOUNT, self::AZURE_ACCOUNT]]);
        foreach ($DB->request(['FROM' => 'glpi_computers', 'WHERE' => ['name' => self::COMPUTER]]) as $row) {
            (new Computer())->delete(['id' => (int) $row['id']], true);
        }
        foreach ($this->tickets as $id) {
            (new Ticket())->delete(['id' => $id], true);
        }
        $_SESSION['MESSAGE_AFTER_REDIRECT'] = [];
    }

    private function aws(string $key = FakeCostOptimizationHub::ACCESS_KEY): AwsAccount
    {
        $account = new AwsAccount();
        $id = (int) $account->add([
            'name'                 => self::NAME,
            'entities_id'          => 0,
            'access_key_id'        => $key,
            'secret_access_key'    => FakeCostOptimizationHub::SECRET,
            'read_recommendations' => 1,
        ]);
        $this->assertGreaterThan(0, $id);
        $this->assertTrue($account->getFromDB($id));

        return $account;
    }

    private function azure(): AzureSubscription
    {
        $subscription = new AzureSubscription();
        $id = (int) $subscription->add([
            'name'                 => self::NAME,
            'entities_id'          => 0,
            'tenant_id'            => FakeAzureCostManagement::TENANT,
            'client_id'            => FakeAzureCostManagement::CLIENT_ID,
            'client_secret'        => FakeAzureCostManagement::SECRET,
            'subscription_id'      => FakeAzureAdvisor::SUBSCRIPTION,
            'read_recommendations' => 1,
        ]);
        $this->assertGreaterThan(0, $id);
        $this->assertTrue($subscription->getFromDB($id));

        return $subscription;
    }

    /** Ressource FinOps de test, rattachée à un ordinateur de test. */
    private function resource(string $provider, string $resource, string $account): int
    {
        global $DB;

        $computer = (int) (new Computer())->add(['name' => self::COMPUTER, 'entities_id' => 0]);
        $this->assertGreaterThan(0, $computer);
        $DB->insert(CostTables::RESOURCES, [
            'entities_id' => 0, 'provider' => $provider, 'resource' => $resource, 'account' => $account,
            'service' => 'test', 'itemtype' => Computer::class, 'items_id' => $computer,
            'first_seen' => '2026-12-01', 'last_seen' => '2026-12-20',
        ]);

        return (int) $DB->insertId();
    }

    /**
     * Recommandations de la source de test, par identifiant du fournisseur.
     *
     * @return array<string, array<string, mixed>>
     */
    private function rows(string $source, int $sourceId): array
    {
        $rows = [];
        foreach (ProviderRecommendation::listing() as $row) {
            $item = new ProviderRecommendation();
            $item->getFromDB($row['id']);
            if ($row['source'] === $source && (int) $item->fields['source_id'] === $sourceId) {
                $rows[(string) $item->fields['external_id']] = $row;
            }
        }

        return $rows;
    }

    public function testAwsReadLinksResourcesAndFollowsTheDecisions(): void
    {
        global $DB;

        $account = $this->aws();
        $resource = $this->resource('aws', FakeCostOptimizationHub::VOLUME_ARN, self::AWS_ACCOUNT);
        $fake = new FakeCostOptimizationHub();
        $result = ProviderRecommendation::readAws($account, $fake);
        $this->assertTrue($result['ok']);
        $this->assertSame(3, $result['created']);
        $this->assertSame(2, $result['calls']);

        $rows = $this->rows(ProviderRecommendation::SOURCE_AWS, $account->getID());
        $this->assertCount(3, $rows);
        // Rattachée par l'ARN, à la ressource FinOps et à son actif.
        $volume = $rows['fake-reco-ebs-delete'];
        $this->assertStringContainsString('id=' . $resource, $volume['resource_url']);
        $this->assertNotNull($volume['asset']);
        $this->assertSame(self::COMPUTER, $volume['asset']['name']);
        $this->assertSame(RecommendationMath::STATUS_REVIEW, $volume['state']);
        $this->assertSame('', $rows['fake-reco-savings-plan']['resource_url']);

        $status = $DB->request(['FROM' => AwsTables::ACCOUNTS, 'WHERE' => ['id' => $account->getID()]])->current();
        $this->assertSame(ProviderRecommendation::READ_OK, $status['reco_status']);
        $this->assertSame(3, (int) $status['reco_count']);

        // Écarter exige un motif ; retenir non.
        $ec2 = $rows['fake-reco-ec2-rightsize']['id'];
        $this->assertNotSame('', ProviderRecommendation::setStatus($ec2, RecommendationMath::STATUS_DISMISSED, ' '));
        $this->assertNotSame('', ProviderRecommendation::setStatus($ec2, 'applied', ''));
        $this->assertSame('', ProviderRecommendation::setStatus($ec2, RecommendationMath::STATUS_ACCEPTED, ''));
        $sp = $rows['fake-reco-savings-plan']['id'];
        $dismissed = ProviderRecommendation::setStatus($sp, RecommendationMath::STATUS_DISMISSED, 'Commitment refused');
        $this->assertSame('', $dismissed);

        // Le volume et l'instance ne sont plus proposés : l'instance retenue est réalisée.
        $fake->items = [FakeCostOptimizationHub::defaultItems()[2]];
        $again = ProviderRecommendation::readAws($account, $fake);
        $this->assertSame(0, $again['created']);
        $this->assertSame(1, $again['updated']);
        $this->assertSame(2, $again['closed']);
        $rows = $this->rows(ProviderRecommendation::SOURCE_AWS, $account->getID());
        $this->assertSame(RecommendationMath::STATE_ACHIEVED, $rows['fake-reco-ec2-rightsize']['state']);
        $this->assertSame(RecommendationMath::STATE_GONE, $rows['fake-reco-ebs-delete']['state']);
        $this->assertSame(RecommendationMath::STATUS_DISMISSED, $rows['fake-reco-savings-plan']['state']);
        $this->assertSame('Commitment refused', $rows['fake-reco-savings-plan']['reason']);
        // Le suivi survit à une nouvelle lecture.
        $this->assertSame(RecommendationMath::STATUS_DISMISSED, $rows['fake-reco-savings-plan']['status']);

        $summary = ProviderRecommendation::summary();
        $this->assertGreaterThanOrEqual(41.5, $summary['achieved']['USD'] ?? 0);
        $card = DashboardCards::providerSavings();
        $this->assertCount(2, $card['data']);
    }

    public function testFailedReadKeepsTheRecommendationsAndRecordsTheReason(): void
    {
        global $DB;

        $account = $this->aws();
        $this->assertTrue(ProviderRecommendation::readAws($account, new FakeCostOptimizationHub())['ok']);
        $fake = new FakeCostOptimizationHub();
        $fake->forced = FakeCostOptimizationHub::error(400, 'AccessDeniedException');
        $failed = ProviderRecommendation::readAws($account, $fake);
        $this->assertFalse($failed['ok']);
        $this->assertNotSame('', $failed['message']);
        $status = $DB->request(['FROM' => AwsTables::ACCOUNTS, 'WHERE' => ['id' => $account->getID()]])->current();
        $this->assertSame(ProviderRecommendation::READ_ERROR, $status['reco_status']);
        $this->assertSame('coh_denied', $status['reco_message']);
        $this->assertCount(3, $this->rows(ProviderRecommendation::SOURCE_AWS, $account->getID()));
        $listed = array_values(array_filter(
            ProviderRecommendation::sources(),
            static fn (array $s): bool => $s['source'] === ProviderRecommendation::SOURCE_AWS
                && $s['id'] === $account->getID()
        ));
        $this->assertCount(1, $listed);
        $this->assertNotSame('', $listed[0]['failure']);
        // Aucun secret dans la liste des sources.
        $this->assertStringNotContainsString(FakeCostOptimizationHub::SECRET, (string) json_encode($listed));
    }

    public function testAzureReadMatchesResourcesWhateverTheCase(): void
    {
        $subscription = $this->azure();
        $this->resource('azure', strtolower(FakeAzureAdvisor::VM), self::AZURE_ACCOUNT);
        $result = ProviderRecommendation::readAzure($subscription, new FakeAzureAdvisor());
        $this->assertTrue($result['ok']);
        $this->assertSame(2, $result['created']);
        $this->assertSame(3, $result['calls']);
        $rows = array_values($this->rows(ProviderRecommendation::SOURCE_AZURE, $subscription->getID()));
        usort($rows, static fn (array $a, array $b): int => strcmp($b['monthly_savings'], $a['monthly_savings']));
        $this->assertSame('62.4000', $rows[0]['monthly_savings']);
        $this->assertNotSame('', $rows[0]['resource_url']);
        $this->assertSame(self::COMPUTER, $rows[0]['asset']['name']);
        $this->assertSame('', $rows[1]['resource_url']);
    }

    public function testProposedTicketIsCreatedOnceAndOnlyOnRequest(): void
    {
        $account = $this->aws();
        ProviderRecommendation::readAws($account, new FakeCostOptimizationHub());
        $rows = $this->rows(ProviderRecommendation::SOURCE_AWS, $account->getID());
        $this->assertNull($rows['fake-reco-ec2-rightsize']['ticket']);
        $id = $rows['fake-reco-ec2-rightsize']['id'];
        $first = ProviderRecommendation::proposeTicket($id);
        $this->assertTrue($first['created']);
        $this->tickets[] = $first['id'];
        $ticket = new Ticket();
        $this->assertTrue($ticket->getFromDB($first['id']));
        $this->assertStringContainsString(FakeCostOptimizationHub::INSTANCE, (string) $ticket->fields['name']);
        $second = ProviderRecommendation::proposeTicket($id);
        $this->assertFalse($second['created']);
        $this->assertSame($first['id'], $second['id']);
        $rows = $this->rows(ProviderRecommendation::SOURCE_AWS, $account->getID());
        $this->assertSame($first['id'], $rows['fake-reco-ec2-rightsize']['ticket']['id']);
    }

    public function testSettingsAndScheduledTask(): void
    {
        $account = $this->aws();
        $this->assertSame(1, (int) $account->fields['read_recommendations']);
        $this->assertTrue($account->update(['id' => $account->getID(), 'read_recommendations' => '0']));
        $account->getFromDB($account->getID());
        $this->assertSame(0, (int) $account->fields['read_recommendations']);
        $task = new CronTask();
        $this->assertTrue($task->getFromDBbyName(ProviderRecommendation::class, ProviderRecommendation::CRON_NAME));
        $this->assertNotSame([], ProviderRecommendation::cronInfo(ProviderRecommendation::CRON_NAME));
        // Seul le suivi peut changer par l'interface : les données du fournisseur restent.
        ProviderRecommendation::readAws($account, new FakeCostOptimizationHub());
        $row = array_values($this->rows(ProviderRecommendation::SOURCE_AWS, $account->getID()))[0];
        $item = new ProviderRecommendation();
        $this->assertTrue($item->update(['id' => $row['id'], 'resource' => 'changed', 'entities_id' => 99]));
        $item->getFromDB($row['id']);
        $this->assertSame($row['resource'], $item->fields['resource']);
        $this->assertSame(0, (int) $item->fields['entities_id']);
    }

    public function testLinkedItemsFollowTheirReadRight(): void
    {
        global $DB;

        $this->resource('aws', FakeCostOptimizationHub::VOLUME_ARN, self::AWS_ACCOUNT);
        $account = $this->aws();
        ProviderRecommendation::readAws($account, new FakeCostOptimizationHub());
        $key = 'fake-reco-ebs-delete';
        $id = $this->rows(ProviderRecommendation::SOURCE_AWS, $account->getID())[$key]['id'];
        $this->tickets[] = $ticket = ProviderRecommendation::proposeTicket($id)['id'];
        $resource = $DB->request([
            'FROM'  => CostTables::RESOURCES,
            'WHERE' => ['account' => self::AWS_ACCOUNT],
        ])->current();
        $this->assertIsArray($resource);

        $shown = $this->rows(ProviderRecommendation::SOURCE_AWS, $account->getID())[$key];
        $this->assertSame(self::COMPUTER, $shown['asset']['name']);
        $this->assertNotSame('', $shown['asset']['url']);
        $this->assertSame(Ticket::getFormURLWithID($ticket), $shown['ticket']['url']);
        $this->assertSame(self::COMPUTER, Resource::presentOne($resource)['asset']['name']);

        $profile = $_SESSION['glpiactiveprofile'];
        $_SESSION['glpiactiveprofile'] = ['computer' => 0, 'ticket' => 0] + $profile;
        try {
            $hidden = $this->rows(ProviderRecommendation::SOURCE_AWS, $account->getID())[$key];
            $linked = Resource::presentOne($resource)['asset'];
        } finally {
            $_SESSION['glpiactiveprofile'] = $profile;
        }
        $name = '#' . (int) $resource['items_id'];
        $this->assertSame([$name, ''], [$hidden['asset']['name'], $hidden['asset']['url']]);
        $this->assertSame([$name, ''], [$linked['name'], $linked['url']]);
        $this->assertSame(['id' => $ticket, 'name' => '#' . $ticket, 'url' => ''], $hidden['ticket']);
    }
}
