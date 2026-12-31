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
 * Fausse API des prix publics d'Azure, bâtie sur la documentation officielle (paramètres currencyCode et $filter,
 * enveloppe Items / NextPageLink, champs et types) :
 * https://learn.microsoft.com/en-us/rest/api/cost-management/retail-prices/azure-retail-prices
 * L'unité « 1/Month », absente de cette page, est celle que l'API publique rend pour un disque géré. Prix fictifs.
 */
final class FakeRetailPrices implements AzureTransport
{
    /** @var list<array{method: string, url: string, headers: array<string, string>, body: string}> */
    public array $requests = [];

    /** @var array{0: int, 1: string}|null Code et corps imposés. */
    public ?array $forced = null;

    /** @var list<array<string, mixed>> */
    public array $items;

    public function __construct()
    {
        $this->items = [
            self::item(['meterName' => 'D2s v5', 'retailPrice' => 0.1]),
            self::item(['meterName' => 'D2s v5 Spot', 'retailPrice' => 0.02, 'meterId' => 'spot']),
            self::item(['meterName' => 'D2s v5', 'type' => 'Reservation', 'retailPrice' => 600.0,
                'reservationTerm' => '1 Year', 'meterId' => 'reservation']),
            self::item(['meterName' => 'D2s v5', 'type' => 'DevTestConsumption', 'meterId' => 'devtest']),
            self::item(['meterName' => 'D2s v5', 'isPrimaryMeterRegion' => false, 'meterId' => 'secondary']),
        ];
    }

    /**
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    public static function item(array $values): array
    {
        return $values + [
            'currencyCode'         => 'EUR',
            'tierMinimumUnits'     => 0.0,
            'retailPrice'          => 0.1,
            'unitPrice'            => 0.1,
            'armRegionName'        => 'westeurope',
            'location'             => 'EU West',
            'effectiveStartDate'   => '2026-01-01T00:00:00Z',
            'meterId'              => 'on-demand',
            'productName'          => 'Virtual Machines Dsv5 Series',
            'skuName'              => 'D2s v5',
            'serviceName'          => 'Virtual Machines',
            'serviceFamily'        => 'Compute',
            'unitOfMeasure'        => '1 Hour',
            'type'                 => 'Consumption',
            'isPrimaryMeterRegion' => true,
            'armSkuName'           => 'Standard_D2s_v5',
        ];
    }

    public function send(string $method, string $url, array $headers, string $body, int $maxBytes): array
    {
        $this->requests[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body];
        if ($this->forced !== null) {
            return [$this->forced[0], [], substr($this->forced[1], 0, $maxBytes + 1)];
        }
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $found = array_values(array_filter($this->items, static fn (array $item): bool => str_contains(
            (string) ($query['$filter'] ?? ''),
            "armRegionName eq '" . $item['armRegionName'] . "' and armSkuName eq '" . $item['armSkuName'] . "'"
        )));

        return [200, [], (string) json_encode([
            'BillingCurrency' => 'EUR', 'CustomerEntityId' => 'Default', 'CustomerEntityType' => 'Retail',
            'Items' => $found, 'NextPageLink' => null, 'Count' => count($found),
        ])];
    }
}
