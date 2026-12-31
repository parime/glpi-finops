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
use GlpiPlugin\Finops\Gcp\GcpException;
use GlpiPlugin\Finops\GcpAccount;
use GlpiPlugin\Finops\Install\CostTables;
use GlpiPlugin\Finops\Install\GcpTables;
use GlpiPlugin\Finops\Install\RecommendationTables;
use GlpiPlugin\Finops\ProviderRecommendation;
use GlpiPlugin\Finops\RecommendationMath;
use GlpiPlugin\Finops\Tests\Fake\FakeBigQuery;
use GlpiPlugin\Finops\Tests\Fake\FakeRecommender;
use PHPUnit\Framework\TestCase;

/**
 * Recommandations de VM de Google Cloud (issue #263) : réglages, lecture, lien avec les coûts et l'actif,
 * suivi, échecs. Fausse API bâtie sur la documentation ; données du test supprimées à la fin.
 */
final class GcpRecommendationTest extends TestCase
{
    private const NAME = 'finops-test-gcp-reco';
    /** L'export de facturation désigne la machine par son numéro. */
    private const BILLED = FakeRecommender::VM_PREFIX . '1234567890123456789';

    protected function tearDown(): void
    {
        global $DB;

        foreach ($DB->request(['FROM' => GcpTables::ACCOUNTS, 'WHERE' => ['name' => self::NAME]]) as $row) {
            $DB->delete(RecommendationTables::RECOMMENDATIONS, [
                'source' => ProviderRecommendation::SOURCE_GCP, 'source_id' => (int) $row['id'],
            ]);
        }
        $DB->delete(GcpTables::ACCOUNTS, ['name' => self::NAME]);
        $DB->delete(CostTables::RESOURCES, ['provider' => 'gcp', 'service' => self::NAME]);
        foreach ($DB->request(['FROM' => 'glpi_computers', 'WHERE' => ['name' => self::NAME]]) as $row) {
            (new Computer())->delete(['id' => (int) $row['id']], true);
        }
        $_SESSION['MESSAGE_AFTER_REDIRECT'] = [];
    }

    /**
     * @param array<string, mixed> $changes
     */
    private function account(array $changes = []): GcpAccount
    {
        $account = new GcpAccount();
        $id = (int) $account->add($changes + [
            'name' => self::NAME, 'entities_id' => 0, 'billing_table' => FakeBigQuery::DETAILED,
            'service_key' => FakeBigQuery::key(), 'read_recommendations' => 1,
            'reco_zones' => FakeRecommender::ZONE,
        ]);
        $this->assertGreaterThan(0, $id);
        $this->assertTrue($account->getFromDB($id));

        return $account;
    }

    /** Machine vue dans les coûts, rattachée à un ordinateur. */
    private function machine(string $resource, string $name, string $lastSeen): int
    {
        global $DB;

        $computer = (int) (new Computer())->add(['name' => self::NAME, 'entities_id' => 0]);
        $this->assertGreaterThan(0, $computer);
        $DB->insert(CostTables::RESOURCES, [
            'entities_id' => 0, 'provider' => 'gcp', 'resource' => $resource, 'account' => FakeRecommender::PROJECT,
            'service' => self::NAME, 'itemtype' => Computer::class, 'items_id' => $computer,
            'first_seen' => '2026-01-01', 'last_seen' => $lastSeen,
            'tags' => (string) json_encode(['gcp:resource_name' => $name]),
        ]);

        return (int) $DB->insertId();
    }

    /**
     * @return array<string, array<string, mixed>> Nom de la machine et action => ligne affichée.
     */
    private function rows(GcpAccount $account): array
    {
        $rows = [];
        foreach (ProviderRecommendation::listing('', 'gcp') as $row) {
            if ($row['source_id'] === $account->getID()) {
                $rows[basename((string) $row['resource']) . ' ' . $row['action']] = $row;
            }
        }

        return $rows;
    }

    /**
     * @return array<string, mixed>
     */
    private function saved(GcpAccount $account): array
    {
        global $DB;

        $row = $DB->request(['FROM' => GcpTables::ACCOUNTS, 'WHERE' => ['id' => $account->getID()]])->current();
        $this->assertIsArray($row);

        return $row;
    }

    public function testNothingIsReadByDefaultAndBadPlacesAreRefused(): void
    {
        $account = $this->account(['read_recommendations' => null, 'reco_zones' => null]);
        $this->assertSame(0, (int) $account->fields['read_recommendations']);
        $listed = array_column(ProviderRecommendation::sources(), 'name');
        $this->assertNotContains(self::NAME, $listed);

        $id = $account->getID();
        $zones = array_map(static fn (int $n): string => 'europe-west' . $n . '-b', range(1, 21));
        $refused = [
            ['reco_zones' => 'europe-west1'], ['reco_projects' => 'Mon Projet !'],
            ['reco_zones' => implode(',', $zones)],
        ];
        foreach ($refused as $bad) {
            $this->assertFalse($account->update(['id' => $id, 'service_key' => FakeBigQuery::key()] + $bad));
        }
        // Cocher la case et choisir les zones ne demande pas la clé ; ajouter un projet, si.
        $this->assertTrue($account->update(['id' => $id, 'read_recommendations' => '1', 'reco_zones' => 'us-east1-b']));
        $this->assertFalse($account->update(['id' => $id, 'reco_projects' => 'autre-projet']));
        $this->assertTrue($account->update([
            'id' => $id, 'reco_projects' => 'autre-projet', 'service_key' => FakeBigQuery::key(),
        ]));
        $source = array_column(ProviderRecommendation::sources(), null, 'name')[self::NAME];
        $this->assertSame(ProviderRecommendation::SOURCE_GCP, $source['source']);
        $this->assertStringNotContainsString('PRIVATE KEY', (string) json_encode([$source, GcpAccount::listing()]));
    }

    public function testReadLinksTheMachinesAndFollowsTheDecisions(): void
    {
        $account = $this->account();
        $resource = $this->machine(self::BILLED, 'vm-web', '2026-12-20');
        $api = new FakeRecommender();
        $before = ProviderRecommendation::summary()['identified']['USD'] ?? 0.0;
        $result = ProviderRecommendation::readGcp($account, $api);
        $this->assertTrue($result['ok'], $result['message']);
        $this->assertSame([3, 4], [$result['created'], $result['calls']]);

        $rows = $this->rows($account);
        $this->assertCount(3, $rows);
        $idle = $rows['vm-web STOP_VM'];
        $this->assertStringContainsString('id=' . $resource, $idle['resource_url']);
        $this->assertSame(self::NAME, $idle['asset']['name']);
        $this->assertNotSame('', $idle['action_label']);
        $this->assertNotSame('', $idle['effort_label']);
        $this->assertNotSame('ACTIVE', $idle['provider_status_label']);
        $this->assertSame('', $rows['vm-old STOP_VM']['resource_url']);
        // Arrêter ou réduire vm-web : une seule des deux économies (262,0915) est comptée.
        $after = ProviderRecommendation::summary()['identified']['USD'] ?? 0.0;
        $this->assertEqualsWithDelta(2 * 262.0915, $after - $before, 0.001);

        $accepted = RecommendationMath::STATUS_ACCEPTED;
        $this->assertSame('', ProviderRecommendation::setStatus($idle['id'], $accepted, ''));
        $api->items = [];
        $again = ProviderRecommendation::readGcp($account, $api);
        $this->assertSame([0, 3], [$again['created'], $again['closed']]);
        $rows = $this->rows($account);
        $this->assertSame(RecommendationMath::STATE_ACHIEVED, $rows['vm-web STOP_VM']['state']);
        $this->assertSame(RecommendationMath::STATE_GONE, $rows['vm-old STOP_VM']['state']);
    }

    public function testAZoneNoLongerReadIsNotCountedAsAchieved(): void
    {
        $account = $this->account();
        $this->assertTrue(ProviderRecommendation::readGcp($account, new FakeRecommender())['ok']);
        $this->assertTrue($account->update(['id' => $account->getID(), 'reco_zones' => 'us-east1-b']));
        $result = ProviderRecommendation::readGcp($account, new FakeRecommender());
        $this->assertSame([true, 0], [$result['ok'], $result['closed']]);
        $this->assertSame(
            RecommendationMath::STATUS_REVIEW,
            $this->rows($account)['vm-web STOP_VM']['state']
        );
    }

    public function testZonesComeFromTheCostsWhenNoneIsEntered(): void
    {
        $account = $this->account(['reco_zones' => '']);
        $this->machine(str_replace(FakeRecommender::ZONE, 'us-east1-c', self::BILLED), 'vm-gone', '2020-01-01');
        $api = new FakeRecommender();
        $failed = ProviderRecommendation::readGcp($account, $api);
        $this->assertSame([false, 0], [$failed['ok'], $failed['calls']]);
        $this->assertSame(GcpException::R_RECO_NO_ZONE, $this->saved($account)['reco_message']);

        $this->machine(self::BILLED, 'vm-web', gmdate('Y-m-d'));
        $this->assertTrue(ProviderRecommendation::readGcp($account, $api)['ok']);
        // L'ancienne zone, sans coût depuis longtemps, n'est pas interrogée.
        $this->assertSame([], array_filter(
            $api->requests,
            static fn (string $request): bool => str_contains($request, 'us-east1-c')
        ));
    }

    public function testARefusedAccessKeepsTheRowsAndNamesThePlace(): void
    {
        $account = $this->account();
        $this->assertTrue(ProviderRecommendation::readGcp($account, new FakeRecommender())['ok']);
        $api = new FakeRecommender();
        $api->status = 403;
        $failed = ProviderRecommendation::readGcp($account, $api);
        $this->assertSame([false, 1], [$failed['ok'], $failed['calls']]);
        $this->assertCount(3, $this->rows($account));
        $this->assertSame(ProviderRecommendation::READ_ERROR, $this->saved($account)['reco_status']);
        $source = array_column(ProviderRecommendation::sources(), null, 'name')[self::NAME];
        $this->assertSame($failed['message'], $source['failure']);
        $this->assertStringContainsString(FakeRecommender::PROJECT, $source['failure']);
    }

    public function testTheScheduledTaskAndTheButtonUseTheRightAccount(): void
    {
        global $DB;

        $this->assertInstanceOf(AwsAccount::class, ProviderRecommendation::sourceItem('aws_coh'));
        $this->assertInstanceOf(AzureSubscription::class, ProviderRecommendation::sourceItem('azure_advisor'));
        $this->assertInstanceOf(GcpAccount::class, ProviderRecommendation::sourceItem('gcp_recommender'));
        $this->assertNull(ProviderRecommendation::sourceItem('autre'));

        // Sans zone, la lecture s'arrête avant tout appel : aucun réseau dans ce test.
        $account = $this->account(['reco_zones' => '']);
        $this->assertSame(0, countElementsInTable(CostTables::RESOURCES, ['provider' => 'gcp']));
        $others = [];
        foreach (ProviderRecommendation::SOURCES as $table) {
            $where = ['read_recommendations' => 1, 'NOT' => ['name' => self::NAME]];
            foreach ($DB->request(['SELECT' => 'id', 'FROM' => $table, 'WHERE' => $where]) as $row) {
                $others[] = $row['id'];
            }
        }
        $this->assertSame([], $others);
        $task = new CronTask();
        $this->assertTrue($task->getFromDBbyName(ProviderRecommendation::class, ProviderRecommendation::CRON_NAME));
        $this->assertSame(1, ProviderRecommendation::cronProviderrecommendations($task));
        $this->assertSame(GcpException::R_RECO_NO_ZONE, $this->saved($account)['reco_message']);
    }
}
