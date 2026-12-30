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

use Contract;
use ContractCost;
use CronTask;
use GLPIKey;
use GlpiPlugin\Finops\Install\CostTables;
use GlpiPlugin\Finops\Install\M365Tables;
use GlpiPlugin\Finops\Install\RecommendationTables;
use GlpiPlugin\Finops\M365License;
use GlpiPlugin\Finops\M365Savings;
use GlpiPlugin\Finops\M365Tenant;
use GlpiPlugin\Finops\ProviderRecommendation;
use GlpiPlugin\Finops\RecommendationMath;
use GlpiPlugin\Finops\Tests\Fake\FakeAzureCostManagement as Login;
use GlpiPlugin\Finops\Tests\Fake\FakeGraph;
use PHPUnit\Framework\TestCase;
use Ticket;

/**
 * Microsoft 365 licenses (issue #172) against a fake Microsoft Graph, in a real GLPI.
 */
final class M365TenantTest extends TestCase
{
    private const NAME = 'finops-test-m365';

    /** @var list<\CommonDBTM> */
    private array $created = [];

    protected function tearDown(): void
    {
        global $DB;

        $tenants = ['SELECT' => 'id', 'FROM' => M365Tables::TENANTS, 'WHERE' => ['name' => self::NAME]];
        foreach ($DB->request($tenants) as $row) {
            (new M365Tenant())->delete(['id' => (int) $row['id']], true);
        }
        foreach ($this->created as $item) {
            $item->delete(['id' => $item->getID()], true);
        }
        $_SESSION['MESSAGE_AFTER_REDIRECT'] = [];
    }

    /**
     * @param array<string, mixed> $input
     */
    private function tenant(array $input = []): M365Tenant
    {
        $tenant = new M365Tenant();
        $id = (int) $tenant->add($input + [
            'name'          => self::NAME,
            'entities_id'   => 0,
            'tenant_id'     => Login::TENANT,
            'client_id'     => Login::CLIENT_ID,
            'client_secret' => Login::SECRET,
            'read_disabled' => 1,
        ]);
        $this->assertGreaterThan(0, $id);
        $this->assertTrue($tenant->getFromDB($id));

        return $tenant;
    }

    /**
     * @return array<string, array<string, mixed>> Produits affichés du locataire, par identifiant.
     */
    private static function licenses(M365Tenant $tenant): array
    {
        $rows = array_filter(
            M365License::listing(),
            static fn (array $row): bool => $row['tenants_id'] === (int) $tenant->getID()
        );

        return array_column($rows, null, 'sku_id');
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function reco(M365Tenant $tenant, string $kind, string $sku = FakeGraph::E3): ?array
    {
        return M365Savings::byLicense()[(int) $tenant->getID()][M365Savings::externalId($sku, $kind)] ?? null;
    }

    /**
     * @param array<string, mixed> $input
     */
    private static function price(M365Tenant $tenant, array $input, string $sku = FakeGraph::E3): string
    {
        return M365License::savePrice((int) self::licenses($tenant)[$sku]['id'], $input + [
            'price_mode' => 'manual', 'price_period' => 'month', 'currency' => 'EUR',
        ]);
    }

    public function testSecretIsEncryptedAndTiedToItsApplication(): void
    {
        $tenant = $this->tenant();
        $stored = (string) $tenant->fields['client_secret'];
        $this->assertNotSame(Login::SECRET, $stored);
        $this->assertSame(Login::SECRET, (new GLPIKey())->decrypt($stored));
        $this->assertStringNotContainsString($stored, (string) json_encode(M365Tenant::listing()));

        $id = (int) $tenant->getID();
        $this->assertTrue($tenant->update(['id' => $id, 'name' => self::NAME, 'client_secret' => '']));
        $this->assertFalse($tenant->update(['id' => $id, 'tenant_id' => 'other.example.com']));
        $this->assertFalse($tenant->update(['id' => $id, 'client_id' => 'aaaaaaaa-0000-0000-0000-000000000000']));
        $this->assertTrue($tenant->getFromDB($id));
        $this->assertSame(Login::TENANT, $tenant->fields['tenant_id']);
        $this->assertSame($stored, $tenant->fields['client_secret']);
        $this->assertTrue($tenant->update([
            'id' => $id, 'tenant_id' => 'other.example.com', 'client_secret' => 'another-secret',
        ]));
    }

    public function testInvalidInputIsRefused(): void
    {
        $bads = [['name' => ' '], ['tenant_id' => 'no spaces'], ['client_id' => 'x'], ['client_secret' => '']];
        foreach ($bads as $bad) {
            $this->assertFalse((new M365Tenant())->add($bad + [
                'name' => self::NAME, 'tenant_id' => Login::TENANT, 'client_id' => Login::CLIENT_ID,
                'client_secret' => Login::SECRET,
            ]));
        }
    }

    public function testReadStoresNumbersOnlyAndCreatesNoCost(): void
    {
        $lines = countElementsInTable(CostTables::LINES);
        $tenant = $this->tenant();
        $result = $tenant->readLicenses(new FakeGraph());

        $this->assertTrue($result['ok']);
        $this->assertSame(4, $result['products']);
        $this->assertSame('', $result['disabled']);
        $this->assertNotSame('', M365Tenant::readSummary($result));
        $licenses = self::licenses($tenant);
        $e3 = $licenses[FakeGraph::E3];
        $this->assertSame([100, 88, 12, 3, null], [
            $e3['enabled'], $e3['consumed'], $e3['unassigned'], $e3['disabled'], $e3['saving'],
        ]);
        $this->assertSame(5, $licenses[FakeGraph::POWER_BI]['warning']);
        $this->assertSame(25, $licenses[FakeGraph::CRM]['suspended']);
        $this->assertSame(14, $licenses[FakeGraph::CRM]['over_assigned']);
        $this->assertFalse($licenses[FakeGraph::COMPANY]['assignable']);
        $this->assertNull(self::reco($tenant, M365Savings::UNASSIGNED), 'Without a price, nothing is proposed.');
        $this->assertStringNotContainsString('Fictive', (string) json_encode($licenses));
        $this->assertSame($lines, countElementsInTable(CostTables::LINES), 'The cost totals never change.');
    }

    public function testSavingsFollowThePriceAndTheTicketIsCreatedOnce(): void
    {
        $tenant = $this->tenant();
        $tenant->readLicenses(new FakeGraph());
        $this->assertSame('', self::price($tenant, ['unit_price' => '120,60', 'price_period' => 'year']));

        $e3 = self::licenses($tenant)[FakeGraph::E3];
        $this->assertSame([120.6, 30.15, 150.75], [$e3['unassigned_cost'], $e3['disabled_cost'], $e3['saving']]);
        $unassigned = self::reco($tenant, M365Savings::UNASSIGNED);
        $disabled = self::reco($tenant, M365Savings::DISABLED);
        $this->assertNotNull($unassigned);
        $this->assertNotNull($disabled);
        $this->assertSame(['120.6000', 'EUR', 'review'], [
            $unassigned['monthly_savings'], $unassigned['currency'], $unassigned['state'],
        ]);
        $this->assertStringContainsString('12', $unassigned['summary']);
        $this->assertStringContainsString('3', $disabled['summary']);

        $ticket = ProviderRecommendation::proposeTicket((int) $unassigned['id']);
        $this->assertTrue($ticket['created']);
        $item = new Ticket();
        $this->assertTrue($item->getFromDB($ticket['id']));
        $this->created[] = $item;
        $this->assertStringContainsString('Microsoft 365 E3', (string) $item->fields['content']);
        $this->assertFalse(ProviderRecommendation::proposeTicket((int) $unassigned['id'])['created']);

        $summary = M365License::summary([$e3, ['monthly_price' => null, 'unassigned' => 2, 'disabled' => null,
            'saving' => null] + $e3]);
        $this->assertSame([200, 3, true, 1, ['EUR' => 150.75]], [
            $summary['enabled'], $summary['disabled'], $summary['partial'], $summary['no_price'], $summary['savings'],
        ]);
    }

    public function testUnverifiedNumberNeverPassesForSolved(): void
    {
        $tenant = $this->tenant();
        $graph = new FakeGraph();
        $tenant->readLicenses($graph);
        self::price($tenant, ['unit_price' => '10']);
        foreach ([M365Savings::UNASSIGNED, M365Savings::DISABLED] as $kind) {
            $id = (int) (self::reco($tenant, $kind)['id'] ?? 0);
            $this->assertSame('', ProviderRecommendation::setStatus($id, RecommendationMath::STATUS_ACCEPTED, ''));
        }

        // Permission facultative retirée, et licences en trop rendues à Microsoft.
        $graph->permissions = ['LicenseAssignment.Read.All'];
        $graph->skus[0] = FakeGraph::sku(FakeGraph::E3, 'SPE_E3', 88, 88);
        $result = $tenant->readLicenses($graph);
        $this->assertTrue($result['ok']);
        $this->assertNotSame('', $result['disabled']);
        $this->assertNull(self::licenses($tenant)[FakeGraph::E3]['disabled'], 'Not verified, not zero.');
        $this->assertSame('achieved', self::reco($tenant, M365Savings::UNASSIGNED)['state'] ?? '');
        $this->assertSame('accepted', self::reco($tenant, M365Savings::DISABLED)['state'] ?? '');

        // Prix effacé : le constat suivi reste, sans montant.
        $graph->permissions[] = 'User.Read.All';
        $tenant->readLicenses($graph);
        $this->assertSame('', self::price($tenant, ['unit_price' => '']));
        $this->assertSame(['accepted', ''], [
            self::reco($tenant, M365Savings::DISABLED)['state'] ?? '',
            self::reco($tenant, M365Savings::DISABLED)['monthly_savings'] ?? null,
        ]);
    }

    public function testFailureKeepsThePreviousNumbers(): void
    {
        $tenant = $this->tenant(['read_disabled' => 0]);
        $graph = new FakeGraph();
        $tenant->readLicenses($graph);
        $this->assertCount(1, $graph->urls, 'Accounts are not read unless asked for.');
        $graph->permissions = [];
        $result = $tenant->readLicenses($graph);

        $this->assertFalse($result['ok']);
        $this->assertCount(4, self::licenses($tenant));
        $rows = array_column(M365Tenant::listing(), null, 'id');
        $this->assertSame('error', $rows[$tenant->getID()]['status']);
        $this->assertSame($result['message'], $rows[$tenant->getID()]['failure']);
        $this->assertFalse($tenant->testConnection($graph)['ok']);
    }

    public function testConnectionTestChecksTheOptionalPermission(): void
    {
        $tenant = $this->tenant();
        $graph = new FakeGraph();
        $this->assertTrue($tenant->testConnection($graph)['ok']);
        $graph->permissions = ['LicenseAssignment.Read.All'];
        $this->assertFalse($tenant->testConnection($graph)['ok']);
        $this->assertSame([], self::licenses($tenant), 'The test stores nothing.');
    }

    public function testProductsThatDisappear(): void
    {
        $tenant = $this->tenant();
        $graph = new FakeGraph();
        $tenant->readLicenses($graph);
        unset($graph->skus[2]);
        $graph->skus = array_values($graph->skus);
        $graph->skus[2]['skuId'] = 'unreadable';
        $this->assertSame(1, $tenant->readLicenses($graph)['rejected']);
        $this->assertCount(4, self::licenses($tenant), 'Incomplete reading: nothing is declared gone.');
        array_pop($graph->skus);
        $tenant->readLicenses($graph);
        $this->assertCount(2, self::licenses($tenant));
    }

    public function testPriceFromAContract(): void
    {
        $contract = new Contract();
        $this->assertGreaterThan(0, (int) $contract->add(['name' => self::NAME, 'entities_id' => 0]));
        $this->created[] = $contract;
        $tenant = $this->tenant();
        $tenant->readLicenses(new FakeGraph());
        $contractId = (int) $contract->getID();
        $fromContract = ['price_mode' => 'contract', 'contracts_id' => $contractId];

        $this->assertNotSame('', self::price($tenant, ['price_mode' => 'contract']));
        $this->assertNotSame('', self::price($tenant, ['price_mode' => 'contract', 'contracts_id' => 999999999]));
        $this->assertSame('', self::price($tenant, $fromContract));
        $e3 = self::licenses($tenant)[FakeGraph::E3];
        $this->assertNull($e3['monthly_price']);
        $this->assertNotSame('', $e3['price_error'], 'The missing cost line is explained.');

        (new ContractCost())->add([
            'contracts_id' => $contractId, 'name' => 'E3', 'cost' => 12000,
            'begin_date' => date('Y-01-01'), 'end_date' => date('Y-12-31'),
        ]);
        $e3 = self::licenses($tenant)[FakeGraph::E3];
        $this->assertSame(10.0, $e3['monthly_price']);
        $this->assertSame(self::NAME, $e3['contract']['name']);
        $this->assertNotSame('', self::price($tenant, $fromContract, FakeGraph::POWER_BI), 'Never counted twice.');
    }

    public function testInvalidPricesAreRefused(): void
    {
        $tenant = $this->tenant();
        $tenant->readLicenses(new FakeGraph());
        $bads = [['unit_price' => '-1'], ['unit_price' => 'abc'], ['currency' => 'EURO'], ['price_mode' => 'x'],
            ['price_period' => 'x']];
        foreach ($bads as $bad) {
            $this->assertNotSame('', self::price($tenant, $bad));
        }
        $this->assertNotSame('', M365License::savePrice(0, []));
        $this->assertNull(self::licenses($tenant)[FakeGraph::E3]['monthly_price']);
    }

    public function testDeletingATenantDeletesItsLicensesAndRecommendations(): void
    {
        $tenant = $this->tenant();
        $tenant->readLicenses(new FakeGraph());
        self::price($tenant, ['unit_price' => '10']);
        $id = (int) $tenant->getID();
        $recommendations = ['source' => M365Savings::SOURCE, 'source_id' => $id];
        $this->assertSame(2, countElementsInTable(RecommendationTables::RECOMMENDATIONS, $recommendations));
        $this->assertTrue($tenant->delete(['id' => $id], true));
        $this->assertSame(0, countElementsInTable(RecommendationTables::RECOMMENDATIONS, $recommendations));
        $this->assertSame(0, countElementsInTable(M365Tables::LICENSES, ['plugin_finops_m365tenants_id' => $id]));
    }

    public function testScheduledTaskIsOffByDefault(): void
    {
        $task = new CronTask();
        $this->assertTrue($task->getFromDBbyName(M365Tenant::class, M365Tenant::CRON_NAME));
        $this->assertSame(CronTask::STATE_DISABLE, (int) $task->fields['state']);
        $this->assertArrayHasKey('description', M365Tenant::cronInfo(M365Tenant::CRON_NAME));
        $this->assertSame([], M365Tenant::cronInfo('other'));
        $this->assertSame(0, M365Tenant::cronM365licenses($task), 'No tenant marked: no call.');
    }
}
