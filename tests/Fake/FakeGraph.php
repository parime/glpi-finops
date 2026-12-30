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
 * Faux Microsoft Graph, bâti sur la documentation officielle de Microsoft, sans locataire réel. Le
 * jeton est servi par le faux de Microsoft Entra ID (FakeAzureCostManagement), pour la portée
 * « https://graph.microsoft.com/.default » : https://learn.microsoft.com/en-us/graph/auth-v2-service.
 * - GET /v1.0/subscribedSkus : réponse { "@odata.context", value: subscribedSku[] }, objets repris de
 *   l'exemple de https://learn.microsoft.com/en-us/graph/api/subscribedsku-list (nombres adaptés) ;
 *   permission d'application LicenseAssignment.Read.All ;
 * - GET /v1.0/users?$filter=accountEnabled eq false&$select=...&$top=... : pages liées par
 *   « @odata.nextLink » (https://learn.microsoft.com/en-us/graph/paging), 999 comptes par page au plus
 *   (https://learn.microsoft.com/en-us/graph/api/user-list) ; permission User.Read.All ;
 * - erreurs { error: { code, message } } : https://learn.microsoft.com/en-us/graph/errors ; code
 *   Authorization_RequestDenied (403) :
 *   https://learn.microsoft.com/en-us/troubleshoot/entra/entra-id/app-integration/troubleshoot-authorization-requestdenied-graph-api.
 *
 * Seules les propriétés demandées par $select sont rendues. Comptes fictifs.
 */
final class FakeGraph implements AzureTransport
{
    public const E3 = '05e9a617-0261-4cee-bb44-138d3ef5d965';
    public const POWER_BI = 'f8a1db68-be16-40ed-86d5-cb42ce701560';
    public const CRM = 'd17b27af-3f49-4822-99f9-56a661538792';
    public const COMPANY = '11111111-2222-3333-4444-555555555555';

    public FakeAzureCostManagement $login;

    /** @var list<string> Adresses appelées sur Microsoft Graph. */
    public array $urls = [];

    /** @var list<string> Permissions d'application accordées. */
    public array $permissions = ['LicenseAssignment.Read.All', 'User.Read.All'];

    /** @var array{0: int, 1: array<string, string>, 2: string}|null Réponse imposée aux abonnements. */
    public ?array $forced = null;

    /** @var array{0: int, 1: array<string, string>, 2: string}|null Réponse imposée aux comptes. */
    public ?array $forcedUsers = null;

    /** @var list<array<string, mixed>> */
    public array $skus;

    /** @var list<array<string, mixed>> */
    public array $users;

    public int $pageSize = 2;

    private string $token = '';

    public function __construct()
    {
        $this->login = new FakeAzureCostManagement();
        $this->login->scope = 'https://graph.microsoft.com/.default';
        $this->skus = [
            self::sku(self::E3, 'SPE_E3', 100, 88),
            self::sku(self::POWER_BI, 'POWER_BI_PRO', 20, 20, ['warning' => 5]),
            self::sku(self::CRM, 'CRMSTANDARD', 0, 14, ['suspended' => 25], 'Suspended'),
            self::sku(self::COMPANY, 'TENANT_WIDE', 1, 0, [], 'Enabled', 'Company'),
        ];
        $this->users = [
            self::user(true, [self::E3]),
            self::user(false, [self::E3, self::POWER_BI]),
            self::user(false, [self::E3]),
            self::user(false, []),
            self::user(false, [self::E3]),
        ];
    }

    /**
     * @param array<string, int> $units
     * @return array<string, mixed>
     */
    public static function sku(
        string $id,
        string $part,
        int $enabled,
        int $consumed,
        array $units = [],
        string $status = 'Enabled',
        string $target = 'User'
    ): array {
        return [
            'accountName'      => 'Sample account One',
            'accountId'        => 'f97aeefc-af85-414d-8ae4-b457f90efc40',
            'appliesTo'        => $target,
            'capabilityStatus' => $status,
            'consumedUnits'    => $consumed,
            'id'               => '48a80680-7326-48cd-9935-b556b81d3a4e_' . $id,
            'prepaidUnits'     => $units + ['enabled' => $enabled, 'lockedOut' => 0, 'suspended' => 0, 'warning' => 0],
            'servicePlans'     => [],
            'skuId'            => $id,
            'skuPartNumber'    => $part,
            'subscriptionIds'  => ['43d26afe-cb98-48b9-acc4-ae3ef2ac6c51'],
        ];
    }

    /**
     * @param list<string> $skus
     * @return array<string, mixed>
     */
    public static function user(bool $enabled, array $skus): array
    {
        return [
            'id'               => 'cb4954e8-467f-4a6d-a8c8-28b9034fadbc',
            'displayName'      => 'Personne Fictive',
            'mail'             => 'personne.fictive@contoso.com',
            'accountEnabled'   => $enabled,
            'assignedLicenses' => array_map(
                static fn (string $id): array => ['disabledPlans' => [], 'skuId' => $id],
                $skus
            ),
        ];
    }

    public function send(string $method, string $url, array $headers, string $body, int $maxBytes): array
    {
        $parts = (array) parse_url($url);
        if (($parts['host'] ?? '') === 'login.microsoftonline.com') {
            $answer = $this->login->send($method, $url, $headers, $body, $maxBytes);
            $this->token = (string) (((array) json_decode($answer[2], true))['access_token'] ?? '');

            return $answer;
        }
        $this->urls[] = $url;
        if (($parts['host'] ?? '') !== 'graph.microsoft.com' || $method !== 'GET') {
            return [404, [], ''];
        }
        if ($this->token === '' || ($headers['Authorization'] ?? '') !== 'Bearer ' . $this->token) {
            return FakeAzureCostManagement::error(401, 'InvalidAuthenticationToken');
        }
        parse_str((string) ($parts['query'] ?? ''), $query);

        return match ($parts['path'] ?? '') {
            '/v1.0/subscribedSkus' => $this->forced ?? $this->collection(
                'LicenseAssignment.Read.All',
                $this->skus,
                $query,
                count($this->skus)
            ),
            '/v1.0/users'          => $this->forcedUsers ?? $this->users($query),
            default                => FakeAzureCostManagement::error(404, 'Request_ResourceNotFound'),
        };
    }

    /**
     * @param array<mixed> $query
     * @return array{0: int, 1: array<string, string>, 2: string}
     */
    private function users(array $query): array
    {
        $users = $this->users;
        if (($query['$filter'] ?? '') === 'accountEnabled eq false') {
            $users = array_values(array_filter($users, static fn (array $u): bool => $u['accountEnabled'] === false));
        }

        return $this->collection('User.Read.All', $users, $query, min($this->pageSize, (int) ($query['$top'] ?? 100)));
    }

    /**
     * @param list<array<string, mixed>> $items
     * @param array<mixed> $query
     * @return array{0: int, 1: array<string, string>, 2: string}
     */
    private function collection(string $permission, array $items, array $query, int $size): array
    {
        if (!in_array($permission, $this->permissions, true)) {
            return FakeAzureCostManagement::error(403, 'Authorization_RequestDenied');
        }
        $fields = array_flip(explode(',', (string) ($query['$select'] ?? '')));
        $offset = (int) ($query['$skiptoken'] ?? 0);
        $answer = ['value' => array_map(
            static fn (array $item): array => array_intersect_key($item, $fields),
            array_slice($items, $offset, $size)
        )];
        if ($size > 0 && $offset + $size < count($items)) {
            $answer['@odata.nextLink'] = 'https://graph.microsoft.com/v1.0/users?' . http_build_query(
                ['$skiptoken' => (string) ($offset + $size)] + $query,
                '',
                '&',
                PHP_QUERY_RFC3986
            );
        }

        return [200, ['content-type' => 'application/json'], (string) json_encode($answer)];
    }
}
