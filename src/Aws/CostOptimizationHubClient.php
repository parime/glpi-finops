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

namespace GlpiPlugin\Finops\Aws;

/**
 * Client en lecture seule d'AWS Cost Optimization Hub (issue #132) : seule l'opération
 * ListRecommendations est appelée, en POST signé SigV4, avec les mêmes clés que Cost Explorer et
 * un nombre d'appels borné par lecture. Aucune opération d'écriture (UpdateEnrollmentStatus,
 * UpdatePreferences) n'est jamais appelée.
 *
 * Sources officielles :
 * - adresse unique https://cost-optimization-hub.us-east-1.amazonaws.com :
 *   https://docs.aws.amazon.com/general/latest/gr/billing.html#billing-cost-optimization-hub ;
 * - requête et réponse de ListRecommendations (filter, includeAllRecommendations, maxResults de 0 à
 *   1000, nextToken ; items[], nextToken) et erreurs (AccessDeniedException, ThrottlingException et
 *   ValidationException en HTTP 400, InternalServerException en HTTP 500) :
 *   https://docs.aws.amazon.com/aws-cost-management/latest/APIReference/
 *   API_CostOptimizationHub_ListRecommendations.html ;
 * - protocole awsJson1_0 (Content-Type application/x-amz-json-1.0, X-Amz-Target
 *   CostOptimizationHubService.ListRecommendations, nom de signature « cost-optimization-hub ») :
 *   métadonnées du modèle publié par AWS (jsonVersion, targetPrefix, signingName),
 *   https://github.com/boto/botocore/blob/develop/botocore/data/cost-optimization-hub/2022-07-26/service-2.json
 *   et https://smithy.io/2.0/aws/protocols/aws-json-1_0-protocol.html ;
 * - service sans frais supplémentaires :
 *   https://aws.amazon.com/about-aws/whats-new/2023/11/cost-optimization-hub ;
 * - activation préalable du service (opt-in) dans la console :
 *   https://docs.aws.amazon.com/cost-management/latest/userguide/coh-getting-started.html
 */
final class CostOptimizationHubClient
{
    public const ENDPOINT = 'https://cost-optimization-hub.us-east-1.amazonaws.com/';
    public const REGION = 'us-east-1';
    public const SERVICE = 'cost-optimization-hub';
    public const TARGET = 'CostOptimizationHubService.ListRecommendations';
    public const CONTENT_TYPE = 'application/x-amz-json-1.0';
    /** Recommandations par page : maximum documenté de maxResults. */
    public const PAGE_SIZE = 1000;

    private int $calls = 0;
    /** @var \Closure(): int */
    private \Closure $clock;

    public function __construct(
        private readonly CeTransport $transport,
        private readonly string $accessKeyId,
        private readonly string $secretAccessKey,
        private readonly int $maxCalls,
        ?\Closure $clock = null
    ) {
        if (
            preg_match(CostExplorerClient::ACCESS_KEY_PATTERN, $accessKeyId) !== 1
            || preg_match(CostExplorerClient::SECRET_PATTERN, $secretAccessKey) !== 1
        ) {
            throw new AwsException(AwsException::R_KEYS);
        }
        $this->clock = $clock ?? static fn (): int => time();
    }

    /** Appels déjà faits par ce client. */
    public function calls(): int
    {
        return $this->calls;
    }

    /**
     * Une page de ListRecommendations ; renvoie la réponse JSON décodée (objet).
     *
     * @return array<string, mixed>
     */
    public function listRecommendations(string $nextToken = ''): array
    {
        if ($this->calls >= $this->maxCalls) {
            throw new AwsException(AwsException::R_TOO_MUCH);
        }
        $this->calls++;
        $request = ['includeAllRecommendations' => false, 'maxResults' => self::PAGE_SIZE];
        if ($nextToken !== '') {
            $request['nextToken'] = $nextToken;
        }
        $body = (string) json_encode($request, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $headers = [
            'Content-Type' => self::CONTENT_TYPE,
            'X-Amz-Target' => self::TARGET,
        ];
        $headers += SigV4::sign(
            'POST',
            self::ENDPOINT,
            $headers,
            $body,
            $this->accessKeyId,
            $this->secretAccessKey,
            self::REGION,
            self::SERVICE,
            ($this->clock)()
        );
        [$status, $answer] = $this->transport->post(self::ENDPOINT, $headers, $body);
        try {
            $decoded = json_decode($answer, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $decoded = null;
        }
        if ($status < 200 || $status >= 300) {
            $type = is_array($decoded) ? AwsException::errorType((string) ($decoded['__type'] ?? '')) : '';
            $error = AwsException::fromResponse($status, $type);
            // Droit refusé : le message parle de Cost Optimization Hub, pas de Cost Explorer.
            throw $error->reason === AwsException::R_DENIED
                ? new AwsException(AwsException::R_COH_DENIED, 'HTTP ' . $status . ' ' . $type)
                : $error;
        }
        if (!is_array($decoded) || ($decoded !== [] && array_is_list($decoded))) {
            throw new AwsException(AwsException::R_RESPONSE, 'HTTP ' . $status);
        }

        return $decoded;
    }
}
