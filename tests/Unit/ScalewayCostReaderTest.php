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

use GlpiPlugin\Finops\Ai\AiException;
use GlpiPlugin\Finops\Scaleway\ScalewayCostReader;
use GlpiPlugin\Finops\Scaleway\ScalewayException;
use GlpiPlugin\Finops\Tests\Fake\FakeScaleway;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ScalewayCostReaderTest extends TestCase
{
    private const TODAY = '2026-09-04';

    private static function reader(FakeScaleway $api): ScalewayCostReader
    {
        return new ScalewayCostReader($api, FakeScaleway::ORGANIZATION, FakeScaleway::SECRET);
    }

    public function testOneLinePerMonthProjectAndCategory(): void
    {
        $api = new FakeScaleway();
        $read = self::reader($api)->read(2, self::TODAY);

        $this->assertSame(2, $read['rejected']);
        $this->assertSame(
            [
                ['2026-08-31', 'Compute', '21.250000'], ['2026-08-31', 'Storage', '0.000000'],
                ['2026-08-31', 'Subscription', '-1.750000'],
                ['2026-09-03', 'Compute', '11.250000'], ['2026-09-03', 'Storage', '0.000000'],
                ['2026-09-03', 'Subscription', '-1.750000'],
            ],
            array_map(
                static fn (array $row): array => [$row['usage_date'], $row['service'], $row['cost']],
                $read['rows']
            )
        );
        $first = $read['rows'][0];
        $this->assertSame(
            ['scaleway', 'projet-fictif', FakeScaleway::PROJECT, 'EUR', '2026-08'],
            [$first['provider'], $first['account'], $first['resource'], $first['currency'], $first['usage_month']]
        );
        $this->assertStringContainsString(FakeScaleway::PROJECT, $first['tags']);
        $this->assertCount(6, array_unique(array_column($read['rows'], 'source_key')));
        // Trois pages par mois, jamais plus de 100 lignes demandées.
        $this->assertSame(['1', '2', '3', '1', '2', '3'], array_column($api->requests, 'page'));
        $this->assertSame(['100'], array_values(array_unique(array_column($api->requests, 'page_size'))));
    }

    /**
     * @return array<string, array{0: string|null, 1: string}>
     */
    public static function updates(): array
    {
        return [
            'dans le mois'   => ['2026-09-02T10:00:00.123Z', '2026-09-02'],
            'absente'        => [null, self::TODAY],
            'mois précédent' => ['2026-08-31T23:00:00Z', self::TODAY],
            'dans le futur'  => ['2026-09-20T00:00:00Z', self::TODAY],
        ];
    }

    #[DataProvider('updates')]
    public function testTheCurrentMonthIsDatedFromTheLastUpdate(?string $updatedAt, string $expected): void
    {
        $api = new FakeScaleway();
        $api->updatedAt = $updatedAt;
        $rows = self::reader($api)->read(1, self::TODAY)['rows'];
        $this->assertSame([$expected], array_values(array_unique(array_column($rows, 'usage_date'))));
        // La clé ne dépend pas du jour : la ligne du mois est corrigée, jamais doublée.
        $this->assertSame(
            array_column(self::reader(new FakeScaleway())->read(1, '2026-09-30')['rows'], 'source_key'),
            array_column($rows, 'source_key')
        );
    }

    /**
     * @return array<string, array{0: int, 1: string}>
     */
    public static function statuses(): array
    {
        return [
            '400' => [400, ScalewayException::R_REFUSED],
            '401' => [401, ScalewayException::R_AUTH],
            '403' => [403, ScalewayException::R_FORBIDDEN],
            '404' => [404, ScalewayException::R_REFUSED],
            '429' => [429, ScalewayException::R_RATE],
            '503' => [503, ScalewayException::R_SERVER],
            '302' => [302, ScalewayException::R_RESPONSE],
        ];
    }

    #[DataProvider('statuses')]
    public function testEachRefusalHasItsReason(int $status, string $reason): void
    {
        $api = new FakeScaleway();
        $api->status = $status;
        $this->assertSame($reason, self::failure($api));
    }

    public function testUnexpectedAnswersAreRefused(): void
    {
        $bodies = ['', 'texte', '{}', '{"consumptions":{"a":1},"total_count":1}',
            '{"consumptions":[1],"total_count":1}',
            '{"consumptions":[]}'];
        foreach ($bodies as $body) {
            $api = new FakeScaleway();
            $api->body = $body;
            $this->assertSame(ScalewayException::R_RESPONSE, self::failure($api), $body);
        }
        $api = new FakeScaleway();
        $api->body = '{"consumptions":[],"total_count":0}';
        $this->assertSame([], self::reader($api)->read(1, self::TODAY)['rows']);
    }

    public function testAnEndlessAnswerIsStopped(): void
    {
        $api = new FakeScaleway();
        $api->body = '{"consumptions":[{}],"total_count":1000000}';
        $this->assertSame(ScalewayException::R_TOO_MUCH, self::failure($api));
        $this->assertCount(ScalewayCostReader::MAX_CALLS, $api->requests);
    }

    public function testNetworkFailuresAndAMissingKeyAreReported(): void
    {
        foreach ([AiException::R_NETWORK, AiException::R_URL_NOT_ALLOWED] as $reason) {
            $api = new FakeScaleway();
            $api->networkReason = $reason;
            $this->assertSame($reason, self::failure($api));
        }
        $this->expectExceptionObject(new ScalewayException(ScalewayException::R_KEY));
        new ScalewayCostReader(new FakeScaleway(), FakeScaleway::ORGANIZATION, '');
    }

    private static function failure(FakeScaleway $api): string
    {
        try {
            self::reader($api)->read(1, self::TODAY);
        } catch (ScalewayException $e) {
            self::assertStringNotContainsString(FakeScaleway::SECRET, (string) $e);

            return $e->reason;
        }

        return '';
    }
}
