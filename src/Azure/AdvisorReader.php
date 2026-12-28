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

namespace GlpiPlugin\Finops\Azure;

use GlpiPlugin\Finops\Import\AzureCostFormat;
use GlpiPlugin\Finops\RecommendationMath;

/**
 * Lit les recommandations de coût d'Azure Advisor (toutes les pages, par « nextLink ») et les
 * ramène aux lignes communes des recommandations FinOps (ProviderRecommendation::sync()).
 *
 * Champs lus (ResourceRecommendationBase de la référence officielle,
 * https://learn.microsoft.com/en-us/rest/api/advisor/recommendations/list) : id, name,
 * properties.category, impact, impactedField, impactedValue, recommendationTypeId,
 * recommendationStatus (New, Postponed, Dismissed, Completed), lastRefreshed, lastUpdated,
 * shortDescription.problem et solution, resourceMetadata.resourceId, extendedProperties.
 *
 * Montants : extendedProperties.savingsAmount (économie mensuelle) et savingsCurrency, lus par la
 * requête « Potential cost savings from recommendations » de Microsoft, qui calcule l'économie
 * mensuelle (https://learn.microsoft.com/en-us/azure/advisor/resource-graph-samples) ; à défaut,
 * extendedProperties.annualSavingsAmount divisé par douze
 * (https://learn.microsoft.com/en-us/azure/advisor/advisor-azure-resource-graph, requête « Active
 * cost recommendations »). Les deux requêtes convertissent ces valeurs (todouble, toreal) : un
 * nombre écrit en texte est accepté.
 *
 * Tout est lu avant d'écrire : la moindre erreur lève AzureException.
 */
final class AdvisorReader
{
    public const PROVIDER = AzureCostFormat::PROVIDER;
    public const CATEGORY = 'Cost';

    public function __construct(private readonly CostDetailsClient $client, private readonly string $subscriptionId)
    {
    }

    /**
     * @return array{rows: list<array<string, mixed>>, rejected: int}
     */
    public function read(): array
    {
        $rows = [];
        $rejected = 0;
        $url = $this->client->advisorUrl();
        $seen = [];
        while ($url !== '') {
            $seen[$url] = true;
            $answer = $this->client->advisorPage($url);
            $values = $answer['value'] ?? [];
            if (!is_array($values) || ($values !== [] && !array_is_list($values))) {
                throw new AzureException(AzureException::R_RESPONSE, 'value');
            }
            foreach ($values as $value) {
                $row = is_array($value) ? self::row($value, $this->subscriptionId) : null;
                if ($row === null) {
                    $rejected++;
                    continue;
                }
                $rows[$row['external_id']] = $row;
            }
            $next = $answer['nextLink'] ?? '';
            $url = is_string($next) ? $next : '';
            if ($url !== '' && isset($seen[$url])) {
                throw new AzureException(AzureException::R_RESPONSE, 'nextLink');
            }
        }

        return ['rows' => array_values($rows), 'rejected' => $rejected];
    }

    /**
     * Ligne commune d'une recommandation de coût ; null sans identifiant ou hors catégorie Cost.
     *
     * @param array<mixed> $value
     * @return array<string, mixed>|null
     */
    public static function row(array $value, string $subscriptionId): ?array
    {
        $id = RecommendationMath::text($value['id'] ?? null, 1024);
        $properties = $value['properties'] ?? null;
        if ($id === '' || !is_array($properties) || ($properties['category'] ?? '') !== self::CATEGORY) {
            return null;
        }
        $metadata = is_array($properties['resourceMetadata'] ?? null) ? $properties['resourceMetadata'] : [];
        $short = is_array($properties['shortDescription'] ?? null) ? $properties['shortDescription'] : [];
        $extended = is_array($properties['extendedProperties'] ?? null) ? $properties['extendedProperties'] : [];
        $resourceId = RecommendationMath::text($metadata['resourceId'] ?? null);
        $savings = RecommendationMath::amount($extended['savingsAmount'] ?? null);
        if ($savings === '') {
            $savings = RecommendationMath::monthlyFromAnnual($extended['annualSavingsAmount'] ?? null);
        }
        $refreshed = RecommendationMath::timestamp($properties['lastRefreshed'] ?? null);

        return [
            'external_id'     => $id,
            'provider'        => self::PROVIDER,
            'account'         => strtolower($subscriptionId),
            'region'          => RecommendationMath::text($extended['region'] ?? null, 64),
            'resource'        => $resourceId !== ''
                ? $resourceId
                : RecommendationMath::text($properties['impactedValue'] ?? null),
            'resources'       => $resourceId !== '' ? [$resourceId] : [],
            'resource_type'   => RecommendationMath::text($properties['impactedField'] ?? null, 128),
            'action'          => RecommendationMath::text($properties['recommendationTypeId'] ?? null, 128),
            'summary'         => RecommendationMath::text($short['problem'] ?? null, 1000),
            'target'          => RecommendationMath::text($short['solution'] ?? null, 1000),
            'effort'          => RecommendationMath::text($properties['impact'] ?? null, 32),
            'monthly_savings' => $savings,
            'currency'        => RecommendationMath::currency($extended['savingsCurrency'] ?? null),
            'provider_status' => RecommendationMath::text($properties['recommendationStatus'] ?? null, 32),
            'refreshed'       => $refreshed !== ''
                ? $refreshed
                : RecommendationMath::timestamp($properties['lastUpdated'] ?? null),
        ];
    }
}
