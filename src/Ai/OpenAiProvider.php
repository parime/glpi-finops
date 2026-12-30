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
 * API Costs d'OpenAI, GET /v1/organization/costs, lue avec une clé d'administration :
 * https://developers.openai.com/api/reference/resources/organization/subresources/audit_logs/methods/get_costs
 * - start_time (inclus) et end_time (exclu) en secondes Unix, bucket_width « 1d » (seule valeur),
 *   limit de 1 à 180 jours par page ;
 * - group_by répété : project_id, api_key_id et line_item ; ce dernier renseigne aussi model ;
 * - réponse : data[] (start_time, results[]), has_more et next_page ; chaque résultat a amount
 *   {value, currency en minuscules}, project_id, api_key_id, line_item et model, null si inconnus.
 */
final class OpenAiProvider implements AiProvider
{
    public function key(): string
    {
        return 'openai';
    }

    public function label(): string
    {
        return 'OpenAI';
    }

    public function url(): string
    {
        return 'https://api.openai.com/v1/organization/costs';
    }

    public function headers(string $secret): array
    {
        return ['Accept' => 'application/json', 'Authorization' => 'Bearer ' . $secret];
    }

    public function windows(string $start, string $end): array
    {
        return $start < $end ? [[$start, $end]] : [];
    }

    public function parameters(string $start, string $end): string
    {
        return http_build_query([
            'start_time'   => (int) strtotime($start . 'T00:00:00Z'),
            'end_time'     => (int) strtotime($end . 'T00:00:00Z'),
            'bucket_width' => '1d',
            'limit'        => 31,
        ]) . '&group_by=project_id&group_by=api_key_id&group_by=line_item';
    }

    public function costs(array $answer): array
    {
        $costs = [];
        foreach (AiCostReader::items($answer, 'data') as $bucket) {
            $time = $bucket['start_time'] ?? null;
            foreach (AiCostReader::items($bucket, 'results') as $result) {
                $amount = $result['amount']['value'] ?? null;
                $costs[] = is_int($time) && is_numeric($amount) ? [
                    'date'     => gmdate('Y-m-d', $time),
                    'project'  => (string) ($result['project_id'] ?? ''),
                    // Coût sans modèle (outil, stockage) : le libellé de la ligne de facture.
                    'model'    => (string) ($result['model'] ?? $result['line_item'] ?? ''),
                    'api_key'  => (string) ($result['api_key_id'] ?? ''),
                    'amount'   => (float) $amount,
                    'currency' => strtoupper((string) ($result['amount']['currency'] ?? '')),
                ] : null;
            }
        }

        return $costs;
    }
}
