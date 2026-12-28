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

use GlpiPlugin\Finops\Azure\AzureTransport;

/**
 * Faux Azure Advisor, bâti sur la documentation officielle de Microsoft, sans abonnement Azure. Le
 * jeton de Microsoft Entra ID est servi par le faux de Cost Management (FakeAzureCostManagement),
 * comme dans Azure où le même jeton d'Azure Resource Manager sert aux deux API.
 * - « Recommendations - List » (GET .../providers/Microsoft.Advisor/recommendations, paramètres
 *   api-version, $filter, $top, $skipToken ; réponse { value: ResourceRecommendationBase[],
 *   nextLink } ; exemple de nextLink avec « $skiptoken » ; corps d'erreur ArmErrorResponse
 *   { error: { code, message } }) :
 *   https://learn.microsoft.com/en-us/rest/api/advisor/recommendations/list
 * - extendedProperties.savingsAmount (économie mensuelle), annualSavingsAmount et savingsCurrency
 *   des recommandations de coût, lus par les requêtes de Microsoft :
 *   https://learn.microsoft.com/en-us/azure/advisor/resource-graph-samples et
 *   https://learn.microsoft.com/en-us/azure/advisor/advisor-azure-resource-graph
 * - erreurs AuthorizationFailed (403), SubscriptionNotFound (404), InvalidAuthenticationToken (401) :
 *   https://learn.microsoft.com/en-us/azure/cost-management-billing/costs/cost-management-error-codes et
 *   https://learn.microsoft.com/en-us/azure/azure-resource-manager/troubleshooting/common-deployment-errors
 *
 * Données fictives : $recommendations (par défaut deux recommandations de coût et une de sécurité,
 * que le filtre « Category eq 'Cost' » écarte), servies par pages de $pageSize.
 */
final class FakeAzureAdvisor implements AzureTransport
{
    public const SUBSCRIPTION = FakeAzureCostManagement::SUBSCRIPTION;
    public const VM = '/subscriptions/' . self::SUBSCRIPTION
        . '/resourceGroups/rg-finops/providers/Microsoft.Compute/virtualMachines/vm-finops';

    public FakeAzureCostManagement $login;

    /** @var list<array{method: string, url: string, headers: array<string, string>}> Appels à Advisor. */
    public array $requests = [];

    /** @var array{0: int, 1: array<string, string>, 2: string}|null Réponse imposée aux appels à Advisor. */
    public ?array $forced = null;

    /** @var list<array<string, mixed>> */
    public array $recommendations;

    public int $pageSize = 1;

    private string $token = '';

    public function __construct()
    {
        $this->login = new FakeAzureCostManagement();
        $this->recommendations = self::defaultRecommendations();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function defaultRecommendations(): array
    {
        $base = '/subscriptions/' . self::SUBSCRIPTION . '/resourceGroups/rg-finops/providers/';

        return [
            [
                // Casse différente de l'identifiant de la ressource importée : rattachée quand même.
                'id'         => strtoupper(self::VM) . '/providers/Microsoft.Advisor/recommendations/aaaa0000',
                'name'       => 'aaaa0000',
                'type'       => 'Microsoft.Advisor/recommendations',
                'properties' => [
                    'category'             => 'Cost',
                    'impact'               => 'High',
                    'impactedField'        => 'Microsoft.Compute/virtualMachines',
                    'impactedValue'        => 'vm-finops',
                    'recommendationTypeId' => 'e10b1381-5f0a-47ff-8c7b-37bd13d7c974',
                    'recommendationStatus' => 'New',
                    'lastRefreshed'        => '2026-12-20T22:24:43.3216408Z',
                    'lastUpdated'          => '2026-12-01T10:00:00Z',
                    'shortDescription'     => [
                        'problem'  => 'Right-size or shutdown underutilized virtual machines',
                        'solution' => 'Right-size or shutdown underutilized virtual machines',
                    ],
                    'resourceMetadata'     => ['resourceId' => strtoupper(self::VM)],
                    'extendedProperties'   => [
                        'savingsAmount'       => '62.4',
                        'annualSavingsAmount' => '748.8',
                        'savingsCurrency'     => 'EUR',
                        'region'              => 'francecentral',
                    ],
                ],
            ],
            [
                'id'         => $base . 'Microsoft.Compute/disks/disk-orphan'
                    . '/providers/Microsoft.Advisor/recommendations/bbbb1111',
                'name'       => 'bbbb1111',
                'type'       => 'Microsoft.Advisor/recommendations',
                'properties' => [
                    'category'             => 'Cost',
                    'impact'               => 'Medium',
                    'impactedField'        => 'Microsoft.Compute/disks',
                    'impactedValue'        => 'disk-orphan',
                    'recommendationStatus' => 'Postponed',
                    'lastUpdated'          => '2026-12-02T08:00:00Z',
                    'shortDescription'     => [
                        'problem'  => 'Delete unattached disks',
                        'solution' => 'Delete unattached disks',
                    ],
                    'resourceMetadata'     => ['resourceId' => $base . 'Microsoft.Compute/disks/disk-orphan'],
                    'extendedProperties'   => ['annualSavingsAmount' => '120', 'savingsCurrency' => 'EUR'],
                ],
            ],
            [
                'id'         => $base . 'Microsoft.Storage/storageAccounts/stfinops'
                    . '/providers/Microsoft.Advisor/recommendations/cccc2222',
                'name'       => 'cccc2222',
                'type'       => 'Microsoft.Advisor/recommendations',
                'properties' => [
                    'category'         => 'Security',
                    'impact'           => 'Medium',
                    'shortDescription' => ['problem' => 'Enable soft delete', 'solution' => 'Enable soft delete'],
                ],
            ],
        ];
    }

    public function send(string $method, string $url, array $headers, string $body, int $maxBytes): array
    {
        $parts = (array) parse_url($url);
        $host = (string) ($parts['host'] ?? '');
        if ($host === 'login.microsoftonline.com') {
            $answer = $this->login->send($method, $url, $headers, $body, $maxBytes);
            $decoded = json_decode($answer[2], true);
            if ($answer[0] === 200 && is_array($decoded)) {
                $this->token = (string) ($decoded['access_token'] ?? '');
            }

            return $answer;
        }
        $this->requests[] = ['method' => $method, 'url' => $url, 'headers' => $headers];
        if ($host !== 'management.azure.com') {
            return [404, [], ''];
        }
        if ($this->forced !== null) {
            return $this->forced;
        }
        if ($this->token === '' || ($headers['Authorization'] ?? '') !== 'Bearer ' . $this->token) {
            return FakeAzureCostManagement::error(401, 'InvalidAuthenticationToken');
        }
        parse_str((string) ($parts['query'] ?? ''), $query);
        if (($query['api-version'] ?? '') === '') {
            return FakeAzureCostManagement::error(400, 'MissingApiVersionParameter');
        }
        $pattern = '#^/subscriptions/([0-9a-f-]{36})/providers/Microsoft\.Advisor/recommendations$#';
        if ($method !== 'GET' || preg_match($pattern, (string) ($parts['path'] ?? ''), $m) !== 1) {
            return FakeAzureCostManagement::error(404, 'NotFound');
        }
        if ($m[1] === FakeAzureCostManagement::DENIED_SUBSCRIPTION) {
            return FakeAzureCostManagement::error(403, 'AuthorizationFailed');
        }
        if ($m[1] !== self::SUBSCRIPTION) {
            return FakeAzureCostManagement::error(404, 'SubscriptionNotFound');
        }
        $items = $this->recommendations;
        if (($query['$filter'] ?? '') === "Category eq 'Cost'") {
            $items = array_values(array_filter(
                $items,
                static fn (array $r): bool => ($r['properties']['category'] ?? '') === 'Cost'
            ));
        }
        $offset = (int) ($query['$skiptoken'] ?? 0);
        $answer = ['value' => array_slice($items, $offset, $this->pageSize)];
        if ($offset + $this->pageSize < count($items)) {
            $answer['nextLink'] = 'https://management.azure.com/subscriptions/' . self::SUBSCRIPTION
                . '/providers/Microsoft.Advisor/recommendations?' . http_build_query([
                    'api-version' => (string) $query['api-version'],
                    '$filter'     => (string) ($query['$filter'] ?? ''),
                    '$skiptoken'  => (string) ($offset + $this->pageSize),
                ], '', '&', PHP_QUERY_RFC3986);
        }

        return [200, ['content-type' => 'application/json'], (string) json_encode($answer)];
    }
}
