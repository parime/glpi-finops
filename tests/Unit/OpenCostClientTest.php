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

use GlpiPlugin\Finops\OpenCost\AllocationReader;
use GlpiPlugin\Finops\OpenCost\OpenCostClient;
use GlpiPlugin\Finops\OpenCost\OpenCostException;
use GlpiPlugin\Finops\Tests\Fake\FakeOpenCost;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OpenCostClientTest extends TestCase
{
    private static function reason(callable $call): string
    {
        try {
            $call();
        } catch (OpenCostException $e) {
            return $e->reason;
        }

        return '';
    }

    public function testAsksForDailySetsPerControllerWithIdleApart(): void
    {
        $fake = new FakeOpenCost();
        $sets = (new OpenCostClient($fake, FakeOpenCost::BASE))->dailyAllocations('2026-01-30', '2026-02-02');
        $this->assertCount(3, $sets);
        $this->assertSame([[
            'window'      => '2026-01-30T00:00:00Z,2026-02-02T00:00:00Z',
            'step'        => '1d',
            'aggregate'   => 'cluster,namespace,controllerKind,controller',
            'includeIdle' => 'true',
            'shareIdle'   => 'false',
        ]], $fake->calls);

        $sum = AllocationReader::sum($sets);
        $this->assertSame([3, 0], [$sum['days'], $sum['rejected']]);
        $costs = [];
        foreach ($sum['items'] as $item) {
            $costs[$item['kind'] . ' ' . $item['namespace'] . ' ' . $item['controller_kind'] . ' '
                . $item['controller']] = $item['cost'];
        }
        ksort($costs);
        $this->assertSame([
            'idle __idle__  '              => 12.0,
            'workload blog deployment web' => 6.0,
            'workload shop deployment web' => 9.0,
            'workload shop statefulset db' => 3.0,
        ], $costs);
    }

    public function testTokenGoesToTheReverseProxy(): void
    {
        $fake = new FakeOpenCost();
        $fake->token = FakeOpenCost::TOKEN;
        $read = static fn (string $token): array
            => (new OpenCostClient($fake, FakeOpenCost::BASE, $token))->dailyAllocations('2026-01-01', '2026-01-02');
        $this->assertCount(1, $read(FakeOpenCost::TOKEN));
        $this->assertSame(OpenCostException::R_AUTH, self::reason(static fn () => $read('')));
    }

    /**
     * @return iterable<string, array{0: int, 1: string}>
     */
    public static function statuses(): iterable
    {
        yield 'moved' => [302, OpenCostException::R_RESPONSE];
        yield 'bad request' => [400, OpenCostException::R_RESPONSE];
        yield 'forbidden' => [403, OpenCostException::R_AUTH];
        yield 'not found' => [404, OpenCostException::R_NOT_FOUND];
        yield 'rate' => [429, OpenCostException::R_RATE];
        yield 'server' => [503, OpenCostException::R_SERVER];
    }

    #[DataProvider('statuses')]
    public function testEachFailureHasItsReason(int $status, string $reason): void
    {
        $fake = new FakeOpenCost();
        [$fake->failFrom, $fake->failStatus] = [1, $status];
        $client = new OpenCostClient($fake, FakeOpenCost::BASE);
        $this->assertSame($reason, self::reason(static fn () => $client->dailyAllocations('2026-01-01', '2026-01-02')));
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function unexpectedBodies(): iterable
    {
        yield 'web page' => ['<!DOCTYPE html>'];
        yield 'error code' => ['{"code":500,"data":null,"message":"x"}'];
        yield 'no data' => ['{"code":200}'];
        yield 'one object' => ['{"code":200,"data":{"shop":{}}}'];
        yield 'text' => ['{"code":200,"data":"x"}'];
    }

    #[DataProvider('unexpectedBodies')]
    public function testUnexpectedAnswerIsRefused(string $body): void
    {
        $fake = new FakeOpenCost();
        $fake->body = $body;
        $client = new OpenCostClient($fake, FakeOpenCost::BASE);
        $this->assertSame(
            OpenCostException::R_RESPONSE,
            self::reason(static fn () => $client->dailyAllocations('2026-01-01', '2026-01-02'))
        );
    }

    public function testEmptyDaysAreAccepted(): void
    {
        $fake = new FakeOpenCost();
        $fake->body = '{"code":200,"data":[{},null]}';
        $sets = (new OpenCostClient($fake, FakeOpenCost::BASE))->dailyAllocations('2026-01-01', '2026-01-03');
        $this->assertSame(['items' => [], 'days' => 0, 'rejected' => 0], AllocationReader::sum($sets));
        $fake->body = '{"code":200,"data":null}';
        $this->assertSame([], (new OpenCostClient($fake, FakeOpenCost::BASE))->dailyAllocations('a', 'b'));
    }

    public function testAddressMustBeTheNormalizedOne(): void
    {
        foreach (['', 'http://opencost.example.test', FakeOpenCost::BASE . '/model'] as $url) {
            $this->assertSame(
                OpenCostException::R_CONFIG,
                self::reason(static fn () => new OpenCostClient(new FakeOpenCost(), $url))
            );
        }
    }

    public function testNumberOfCallsIsLimited(): void
    {
        $fake = new FakeOpenCost();
        $fake->body = '{"code":200,"data":[]}';
        $client = new OpenCostClient($fake, FakeOpenCost::BASE);
        for ($i = 0; $i < OpenCostClient::MAX_CALLS; $i++) {
            $client->dailyAllocations('2026-01-01', '2026-01-02');
        }
        $this->assertSame(
            OpenCostException::R_TOO_MUCH,
            self::reason(static fn () => $client->dailyAllocations('2026-01-01', '2026-01-02'))
        );
        $this->assertCount(OpenCostClient::MAX_CALLS, $fake->calls);
    }

    public function testReservedNamesAndUnreadableCosts(): void
    {
        $day = new \DateTimeImmutable('2026-01-01');
        $sum = AllocationReader::sum([[
            'c/__unmounted__' => FakeOpenCost::allocation('c/__unmounted__', $day, 1.5, [
                'cluster' => 'c', 'namespace' => '__unmounted__', 'controller' => 'x',
            ]),
            'c//__unmounted__' => FakeOpenCost::allocation('c//__unmounted__', $day, 0.5, ['cluster' => 'c']),
            'c/shop/__unallocated__/__unallocated__' => FakeOpenCost::allocation('x', $day, 2.0, [
                'cluster' => 'c', 'namespace' => 'shop', 'controller' => '__unallocated__',
            ]),
            'nan'      => FakeOpenCost::allocation('nan', $day, null, ['namespace' => 'shop']),
            'negative' => FakeOpenCost::allocation('negative', $day, -1.0, ['namespace' => 'shop']),
            'nowhere'  => FakeOpenCost::allocation('nowhere', $day, 1.0, []),
            'text'     => 'x',
        ]]);
        $this->assertSame([1, 4], [$sum['days'], $sum['rejected']]);
        $items = array_values($sum['items']);
        $this->assertCount(2, $items);
        $this->assertSame(
            [AllocationReader::KIND_UNMOUNTED, '__unmounted__', '', 2.0],
            [$items[0]['kind'], $items[0]['namespace'], $items[0]['controller'], $items[0]['cost']]
        );
        $this->assertSame(['shop', ''], [$items[1]['namespace'], $items[1]['controller']]);
    }

    /** Extrait de l'exemple de réponse publié par OpenCost (allocation-example-output.json). */
    public function testReadsThePublishedExample(): void
    {
        $sets = json_decode((string) file_get_contents(__DIR__ . '/../fixtures/opencost-allocation.json'), true);
        $sum = AllocationReader::sum($sets['data']);
        $this->assertSame([1, 0], [$sum['days'], $sum['rejected']]);
        $costs = array_column($sum['items'], 'cost', 'namespace');
        $this->assertSame(['kube-system' => 1.52743, 'opencost' => 0.10937, 'prometheus' => 0.14136], $costs);
    }
}
