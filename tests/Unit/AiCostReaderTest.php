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

use GlpiPlugin\Finops\Ai\AiCostReader;
use GlpiPlugin\Finops\Ai\AiException;
use GlpiPlugin\Finops\Ai\AiProvider;
use GlpiPlugin\Finops\Ai\AnthropicProvider;
use GlpiPlugin\Finops\Ai\OpenAiProvider;
use GlpiPlugin\Finops\Tests\Fake\FakeAiApi;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Lecture des coûts d'IA générative (issue #171) sur des réponses simulées, aux champs des
 * documentations officielles d'OpenAI et d'Anthropic.
 */
final class AiCostReaderTest extends TestCase
{
    /**
     * @return array{rows: list<array<string, string>>, rejected: int, without_key: int}
     */
    private static function read(AiProvider $provider, FakeAiApi $api, string $secret = FakeAiApi::SECRET): array
    {
        return (new AiCostReader($provider, $api, $secret))->read('2026-08-01', '2026-09-04', '7');
    }

    public function testOpenAiCostsAreAddedUpPerDayProjectModelAndKey(): void
    {
        $api = new FakeAiApi();
        $parsed = self::read(new OpenAiProvider(), $api);

        $this->assertCount(2, $api->urls);
        $this->assertStringContainsString(
            'start_time=1785542400&end_time=1788480000&bucket_width=1d&limit=31'
            . '&group_by=project_id&group_by=api_key_id&group_by=line_item',
            $api->urls[0]
        );
        $this->assertStringEndsWith('&page=page_2%3D%3D', $api->urls[1]);
        $this->assertSame(1, $parsed['rejected']);
        $this->assertSame(2, $parsed['without_key']);
        [$tokens, $search, $free] = $parsed['rows'];
        $this->assertSame('2026-09-01', $tokens['usage_date']);
        $this->assertSame('2026-09', $tokens['usage_month']);
        $this->assertSame('openai', $tokens['provider']);
        $this->assertSame('proj_fictif', $tokens['account']);
        $this->assertSame('gpt-fictif', $tokens['service']);
        $this->assertSame('key_fictive1', $tokens['resource']);
        $this->assertSame('0.154000', $tokens['cost']);
        $this->assertSame('USD', $tokens['currency']);
        $this->assertEquals(
            ['project' => 'proj_fictif', 'model' => 'gpt-fictif', 'api_key_id' => 'key_fictive1'],
            json_decode($tokens['tags'], true)
        );
        // Sans modèle ni clé : libellé de la ligne et projet.
        $this->assertSame(['web search', 'proj_fictif', '2.500000'], [
            $search['service'], $search['resource'], $search['cost'],
        ]);
        $this->assertSame('0.000000', $free['cost']);
    }

    public function testAnthropicCentsBecomeDollarsAndIncompleteDaysWait(): void
    {
        $api = new FakeAiApi();
        $parsed = self::read(new AnthropicProvider(), $api);

        // Un appel par mois civil.
        $this->assertCount(2, $api->urls);
        $this->assertStringContainsString('starting_at=2026-08-01T00%3A00%3A00Z', $api->urls[0]);
        $this->assertStringContainsString('ending_at=2026-09-01T00%3A00%3A00Z', $api->urls[0]);
        $this->assertStringContainsString('ending_at=2026-09-04T00%3A00%3A00Z', $api->urls[1]);
        $this->assertStringContainsString('&group_by[]=workspace_id&group_by[]=api_key_id', $api->urls[1]);
        $this->assertSame(1, $parsed['rejected']);
        $this->assertSame(1, $parsed['without_key']);
        $this->assertSame(
            [['claude-fictif', 'apikey_fictive', '412.800000'], ['web_search', 'wrkspc_fictif', '1.005000']],
            array_map(
                static fn (array $row): array => [$row['service'], $row['resource'], $row['cost']],
                $parsed['rows']
            )
        );
        $this->assertSame('wrkspc_fictif', $parsed['rows'][0]['account']);
    }

    public function testAnthropicStartsOnItsFirstDayAndSkipsEmptyPeriods(): void
    {
        $provider = new AnthropicProvider();
        $this->assertSame(
            [['2026-01-01', '2026-02-01'], ['2026-02-01', '2026-02-10']],
            $provider->windows('2025-11-01', '2026-02-10')
        );
        $this->assertSame([], $provider->windows('2026-03-01', '2026-03-01'));
        $this->assertSame([], (new OpenAiProvider())->windows('2026-03-01', '2026-03-01'));
    }

    public function testTheSameLineKeepsItsKeyWhenItsAmountIsRevised(): void
    {
        $revised = new FakeAiApi();
        $revised->openAiAmount = '1.5';
        $before = self::read(new OpenAiProvider(), new FakeAiApi())['rows'];
        $after = self::read(new OpenAiProvider(), $revised)['rows'];
        $this->assertSame(array_column($before, 'source_key'), array_column($after, 'source_key'));
        $this->assertSame('1.600000', $after[0]['cost']);
        $this->assertCount(3, array_unique(array_column($after, 'source_key')));
    }

    /**
     * @return array<string, array{int, string}>
     */
    public static function statuses(): array
    {
        return [
            '400' => [400, AiException::R_REFUSED],
            '401' => [401, AiException::R_AUTH],
            '403' => [403, AiException::R_AUTH],
            '410' => [410, AiException::R_EXPIRED],
            '429' => [429, AiException::R_RATE],
            '503' => [503, AiException::R_SERVER],
            '302' => [302, AiException::R_RESPONSE],
        ];
    }

    #[DataProvider('statuses')]
    public function testHttpErrorsStopTheReadWithoutTheProviderText(int $status, string $reason): void
    {
        $api = new FakeAiApi();
        $api->status = $status;
        $this->assertFails($reason, $api);
    }

    public function testUnexpectedAnswersAreRefused(): void
    {
        foreach (['<html>', '[]', '{"data":{"a":1}}', '{"data":["x"]}', '{"data":[{"start_time":1}]}'] as $body) {
            $api = new FakeAiApi();
            $api->body = $body;
            $this->assertFails(AiException::R_RESPONSE, $api);
        }
    }

    public function testEndlessPagesAreBounded(): void
    {
        $api = new FakeAiApi();
        $api->body = '{"data":[],"has_more":true,"next_page":"encore"}';
        $this->assertFails(AiException::R_TOO_MUCH, $api);
        $this->assertCount(AiCostReader::MAX_CALLS, $api->urls);
    }

    public function testWrongOrMissingKey(): void
    {
        $this->assertFails(AiException::R_AUTH, new FakeAiApi(), 'autre');
        $this->assertFails(AiException::R_KEY, new FakeAiApi(), '');
    }

    private function assertFails(string $reason, FakeAiApi $api, string $secret = FakeAiApi::SECRET): void
    {
        try {
            self::read(new OpenAiProvider(), $api, $secret);
            $this->fail('Lecture acceptée.');
        } catch (AiException $e) {
            $this->assertSame($reason, $e->reason);
            $this->assertStringNotContainsString('finops-detail-7f3a', $e->getMessage());
            $this->assertStringNotContainsString(FakeAiApi::SECRET, $e->getMessage());
        }
    }
}
