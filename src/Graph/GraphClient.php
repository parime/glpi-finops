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

namespace GlpiPlugin\Finops\Graph;

use GlpiPlugin\Finops\Azure\AzureException;
use GlpiPlugin\Finops\Azure\EntraClient;

/**
 * Client en lecture seule de Microsoft Graph (issue #172), avec une application de Microsoft Entra ID.
 * Deux lectures seulement, en GET :
 * - abonnements du locataire, permission d'application LicenseAssignment.Read.All (la moins élevée) :
 *   https://learn.microsoft.com/en-us/graph/api/subscribedsku-list ;
 * - facultatif, licences des comptes désactivés, permission d'application User.Read.All (la moins
 *   élevée) : https://learn.microsoft.com/en-us/graph/api/user-list ; filtre « accountEnabled eq
 *   false » : https://learn.microsoft.com/en-us/graph/aad-advanced-queries.
 *
 * Portée du jeton « https://graph.microsoft.com/.default » :
 * https://learn.microsoft.com/en-us/graph/auth-v2-service ; pages suivantes par « @odata.nextLink » :
 * https://learn.microsoft.com/en-us/graph/paging.
 *
 * Seuls deux hôtes sont appelés : login.microsoftonline.com (jeton) et graph.microsoft.com (service
 * mondial de Microsoft ; les nuages nationaux ont d'autres hôtes et ne sont pas pris en charge).
 */
final class GraphClient extends EntraClient
{
    public const HOST = 'graph.microsoft.com';
    public const SCOPE = 'https://graph.microsoft.com/.default';

    public const PATH_SKUS = '/v1.0/subscribedSkus';
    public const PATH_USERS = '/v1.0/users';

    /** Propriétés demandées : jamais le nom des services, ni celui du compte. */
    private const SKU_FIELDS = 'skuId,skuPartNumber,appliesTo,capabilityStatus,consumedUnits,prepaidUnits';
    /** Ni nom, ni adresse : seulement l'état du compte et ses licences, pour compter. */
    private const USER_FIELDS = 'accountEnabled,assignedLicenses';
    /** Taille de page maximale de la liste des utilisateurs. */
    public const PAGE_SIZE = 999;

    /** Une page de 999 comptes avec leurs plans désactivés peut dépasser 1 Mo. */
    private const PAGE_MAX_BYTES = 16777216;

    protected function scope(): string
    {
        return self::SCOPE;
    }

    /**
     * Abonnements commerciaux du locataire (objets subscribedSku).
     *
     * @return iterable<mixed>
     */
    public function subscribedSkus(): iterable
    {
        return $this->items(self::PATH_SKUS, ['$select' => self::SKU_FIELDS]);
    }

    /**
     * Comptes désactivés, réduits à leur état et à leurs licences.
     *
     * @return iterable<mixed>
     */
    public function disabledUsers(int $pageSize = self::PAGE_SIZE): iterable
    {
        return $this->items(self::PATH_USERS, [
            '$filter' => 'accountEnabled eq false',
            '$select' => self::USER_FIELDS,
            '$top'    => (string) $pageSize,
        ]);
    }

    /**
     * Objets d'une collection, page après page.
     *
     * @param array<string, string> $query
     * @return iterable<mixed>
     */
    private function items(string $path, array $query): iterable
    {
        $url = 'https://' . self::HOST . $path . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        while ($url !== '') {
            $page = $this->getJson($url, self::PAGE_MAX_BYTES);
            $value = $page['value'] ?? null;
            if (!is_array($value) || !array_is_list($value)) {
                throw new AzureException(AzureException::R_RESPONSE, 'value');
            }
            yield from $value;
            $url = $page['@odata.nextLink'] ?? '';
            if (!is_string($url) || ($url !== '' && !self::isPageUrl($url, $path))) {
                throw new AzureException(AzureException::R_RESPONSE, 'nextLink');
            }
        }
    }

    /** Page suivante acceptée : HTTPS, graph.microsoft.com, même collection, sans port ni identifiants. */
    public static function isPageUrl(string $url, string $path): bool
    {
        $parts = parse_url($url);

        return is_array($parts)
            && ($parts['scheme'] ?? '') === 'https'
            && strtolower($parts['host'] ?? '') === self::HOST
            && !isset($parts['port'])
            && !isset($parts['user'])
            && strcasecmp($parts['path'] ?? '', $path) === 0
            && strlen($url) <= 8192;
    }
}
