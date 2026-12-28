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

use GlpiPlugin\Finops\Import\AwsCurFormat;
use GlpiPlugin\Finops\RecommendationMath;

/**
 * Lit toutes les pages de ListRecommendations et ramène chaque recommandation aux lignes communes
 * des recommandations FinOps (ProviderRecommendation::sync()).
 *
 * Champs lus (type Recommendation de la référence officielle,
 * https://docs.aws.amazon.com/aws-cost-management/latest/APIReference/API_CostOptimizationHub_Recommendation.html) :
 * recommendationId, accountId, region, resourceId, resourceArn, currentResourceType, actionType,
 * currentResourceSummary, recommendedResourceSummary, estimatedMonthlySavings, currencyCode,
 * implementationEffort, lastRefreshTimestamp (nombre de secondes, protocole awsJson1_0).
 * L'économie mensuelle estimée tient compte des remises du compte (Savings Plans, réservations) :
 * https://docs.aws.amazon.com/cost-management/latest/userguide/coh-estimated-monthly-savings.html
 *
 * Tout est lu avant d'écrire : la moindre erreur lève AwsException.
 */
final class CohRecommendationReader
{
    public const PROVIDER = AwsCurFormat::PROVIDER;

    public function __construct(private readonly CostOptimizationHubClient $client)
    {
    }

    /**
     * @return array{rows: list<array<string, mixed>>, rejected: int}
     */
    public function read(): array
    {
        $rows = [];
        $rejected = 0;
        $token = '';
        $seen = [];
        do {
            $answer = $this->client->listRecommendations($token);
            $items = $answer['items'] ?? [];
            if (!is_array($items) || ($items !== [] && !array_is_list($items))) {
                throw new AwsException(AwsException::R_RESPONSE, 'items');
            }
            foreach ($items as $item) {
                $row = is_array($item) ? self::row($item) : null;
                if ($row === null) {
                    $rejected++;
                    continue;
                }
                $rows[$row['external_id']] = $row;
            }
            $next = $answer['nextToken'] ?? '';
            $token = is_string($next) ? $next : '';
            // Un jeton déjà reçu bouclerait sans fin : réponse refusée.
            if ($token !== '' && isset($seen[$token])) {
                throw new AwsException(AwsException::R_RESPONSE, 'nextToken');
            }
            $seen[$token] = true;
        } while ($token !== '');

        return ['rows' => array_values($rows), 'rejected' => $rejected];
    }

    /**
     * Ligne commune d'une recommandation ; null sans identifiant.
     *
     * @param array<mixed> $item
     * @return array<string, mixed>|null
     */
    public static function row(array $item): ?array
    {
        $id = RecommendationMath::text($item['recommendationId'] ?? null, 512);
        if ($id === '') {
            return null;
        }
        $resourceId = RecommendationMath::text($item['resourceId'] ?? null);
        $arn = RecommendationMath::text($item['resourceArn'] ?? null);

        return [
            'external_id'     => $id,
            'provider'        => self::PROVIDER,
            'account'         => RecommendationMath::text($item['accountId'] ?? null, 64),
            'region'          => RecommendationMath::text($item['region'] ?? null, 64),
            'resource'        => $resourceId !== '' ? $resourceId : $arn,
            'resources'       => array_values(array_unique(array_filter([$resourceId, $arn]))),
            'resource_type'   => RecommendationMath::text($item['currentResourceType'] ?? null, 128),
            'action'          => RecommendationMath::text($item['actionType'] ?? null, 128),
            'summary'         => RecommendationMath::text($item['currentResourceSummary'] ?? null, 1000),
            'target'          => RecommendationMath::text($item['recommendedResourceSummary'] ?? null, 1000),
            'effort'          => RecommendationMath::text($item['implementationEffort'] ?? null, 32),
            'monthly_savings' => RecommendationMath::amount($item['estimatedMonthlySavings'] ?? null),
            'currency'        => RecommendationMath::currency($item['currencyCode'] ?? null),
            'provider_status' => '',
            'refreshed'       => RecommendationMath::timestamp($item['lastRefreshTimestamp'] ?? null),
        ];
    }
}
