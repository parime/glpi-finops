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
use GlpiPlugin\Finops\Graph\GraphClient;
use GlpiPlugin\Finops\Graph\GraphErrors;
use GlpiPlugin\Finops\Graph\LicenseReader;
use GlpiPlugin\Finops\Graph\SkuNames;
use GlpiPlugin\Finops\Tests\Fake\FakeAzureCostManagement as Login;
use GlpiPlugin\Finops\Tests\Fake\FakeGraph;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LicenseReaderTest extends TestCase
{
    private static function client(FakeGraph $graph, int $maxCalls = 40, string $secret = Login::SECRET): GraphClient
    {
        return new GraphClient($graph, Login::TENANT, Login::CLIENT_ID, $secret, $maxCalls);
    }

    private static function reason(callable $read): string
    {
        try {
            $read();
        } catch (AzureException $e) {
            return $e->reason;
        }

        return '';
    }

    public function testReadsTheUnitsOfEachProduct(): void
    {
        $graph = new FakeGraph();
        $client = self::client($graph);
        $read = (new LicenseReader($client))->skus();

        $this->assertSame(0, $read['rejected']);
        $this->assertCount(4, $read['skus']);
        $this->assertSame([
            'sku_id' => FakeGraph::E3, 'sku_part_number' => 'SPE_E3', 'applies_to' => 'User',
            'capability_status' => 'Enabled', 'enabled' => 100, 'warning' => 0, 'suspended' => 0,
            'locked_out' => 0, 'consumed' => 88,
        ], $read['skus'][FakeGraph::E3]);
        $this->assertSame(25, $read['skus'][FakeGraph::CRM]['suspended']);
        $this->assertSame(2, $client->calls(), 'One token, one page.');
        $this->assertStringStartsWith('https://graph.microsoft.com/v1.0/subscribedSkus?', $graph->urls[0]);
    }

    public function testMissingNumbersStayUnknownAndUnreadableProductsAreCounted(): void
    {
        $graph = new FakeGraph();
        unset($graph->skus[0]['prepaidUnits'], $graph->skus[1]['consumedUnits']);
        $graph->skus[2]['skuId'] = 'not-a-guid';
        $graph->skus[3]['consumedUnits'] = -1;
        $read = (new LicenseReader(self::client($graph)))->skus();

        $this->assertSame(1, $read['rejected']);
        $this->assertNull($read['skus'][FakeGraph::E3]['enabled']);
        $this->assertNull($read['skus'][FakeGraph::POWER_BI]['consumed']);
        $this->assertNull($read['skus'][FakeGraph::COMPANY]['consumed']);
    }

    public function testSameProductOnTwoAccountsIsAdded(): void
    {
        $graph = new FakeGraph();
        $graph->skus = [
            FakeGraph::sku(FakeGraph::E3, 'SPE_E3', 10, 4),
            FakeGraph::sku(FakeGraph::E3, 'SPE_E3', 0, 2, ['suspended' => 5], 'Suspended'),
        ];
        $sku = (new LicenseReader(self::client($graph)))->skus()['skus'][FakeGraph::E3];

        $this->assertSame([10, 6, 5, 'Enabled'], [
            $sku['enabled'], $sku['consumed'], $sku['suspended'], $sku['capability_status'],
        ]);
    }

    public function testCountsLicensesOfDisabledAccountsPageAfterPageWithoutNames(): void
    {
        $graph = new FakeGraph();
        $client = self::client($graph);
        $counts = (new LicenseReader($client))->disabledCounts();

        $this->assertSame([FakeGraph::E3 => 3, FakeGraph::POWER_BI => 1], $counts);
        $this->assertSame(3, $client->calls(), 'One token, two pages.');
        parse_str((string) parse_url($graph->urls[0], PHP_URL_QUERY), $query);
        $this->assertSame('accountEnabled,assignedLicenses', $query['$select'], 'No personal data is asked for.');
        $this->assertSame('accountEnabled eq false', $query['$filter']);
    }

    public function testEnabledAccountsAreNeverCounted(): void
    {
        $graph = new FakeGraph();
        $graph->forcedUsers = [200, [], (string) json_encode(['value' => [FakeGraph::user(true, [FakeGraph::E3])]])];

        $this->assertSame([], (new LicenseReader(self::client($graph)))->disabledCounts());
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function incompleteUsers(): array
    {
        return [
            'no license list' => [['value' => [['accountEnabled' => false]]]],
            'no state'        => [['value' => [['assignedLicenses' => []]]]],
            'unknown product' => [['value' => [['accountEnabled' => false, 'assignedLicenses' => [['skuId' => 'x']]]]]],
            'no value'        => [['other' => []]],
            'foreign page'    => [['value' => [], '@odata.nextLink' => 'https://example.test/v1.0/users']],
        ];
    }

    /**
     * @param array<string, mixed> $answer
     */
    #[DataProvider('incompleteUsers')]
    public function testIncompleteAnswerIsNotCountedAsZero(array $answer): void
    {
        $graph = new FakeGraph();
        $graph->forcedUsers = [200, [], (string) json_encode($answer)];
        $reader = new LicenseReader(self::client($graph));

        $this->assertSame(AzureException::R_RESPONSE, self::reason($reader->disabledCounts(...)));
    }

    public function testRefusalsGiveTheirReason(): void
    {
        $graph = new FakeGraph();
        $graph->permissions = ['LicenseAssignment.Read.All'];
        $reader = new LicenseReader(self::client($graph));
        $this->assertCount(4, $reader->skus()['skus']);
        $this->assertSame(AzureException::R_DENIED, self::reason($reader->checkDisabledUsers(...)));

        $graph->permissions = [];
        $this->assertSame(AzureException::R_DENIED, self::reason($reader->skus(...)));
        $graph->forced = [429, ['retry-after' => '10'], ''];
        $this->assertSame(AzureException::R_RATE, self::reason($reader->skus(...)));

        $wrong = new LicenseReader(self::client(new FakeGraph(), 40, 'wrong-secret'));
        $this->assertSame(AzureException::R_AUTH, self::reason($wrong->skus(...)));
        $limited = new LicenseReader(self::client(new FakeGraph(), 2));
        $this->assertSame(AzureException::R_TOO_MUCH, self::reason($limited->disabledCounts(...)));
        $this->assertSame(
            AzureException::R_KEYS,
            self::reason(static fn () => new GraphClient(new FakeGraph(), 'x', 'y', 'z', 1))
        );
    }

    public function testOnlyGraphPagesAreFollowed(): void
    {
        $path = GraphClient::PATH_USERS;
        $this->assertTrue(GraphClient::isPageUrl('https://graph.microsoft.com/v1.0/users?$skiptoken=a', $path));
        foreach (
            [
                'http://graph.microsoft.com/v1.0/users',
                'https://graph.microsoft.com.example.test/v1.0/users',
                'https://graph.microsoft.com:444/v1.0/users',
                'https://user@graph.microsoft.com/v1.0/users',
                'https://graph.microsoft.com/v1.0/groups',
            ] as $url
        ) {
            $this->assertFalse(GraphClient::isPageUrl($url, $path), $url);
        }
    }

    public function testMessagesNameTheMissingPermission(): void
    {
        $denied = AzureException::R_DENIED;
        $this->assertNotSame(GraphErrors::label($denied), GraphErrors::disabledLabel($denied));
        $labels = [];
        foreach (['denied', 'network', 'rate', 'server', 'keys', 'auth', 'response'] as $reason) {
            $labels[] = GraphErrors::label($reason);
        }
        $this->assertSame($labels, array_values(array_unique($labels)));
        $this->assertSame(GraphErrors::label('rate'), GraphErrors::disabledLabel('rate'));
        $this->assertNotSame(GraphErrors::label('too_much'), GraphErrors::disabledLabel('too_much'));
    }

    public function testProductNames(): void
    {
        $this->assertSame('Microsoft 365 E3', SkuNames::label(FakeGraph::E3, 'SPE_E3'));
        $this->assertSame('NEW_PRODUCT', SkuNames::label(FakeGraph::COMPANY, 'NEW_PRODUCT'));
        $this->assertSame(FakeGraph::COMPANY, SkuNames::label(FakeGraph::COMPANY, ''));
    }
}
