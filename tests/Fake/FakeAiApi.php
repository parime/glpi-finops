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

namespace GlpiPlugin\Finops\Tests\Fake;

use GlpiPlugin\Finops\Ai\AiTransport;

/**
 * Fausses API de coûts d'OpenAI et d'Anthropic : vérifient l'authentification et les paramètres
 * obligatoires, puis répondent avec les champs des exemples officiels et des valeurs fictives (liens
 * dans Ai\OpenAiProvider et Ai\AnthropicProvider). Deux pages pour OpenAI, une pour Anthropic.
 */
final class FakeAiApi implements AiTransport
{
    /** Clé fictive, sans la forme d'une vraie. */
    public const SECRET = 'cle-' . 'fictive-' . 'finops-' . 'tests';

    /** @var list<string> */
    public array $urls = [];

    /** Code HTTP imposé (0 : réponse normale). */
    public int $status = 0;

    /** Corps imposé avec le code 200. */
    public ?string $body = null;

    /** Montant OpenAI des jetons d'entrée du premier jour (révisable). */
    public float|string $openAiAmount = 0.054;

    /** Code HTTP de la deuxième page d'OpenAI. */
    public int $secondPageStatus = 200;

    public string $refreshed = '2026-09-03T04:02:11Z';

    public function get(string $url, array $headers): array
    {
        $this->urls[] = $url;
        if ($this->status !== 0) {
            return [$this->status, '{"error":{"message":"finops-detail-7f3a"}}'];
        }
        if ($this->body !== null) {
            return [200, $this->body];
        }

        return str_starts_with($url, 'https://api.openai.com/v1/organization/costs?')
            ? $this->openAi($url, $headers)
            : $this->anthropic($url, $headers);
    }

    /**
     * @param array<string, string> $headers
     * @return array{0: int, 1: string}
     */
    private function openAi(string $url, array $headers): array
    {
        if (($headers['Authorization'] ?? '') !== 'Bearer ' . self::SECRET) {
            return [401, '{}'];
        }
        if (preg_match('/[?&]start_time=\d+&/', $url) !== 1) {
            return [400, '{}'];
        }
        $first = !str_contains($url, '&page=');
        if (!$first && $this->secondPageStatus !== 200) {
            return [$this->secondPageStatus, '{}'];
        }
        $result = static fn (float|string $value, ?string $item, ?string $model, ?string $key): array => [
            'object'     => 'organization.costs.result',
            'amount'     => ['value' => $value, 'currency' => 'usd'],
            'line_item'  => $item,
            'project_id' => 'proj_fictif',
            'api_key_id' => $key,
            'model'      => $model,
        ];
        $results = $first ? [
            $result($this->openAiAmount, 'gpt-fictif, input_tokens', 'gpt-fictif', 'key_fictive1'),
            $result(0.1, 'gpt-fictif, output_tokens', 'gpt-fictif', 'key_fictive1'),
            $result('n/a', 'illisible', null, null),
        ] : [
            $result(2.5, 'web search', null, null),
            $result(0, 'gratuit', null, null),
        ];
        // 2026-09-01 puis 2026-09-02, minuit UTC.
        $start = $first ? 1788220800 : 1788307200;

        return [200, (string) json_encode([
            'object'    => 'page',
            'data'      => [[
                'object' => 'bucket', 'start_time' => $start, 'end_time' => $start + 86400, 'results' => $results,
            ]],
            'has_more'  => $first,
            'next_page' => $first ? 'page_2==' : null,
        ])];
    }

    /**
     * @param array<string, string> $headers
     * @return array{0: int, 1: string}
     */
    private function anthropic(string $url, array $headers): array
    {
        if (($headers['x-api-key'] ?? '') !== self::SECRET) {
            return [401, '{}'];
        }
        if (($headers['anthropic-beta'] ?? '') !== 'analytics-usage-cost-2026-08-24') {
            return [404, '{}'];
        }
        $row = static fn (string $day, string $end, string $amount, ?string $model, string $type): array => [
            'starting_at' => $day . 'T00:00:00Z',
            'ending_at'   => $end . 'T00:00:00Z',
            'cost'        => [
                'amount' => $amount, 'currency' => 'USD', 'list_amount' => '51600.000000', 'requests' => null,
            ],
            'group'       => [
                'workspace_id' => 'wrkspc_fictif', 'api_key_id' => $model === null ? null : 'apikey_fictive',
                'model' => $model, 'cost_type' => $type,
            ],
        ];

        return [200, (string) json_encode([
            'data' => str_contains($url, 'starting_at=2026-09-01') ? [
                $row('2026-09-01', '2026-09-02', '41280.000000', 'claude-fictif', 'tokens'),
                $row('2026-09-01', '2026-09-02', '100.500000', null, 'web_search'),
                // Jour terminé après data_refreshed_at : incomplet, pas encore lu.
                $row('2026-09-03', '2026-09-04', '5.000000', 'claude-fictif', 'tokens'),
                ['cost' => null],
            ] : [],
            'data_refreshed_at' => $this->refreshed,
            'has_more'          => false,
            'next_page'         => null,
        ])];
    }
}
