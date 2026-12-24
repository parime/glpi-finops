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

use GlpiPlugin\Finops\Aws\AwsException;
use GlpiPlugin\Finops\Aws\CostExplorerClient;
use GlpiPlugin\Finops\Aws\CostExplorerReader;
use GlpiPlugin\Finops\Tests\Fake\FakeCostExplorer;
use PHPUnit\Framework\TestCase;

final class CostExplorerReaderTest extends TestCase
{
    private function client(
        FakeCostExplorer $fake,
        string $key = FakeCostExplorer::ACCESS_KEY,
        string $secret = FakeCostExplorer::SECRET,
        int $maxCalls = 20
    ): CostExplorerClient {
        return new CostExplorerClient($fake, $key, $secret, $maxCalls, static fn (): int => 1790000000);
    }

    private function reason(callable $call): string
    {
        try {
            $call();
        } catch (AwsException $e) {
            return $e->reason;
        }
        $this->fail('AwsException attendue');
    }

    public function testReadsFinalDaysOnAllPagesAndStopsAtTheFirstEstimatedDay(): void
    {
        $fake = new FakeCostExplorer();
        $client = $this->client($fake);
        $result = (new CostExplorerReader($client))->read('2026-09-01', '2026-10-15');

        // 44 jours, 10 par page : 5 appels, tous facturés.
        $this->assertSame(5, $client->calls());
        $this->assertCount(5, $fake->requests);
        $this->assertSame('fake-page-10', $fake->requests[1]['NextPageToken']);
        $first = $fake->requests[0];
        $this->assertSame(['Start' => '2026-09-01', 'End' => '2026-10-15'], $first['TimePeriod']);
        $this->assertSame('DAILY', $first['Granularity']);
        $this->assertSame(['UnblendedCost'], $first['Metrics']);
        $this->assertSame(
            [['Type' => 'DIMENSION', 'Key' => 'LINKED_ACCOUNT'], ['Type' => 'DIMENSION', 'Key' => 'SERVICE']],
            $first['GroupBy']
        );

        // 30 jours définitifs de septembre, deux coûts non nuls par jour ; octobre est estimé.
        $this->assertCount(60, $result['rows']);
        $this->assertSame(14, $result['estimated']);
        $this->assertSame('2026-10-01', $result['final_until']);
        $this->assertSame(0, $result['rejected']);
        $row = $result['rows'][0];
        $this->assertSame('2026-09-01', $row['usage_date']);
        $this->assertSame('2026-09', $row['usage_month']);
        $this->assertSame('aws', $row['provider']);
        $this->assertSame(FakeCostExplorer::ACCOUNT_A, $row['account']);
        $this->assertSame('Amazon Elastic Compute Cloud - Compute', $row['service']);
        $this->assertSame('', $row['resource']);
        $this->assertSame(1.5, (float) $row['cost']);
        $this->assertSame('USD', $row['currency']);
        $keys = array_column($result['rows'], 'source_key');
        $this->assertSame(count($keys), count(array_unique($keys)));

        // Même lecture, mêmes clés : un jour déjà importé n'est jamais recréé.
        $again = (new CostExplorerReader($this->client(new FakeCostExplorer())))->read('2026-09-01', '2026-10-15');
        $this->assertSame($keys, array_column($again['rows'], 'source_key'));
    }

    public function testTooManyPagesStopBeforeTheLimitIsExceeded(): void
    {
        $fake = new FakeCostExplorer();
        $reason = $this->reason(
            fn () => (new CostExplorerReader($this->client($fake, maxCalls: 4)))->read('2026-09-01', '2026-10-15')
        );
        $this->assertSame(AwsException::R_TOO_MUCH, $reason);
        $this->assertCount(4, $fake->requests);
    }

    public function testFirstDayEstimatedKeepsTheStart(): void
    {
        $result = (new CostExplorerReader($this->client(new FakeCostExplorer())))->read('2026-10-01', '2026-10-05');
        $this->assertSame([], $result['rows']);
        $this->assertSame(4, $result['estimated']);
        $this->assertSame('2026-10-01', $result['final_until']);
    }

    public function testAuthenticationErrorsHaveTheirOwnReason(): void
    {
        $read = fn (CostExplorerClient $client) => fn () => (new CostExplorerReader($client))
            ->read('2026-09-01', '2026-09-02');
        $this->assertSame(
            AwsException::R_AUTH,
            $this->reason($read($this->client(new FakeCostExplorer(), secret: 'wrong/Secret0000000000000000000000')))
        );
        $this->assertSame(
            AwsException::R_AUTH,
            $this->reason($read($this->client(new FakeCostExplorer(), key: 'AKIAUNKNOWN000000001')))
        );
        $this->assertSame(
            AwsException::R_DENIED,
            $this->reason($read($this->client(new FakeCostExplorer(), key: FakeCostExplorer::DENIED_KEY)))
        );
    }

    public function testServiceErrorsAreMappedFromTheirType(): void
    {
        $cases = [
            AwsException::R_RATE        => FakeCostExplorer::error(400, 'LimitExceededException'),
            // Clé inconnue : code 400 renvoyé en réalité par AWS, le type fait foi.
            AwsException::R_AUTH        => FakeCostExplorer::error(400, 'UnrecognizedClientException'),
            AwsException::R_UNAVAILABLE => FakeCostExplorer::error(400, 'DataUnavailableException'),
            AwsException::R_SERVER      => FakeCostExplorer::error(500, 'InternalFailure'),
            AwsException::R_RESPONSE    => FakeCostExplorer::error(400, 'BillExpirationException'),
        ];
        foreach ($cases as $expected => $answer) {
            $fake = new FakeCostExplorer();
            $fake->forced = $answer;
            $reason = $this->reason(
                fn () => (new CostExplorerReader($this->client($fake)))->read('2026-09-01', '2026-09-02')
            );
            $this->assertSame($expected, $reason);
        }
        $fake = new FakeCostExplorer();
        $fake->forced = [200, '<html>not json</html>'];
        $this->assertSame(
            AwsException::R_RESPONSE,
            $this->reason(fn () => (new CostExplorerReader($this->client($fake)))->read('2026-09-01', '2026-09-02'))
        );
        $fake->forced = [503, ''];
        $this->assertSame(
            AwsException::R_SERVER,
            $this->reason(fn () => (new CostExplorerReader($this->client($fake)))->read('2026-09-01', '2026-09-02'))
        );
    }

    public function testErrorTypeIsReducedToItsName(): void
    {
        $this->assertSame('FooError', AwsException::errorType('FooError'));
        $this->assertSame('FooError', AwsException::errorType('aws.protocoltests#FooError'));
        $this->assertSame('FooError', AwsException::errorType('FooError:http://internal.amazon.com/coral/'));
        $this->assertSame('', AwsException::errorType('<script>'));
    }

    public function testMalformedKeysAreRefusedBeforeAnyCall(): void
    {
        $fake = new FakeCostExplorer();
        $this->assertSame(AwsException::R_KEYS, $this->reason(fn () => $this->client($fake, key: 'short')));
        $this->assertSame(
            AwsException::R_KEYS,
            $this->reason(fn () => $this->client($fake, secret: 'has space in it 0000'))
        );
        $this->assertSame([], $fake->requests);
    }

    public function testUnreadableGroupsAreCountedAsRejected(): void
    {
        $fake = new FakeCostExplorer();
        $fake->forced = [200, (string) json_encode(['ResultsByTime' => [[
            'Estimated'  => false,
            'TimePeriod' => ['Start' => '2026-09-01', 'End' => '2026-09-02'],
            'Groups'     => [
                ['Keys' => [FakeCostExplorer::ACCOUNT_A, 'AWS Lambda'], 'Metrics' => [
                    'UnblendedCost' => ['Amount' => 'n/a', 'Unit' => 'USD'],
                ]],
                ['Keys' => [FakeCostExplorer::ACCOUNT_A], 'Metrics' => []],
                ['Keys' => [FakeCostExplorer::ACCOUNT_A, 'AWS Lambda'], 'Metrics' => [
                    'UnblendedCost' => ['Amount' => '2.5', 'Unit' => 'EUR'],
                ]],
            ],
        ]]])];
        $result = (new CostExplorerReader($this->client($fake)))->read('2026-09-01', '2026-09-02');
        $this->assertSame(2, $result['rejected']);
        $this->assertCount(1, $result['rows']);
        $this->assertSame('EUR', $result['rows'][0]['currency']);
        $this->assertSame('2026-09-02', $result['final_until']);
    }
}
