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

namespace GlpiPlugin\Finops\Ai;

/**
 * Usage and Cost Analytics API d'Anthropic (bêta), GET /v1/organizations/analytics/cost, lue avec une
 * clé d'administration. L'ancienne API cost_report ne ventile pas par clé d'API :
 * https://platform.claude.com/docs/en/manage-claude/usage-cost-analytics-api
 * https://platform.claude.com/docs/en/api/beta/organization/analytics/cost/list
 * - starting_at (inclus, au plus tôt le 2026-01-01) et ending_at (exclu), 31 jours au plus ;
 * - time_bucket_width « 1d », limit de 1 à 1000 lignes par page ;
 * - group_by[] : workspace_id, api_key_id, model et cost_type (tokens, web_search, code_execution,
 *   session_usage), qui nomme les coûts sans modèle ;
 * - réponse : data[] (starting_at, ending_at, group, cost {amount en centimes, après remises et avant
 *   crédits, currency}), has_more, next_page et data_refreshed_at. Un jour terminé après
 *   data_refreshed_at est incomplet : il n'est pas lu.
 */
final class AnthropicProvider implements AiProvider
{
    /** Premier jour servi par l'API. */
    private const FIRST_DAY = '2026-01-01';

    public function key(): string
    {
        return 'anthropic';
    }

    public function label(): string
    {
        return 'Anthropic';
    }

    public function url(): string
    {
        return 'https://api.anthropic.com/v1/organizations/analytics/cost';
    }

    public function headers(string $secret): array
    {
        return [
            'Accept'            => 'application/json',
            'x-api-key'         => $secret,
            'anthropic-version' => '2026-10-21',
            'anthropic-beta'    => 'analytics-usage-cost-2026-08-24',
        ];
    }

    public function windows(string $start, string $end): array
    {
        $windows = [];
        $from = max($start, self::FIRST_DAY);
        while ($from < $end) {
            // Un mois civil par demande : 31 jours au plus.
            $next = min($end, gmdate('Y-m-d', (int) strtotime(substr($from, 0, 7) . '-01T00:00:00Z +1 month')));
            $windows[] = [$from, $next];
            $from = $next;
        }

        return $windows;
    }

    public function parameters(string $start, string $end): string
    {
        return http_build_query([
            'starting_at'       => $start . 'T00:00:00Z',
            'ending_at'         => $end . 'T00:00:00Z',
            'time_bucket_width' => '1d',
            'limit'             => 1000,
        ]) . '&group_by[]=' . implode('&group_by[]=', ['workspace_id', 'api_key_id', 'model', 'cost_type']);
    }

    public function costs(array $answer): array
    {
        $costs = [];
        $refreshed = strtotime((string) ($answer['data_refreshed_at'] ?? ''));
        foreach (AiCostReader::items($answer, 'data') as $row) {
            $amount = $row['cost']['amount'] ?? null;
            $end = strtotime((string) ($row['ending_at'] ?? ''));
            if (!is_numeric($amount) || $end === false) {
                $costs[] = null;
                continue;
            }
            if ($refreshed === false || $end > $refreshed) {
                continue;
            }
            $group = is_array($row['group'] ?? null) ? $row['group'] : [];
            $costs[] = [
                'date'     => substr((string) ($row['starting_at'] ?? ''), 0, 10),
                'project'  => (string) ($group['workspace_id'] ?? ''),
                'model'    => (string) ($group['model'] ?? $group['cost_type'] ?? ''),
                'api_key'  => (string) ($group['api_key_id'] ?? ''),
                'amount'   => (float) $amount / 100,
                'currency' => strtoupper((string) ($row['cost']['currency'] ?? '')),
            ];
        }

        return $costs;
    }
}
