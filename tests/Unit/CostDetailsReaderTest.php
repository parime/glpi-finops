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

use GlpiPlugin\Finops\Azure\AzureException;
use GlpiPlugin\Finops\Azure\CostDetailsClient;
use GlpiPlugin\Finops\Azure\CostDetailsReader;
use GlpiPlugin\Finops\Import\AzureCostFormat;
use GlpiPlugin\Finops\Tests\Fake\FakeAzureCostManagement as Fake;
use PHPUnit\Framework\TestCase;

final class CostDetailsReaderTest extends TestCase
{
    /** @var list<int> Attentes demandées (secondes). */
    private array $slept = [];

    private function client(
        Fake $fake,
        string $secret = Fake::SECRET,
        string $subscription = Fake::SUBSCRIPTION,
        int $maxCalls = 50
    ): CostDetailsClient {
        return new CostDetailsClient($fake, Fake::TENANT, Fake::CLIENT_ID, $secret, $subscription, $maxCalls);
    }

    private function reader(CostDetailsClient $client, int $maxWait = 600): CostDetailsReader
    {
        $this->slept = [];

        return new CostDetailsReader($client, CostDetailsClient::METRIC_ACTUAL, function (int $seconds): void {
            $this->slept[] = $seconds;
        }, $maxWait, 1048576, 'EUR');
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

    public function testTokenRequestFollowsTheClientCredentialsFlow(): void
    {
        $fake = new Fake();
        $client = $this->client($fake);
        $this->assertStringStartsWith('eyJ', $client->token());
        $request = $fake->requests[0];
        $this->assertSame('POST', $request['method']);
        $this->assertSame('https://login.microsoftonline.com/' . Fake::TENANT . '/oauth2/v2.0/token', $request['url']);
        parse_str($request['body'], $form);
        $this->assertSame('client_credentials', $form['grant_type']);
        $this->assertSame('https://management.azure.com//.default', $form['scope']);
        // Le jeton est gardé : un seul appel pour toute la lecture.
        $client->token();
        $this->assertSame(1, $client->calls());
    }

    public function testRefusedServicePrincipalAndMissingRole(): void
    {
        $this->assertSame(AzureException::R_AUTH, $this->reason(
            fn () => $this->client(new Fake(), 'wrong~Secret-0000000001')->token()
        ));
        $this->assertSame(AzureException::R_DENIED, $this->reason(
            fn () => $this->client(new Fake(), Fake::SECRET, Fake::DENIED_SUBSCRIPTION)
                ->generate('2026-09-01', '2026-09-30', 'ActualCost')
        ));
        $this->assertSame(AzureException::R_SCOPE, $this->reason(
            fn () => $this->client(new Fake(), Fake::SECRET, 'cccc2c2c-dd3d-ee4e-ff5f-000000000000')
                ->generate('2026-09-01', '2026-09-30', 'ActualCost')
        ));
        $this->assertSame(AzureException::R_KEYS, $this->reason(
            fn () => new CostDetailsClient(new Fake(), Fake::TENANT, 'not-a-guid', Fake::SECRET, Fake::SUBSCRIPTION, 5)
        ));
    }

    public function testErrorMessagesNeverRepeatTheAnswerOfMicrosoft(): void
    {
        $fake = new Fake();
        $fake->forced = Fake::error(429, 'TooManyRequests');
        try {
            $this->client($fake)->generate('2026-09-01', '2026-09-30', 'ActualCost');
            $this->fail('AzureException attendue');
        } catch (AzureException $e) {
            $this->assertSame(AzureException::R_RATE, $e->reason);
            $this->assertStringNotContainsString('finops-detail-7f3a', $e->getMessage());
            $this->assertStringContainsString('TooManyRequests', $e->getMessage());
        }
    }

    public function testReadsEachMonthAsynchronouslyAndAllItsParts(): void
    {
        $fake = new Fake();
        $client = $this->client($fake);
        $result = $this->reader($client)->read(['2026-09', '2026-10']);

        // Jeton, puis par mois : demande (202), suivi (202), suivi (200), deux parties.
        $this->assertSame(1 + 2 * 5, $client->calls());
        $this->assertSame([Fake::RETRY, Fake::RETRY, Fake::RETRY, Fake::RETRY], $this->slept);
        $this->assertNull($result['pending']);
        $this->assertFalse($result['stopped']);
        $this->assertSame(['2026-09', '2026-10'], array_keys($result['months']));
        $this->assertCount(30 * 2, $result['months']['2026-09']);
        $this->assertCount(31 * 2, $result['months']['2026-10']);
        $this->assertSame(0, $result['rejected']);
        $generate = json_decode($fake->requests[1]['body'], true);
        $this->assertSame(['start' => '2026-09-01', 'end' => '2026-09-30'], $generate['timePeriod']);
        $this->assertSame('ActualCost', $generate['metric']);
        $this->assertStringContainsString('api-version=' . CostDetailsClient::API_VERSION, $fake->requests[1]['url']);

        // Dates à barres ambiguës (jours 1 à 12) lues grâce au mois du rapport.
        $row = $result['months']['2026-09'][0];
        $this->assertSame('2026-09-01', $row['usage_date']);
        $this->assertSame(Fake::SUBSCRIPTION, $row['account']);
        $this->assertSame('azure', $row['provider']);
        $this->assertSame('EUR', $row['currency']);
        $this->assertSame('{"env":"test"}', $row['tags']);

        // Le jeton ne part jamais vers le stockage du rapport.
        foreach ($fake->requests as $request) {
            if (str_contains($request['url'], '.blob.core.windows.net')) {
                $this->assertArrayNotHasKey('Authorization', $request['headers']);
            }
        }
        // Mêmes clés à la lecture suivante du même mois : aucun doublon.
        $again = $this->reader($this->client(new Fake()))->read(['2026-09']);
        $this->assertSame(
            array_column($result['months']['2026-09'], 'source_key'),
            array_column($again['months']['2026-09'], 'source_key')
        );
        $this->assertCount(60, array_unique(array_column($again['months']['2026-09'], 'source_key')));
    }

    public function testReportNotReadyInTimeIsResumedWithoutAskingAgain(): void
    {
        $fake = new Fake();
        $client = $this->client($fake);
        $first = $this->reader($client, 30)->read(['2026-09', '2026-10']);
        $this->assertSame([], $first['months']);
        $this->assertSame([], $this->slept);
        $this->assertNotNull($first['pending']);
        $this->assertSame('2026-09', $first['pending']['month']);
        $this->assertSame(Fake::RETRY, $first['pending']['retry']);
        $this->assertSame(2, $client->calls());

        // Reprise : suivi de l'adresse gardée (le rapport est prêt), aucune nouvelle demande pour septembre.
        $fake->pollsBeforeReady = 0;
        $before = count($fake->requests);
        $second = $this->reader($this->client($fake), 30)->read(['2026-09', '2026-10'], [
            'month' => '2026-09', 'location' => $first['pending']['location'],
        ]);
        $this->assertSame(['2026-09'], array_keys($second['months']));
        $this->assertSame('2026-10', $second['pending']['month'] ?? '');
        $posts = array_filter(
            array_slice($fake->requests, $before),
            static fn (array $r): bool => $r['method'] === 'POST'
                && str_contains($r['url'], 'generateCostDetailsReport')
        );
        $this->assertCount(1, $posts);
    }

    public function testEmptyMonthFailedReportAndCallLimit(): void
    {
        $result = $this->reader($this->client(new Fake()))->read([Fake::EMPTY_MONTH]);
        $this->assertSame([Fake::EMPTY_MONTH => []], $result['months']);

        $fake = new Fake();
        $fake->status = 'Failed';
        $this->assertSame(AzureException::R_FAILED, $this->reason(
            fn () => $this->reader($this->client($fake))->read(['2026-09'])
        ));

        // 8 appels : septembre lu (6), puis octobre demandé et arrêté au suivi.
        $fake = new Fake();
        $client = $this->client($fake, Fake::SECRET, Fake::SUBSCRIPTION, 8);
        $stopped = $this->reader($client)->read(['2026-09', '2026-10']);
        $this->assertTrue($stopped['stopped']);
        $this->assertSame(['2026-09'], array_keys($stopped['months']));
        $this->assertSame('2026-10', $stopped['pending']['month'] ?? '');
        $this->assertSame(8, $client->calls());
    }

    public function testUnexpectedAddressesAreNeverCalled(): void
    {
        $fake = new Fake();
        $fake->forced = [202, ['location' => 'https://evil.example/collect', 'retry-after' => '1'], ''];
        $this->assertSame(AzureException::R_RESPONSE, $this->reason(
            fn () => $this->client($fake)->generate('2026-09-01', '2026-09-30', 'ActualCost')
        ));
        $this->assertFalse(CostDetailsClient::isBlobUrl('https://evil.example/x.csv'));
        $this->assertFalse(CostDetailsClient::isBlobUrl('http://ccmreportstorageeastus.blob.core.windows.net/a'));
        $this->assertFalse(
            CostDetailsClient::isOperationUrl('https://management.azure.com:8443/providers/Microsoft.CostManagement/x')
        );
        $this->assertTrue(
            CostDetailsClient::isBlobUrl('https://ccmreportstorageeastus.blob.core.windows.net/armreports/a?sig=b')
        );
        foreach ($fake->requests as $request) {
            $this->assertStringNotContainsString('evil.example', $request['url']);
        }
    }

    public function testRetryAfterIsBounded(): void
    {
        $this->assertSame(60, CostDetailsClient::retryAfter('60'));
        $this->assertSame(30, CostDetailsClient::retryAfter('Wed, 21 Oct 2026 07:28:00 GMT'));
        $this->assertSame(1, CostDetailsClient::retryAfter('0'));
        $this->assertSame(3600, CostDetailsClient::retryAfter('999999'));
    }

    public function testDateOrderFromTheMonthOfTheReport(): void
    {
        $dates = ['09/01/2026', '09/12/2026'];
        $this->assertNull(AzureCostFormat::dateOrder($dates));
        $this->assertSame(AzureCostFormat::ORDER_MDY, AzureCostFormat::dateOrder($dates, '2026-09'));
        $this->assertSame(
            AzureCostFormat::ORDER_DMY,
            AzureCostFormat::dateOrder(['01/09/2026', '12/09/2026'], '2026-09')
        );
        $this->assertNull(AzureCostFormat::dateOrder($dates, '2026-11'));
        $this->assertSame(AzureCostFormat::ORDER_DMY, AzureCostFormat::dateOrder(['13/09/2026'], '2026-09'));
    }
}
