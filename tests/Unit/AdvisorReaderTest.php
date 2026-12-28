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

namespace GlpiPlugin\Finops\Tests\Unit;

use GlpiPlugin\Finops\Azure\AdvisorReader;
use GlpiPlugin\Finops\Azure\AzureException;
use GlpiPlugin\Finops\Azure\CostDetailsClient;
use GlpiPlugin\Finops\Tests\Fake\FakeAzureAdvisor;
use GlpiPlugin\Finops\Tests\Fake\FakeAzureCostManagement;
use PHPUnit\Framework\TestCase;

/**
 * Lecture d'Azure Advisor contre le faux serveur bâti sur la documentation officielle
 * (tests/Fake/FakeAzureAdvisor.php, sources citées dans le fichier) :
 * https://learn.microsoft.com/en-us/rest/api/advisor/recommendations/list
 */
final class AdvisorReaderTest extends TestCase
{
    private function client(
        FakeAzureAdvisor $fake,
        string $subscription = FakeAzureAdvisor::SUBSCRIPTION,
        int $maxCalls = 21
    ): CostDetailsClient {
        return new CostDetailsClient(
            $fake,
            FakeAzureCostManagement::TENANT,
            FakeAzureCostManagement::CLIENT_ID,
            FakeAzureCostManagement::SECRET,
            $subscription,
            $maxCalls
        );
    }

    private function reason(callable $call): string
    {
        try {
            $call();
        } catch (AzureException $e) {
            return $e->reason;
        }
        $this->fail('AzureException attendue');
    }

    public function testReadsCostRecommendationsOnAllPages(): void
    {
        $fake = new FakeAzureAdvisor();
        $client = $this->client($fake);
        $result = (new AdvisorReader($client, FakeAzureAdvisor::SUBSCRIPTION))->read();

        // Jeton, puis une page par recommandation de coût (la recommandation de sécurité est filtrée).
        $this->assertSame(3, $client->calls());
        $this->assertCount(2, $fake->requests);
        $this->assertSame('GET', $fake->requests[0]['method']);
        $this->assertStringContainsString('api-version=2026-10-01', $fake->requests[0]['url']);
        $this->assertStringContainsString('%24filter=Category%20eq%20%27Cost%27', $fake->requests[0]['url']);
        $this->assertStringContainsString('skiptoken=1', $fake->requests[1]['url']);
        $this->assertSame(0, $result['rejected']);
        $this->assertCount(2, $result['rows']);

        $vm = $result['rows'][0];
        $this->assertSame('azure', $vm['provider']);
        $this->assertSame(FakeAzureAdvisor::SUBSCRIPTION, $vm['account']);
        $this->assertSame(strtoupper(FakeAzureAdvisor::VM), $vm['resource']);
        $this->assertSame('62.4000', $vm['monthly_savings']);
        $this->assertSame('EUR', $vm['currency']);
        $this->assertSame('New', $vm['provider_status']);
        $this->assertSame('High', $vm['effort']);
        $this->assertSame('francecentral', $vm['region']);
        $this->assertSame('2026-12-20 22:24:43', $vm['refreshed']);
        // Sans savingsAmount : économie annuelle divisée par douze ; sans lastRefreshed : lastUpdated.
        $this->assertSame('10.0000', $result['rows'][1]['monthly_savings']);
        $this->assertSame('Postponed', $result['rows'][1]['provider_status']);
        $this->assertSame('2026-12-02 08:00:00', $result['rows'][1]['refreshed']);
    }

    public function testOtherCategoriesAndIncompleteItemsAreLeftOut(): void
    {
        $this->assertNull(AdvisorReader::row(['id' => 'x', 'properties' => ['category' => 'Security']], 'sub'));
        $this->assertNull(AdvisorReader::row(['properties' => ['category' => 'Cost']], 'sub'));
        $fake = new FakeAzureAdvisor();
        $fake->pageSize = 10;
        $fake->recommendations[] = ['id' => '', 'properties' => ['category' => 'Cost']];
        $result = (new AdvisorReader($this->client($fake), FakeAzureAdvisor::SUBSCRIPTION))->read();
        $this->assertCount(2, $result['rows']);
        $this->assertSame(1, $result['rejected']);
    }

    public function testErrorsAndForeignNextLinkAreRefused(): void
    {
        $fake = new FakeAzureAdvisor();
        $this->assertSame(AzureException::R_DENIED, $this->reason(fn () => (new AdvisorReader(
            $this->client($fake, FakeAzureCostManagement::DENIED_SUBSCRIPTION),
            FakeAzureCostManagement::DENIED_SUBSCRIPTION
        ))->read()));
        $fake->forced = [200, [], (string) json_encode([
            'value'    => [],
            'nextLink' => 'https://evil.example.com/subscriptions/' . FakeAzureAdvisor::SUBSCRIPTION
                . '/providers/Microsoft.Advisor/recommendations',
        ])];
        $this->assertSame(AzureException::R_RESPONSE, $this->reason(
            fn () => (new AdvisorReader($this->client($fake), FakeAzureAdvisor::SUBSCRIPTION))->read()
        ));
        $fake->forced = FakeAzureCostManagement::error(429, 'TooManyRequests');
        $this->assertSame(AzureException::R_RATE, $this->reason(
            fn () => (new AdvisorReader($this->client($fake), FakeAzureAdvisor::SUBSCRIPTION))->read()
        ));
        $fake = new FakeAzureAdvisor();
        $this->assertSame(AzureException::R_TOO_MUCH, $this->reason(
            fn () => (new AdvisorReader($this->client($fake, FakeAzureAdvisor::SUBSCRIPTION, 2), FakeAzureAdvisor::SUBSCRIPTION))->read()
        ));
    }

    public function testOnlyTheAdvisorAddressOfTheSubscriptionIsAccepted(): void
    {
        $client = $this->client(new FakeAzureAdvisor());
        $this->assertTrue($client->isAdvisorUrl($client->advisorUrl()));
        $base = 'https://management.azure.com/subscriptions/';
        $this->assertFalse($client->isAdvisorUrl($base . FakeAzureCostManagement::DENIED_SUBSCRIPTION . '/providers/Microsoft.Advisor/recommendations'));
        $this->assertFalse($client->isAdvisorUrl('http://management.azure.com/subscriptions/' . FakeAzureAdvisor::SUBSCRIPTION . '/providers/Microsoft.Advisor/recommendations'));
        $this->assertFalse($client->isAdvisorUrl($base . FakeAzureAdvisor::SUBSCRIPTION . '/providers/Microsoft.Advisor/generateRecommendations'));
        $this->assertFalse($client->isAdvisorUrl('https://user@management.azure.com/subscriptions/' . FakeAzureAdvisor::SUBSCRIPTION . '/providers/Microsoft.Advisor/recommendations'));
    }
}
