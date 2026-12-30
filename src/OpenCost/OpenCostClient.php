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

namespace GlpiPlugin\Finops\OpenCost;

use GlpiPlugin\Finops\Sangfor\ScpClient;

/**
 * Client en lecture seule de l'API /allocation d'OpenCost (projet de la CNCF, licence Apache 2.0).
 *
 * Sources officielles (consultées en décembre 2026, OpenCost v1.122.0) :
 * - documentation de l'API : https://opencost.io/docs/integrations/api (paramètres window, aggregate,
 *   step, includeIdle, shareIdle) et https://opencost.io/docs/integrations/api-examples (réponses) ;
 * - exemple complet de réponse : https://opencost.io/allocation-example-output.json ;
 * - route /allocation :
 *   https://github.com/opencost/opencost/blob/v1.122.0/pkg/cmd/costmodel/costmodel.go ;
 * - lecture des paramètres et réponse (ComputeAllocationHandler) :
 *   https://github.com/opencost/opencost/blob/v1.122.0/pkg/costmodel/aggregation.go ;
 * - champs d'une allocation :
 *   https://github.com/opencost/opencost/blob/v1.122.0/core/pkg/opencost/allocation_json.go et
 *   https://github.com/opencost/opencost/blob/v1.122.0/core/pkg/opencost/allocationprops.go.
 *
 * OpenCost ne demande pas d'authentification sur /allocation : le jeton facultatif (« Authorization:
 * Bearer ») sert au serveur mandataire placé devant lui. Seuls des GET partent, vers l'adresse réglée.
 */
final class OpenCostClient
{
    public const PATH = '/allocation';
    public const MAX_CALLS = 100;

    private int $calls = 0;

    public function __construct(
        private readonly OpenCostTransport $transport,
        private readonly string $baseUrl,
        private readonly string $token = '',
    ) {
        if ($baseUrl === '' || ScpClient::normalizeUrl($baseUrl) !== $baseUrl) {
            throw new OpenCostException(OpenCostException::R_CONFIG);
        }
    }

    /**
     * Un ensemble d'allocations par jour (UTC) entre $start inclus et $end exclu, par cluster,
     * namespace et contrôleur. Le coût inutilisé est toujours demandé à part (__idle__).
     *
     * @return list<array<mixed>>
     */
    public function dailyAllocations(string $start, string $end): array
    {
        if (++$this->calls > self::MAX_CALLS) {
            throw new OpenCostException(OpenCostException::R_TOO_MUCH);
        }
        $headers = ['Accept' => 'application/json'];
        if ($this->token !== '') {
            $headers['Authorization'] = 'Bearer ' . $this->token;
        }
        [$status, $body] = $this->transport->get($this->baseUrl . self::PATH . '?' . http_build_query([
            'window'      => $start . 'T00:00:00Z,' . $end . 'T00:00:00Z',
            'step'        => '1d',
            'aggregate'   => 'cluster,namespace,controllerKind,controller',
            'includeIdle' => 'true',
            'shareIdle'   => 'false',
        ]), $headers);
        if ($status !== 200) {
            throw new OpenCostException(match (true) {
                $status === 401, $status === 403 => OpenCostException::R_AUTH,
                $status === 404                  => OpenCostException::R_NOT_FOUND,
                $status === 429                  => OpenCostException::R_RATE,
                $status >= 500                   => OpenCostException::R_SERVER,
                default                          => OpenCostException::R_RESPONSE,
            }, 'HTTP ' . $status);
        }
        $json = json_decode($body, true, 64);
        if (
            !is_array($json) || ($json['code'] ?? 200) !== 200 || !array_key_exists('data', $json)
            || !is_array($json['data'] ?? []) || !array_is_list($json['data'] ?? [])
        ) {
            throw new OpenCostException(OpenCostException::R_RESPONSE);
        }

        // Un jour sans donnée est un objet vide ou null.
        return array_map(static fn (mixed $set): array => is_array($set) ? $set : [], $json['data'] ?? []);
    }
}
