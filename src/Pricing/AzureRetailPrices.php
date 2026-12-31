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

namespace GlpiPlugin\Finops\Pricing;

use GlpiPlugin\Finops\Azure\AzureException;
use GlpiPlugin\Finops\Azure\AzureTransport;
use GlpiPlugin\Finops\EstimateMath;
use GlpiPlugin\Finops\Import\CsvCostParser;
use GlpiPlugin\Finops\RecommendationMath;

/**
 * Prix publics d'Azure (issue #170), API « Azure Retail Prices », sans authentification :
 * https://learn.microsoft.com/en-us/rest/api/cost-management/retail-prices/azure-retail-prices
 *
 * Un seul appel par lecture, vers un hôte fixe, avec la région, la taille et la devise seulement. Les pages suivantes
 * (NextPageLink) ne sont pas lues : une région et une taille tiennent dans une page de 1 000 prix. Sont gardés les
 * prix à la demande (type « Consumption ») du compteur principal (isPrimaryMeterRegion).
 *
 * Unités : la documentation ne donne que « 1 Hour » en exemple ; l'API rend aussi « 1/Month » ou « 1 GB/Month ». Tout
 * autre texte, et tout prix par tranches (tierMinimumUnits), est montré sans pouvoir être repris : rien n'est deviné.
 *
 * @phpstan-type Offer array{key: string, product: string, sku: string, meter: string, unit: string, price: float,
 *     currency: string, price_unit: string, tiered: bool, since: string}
 */
final class AzureRetailPrices
{
    public const ENDPOINT = 'https://prices.azure.com/api/retail/prices';
    public const MAX_BYTES = 2097152;
    public const TIMEOUT = 15;
    public const MAX_OFFERS = 100;

    public function __construct(private readonly AzureTransport $transport)
    {
    }

    /**
     * Région, taille (armSkuName) et devise nettoyées. La taille garde sa casse, dont l'API peut tenir compte.
     *
     * @return array{region: string, sku: string, currency: string}
     * @throws PriceException
     */
    public static function query(mixed $region, mixed $sku, mixed $currency): array
    {
        $region = is_string($region) ? strtolower(trim($region)) : '';
        $sku = is_string($sku) ? trim($sku) : '';
        $currency = RecommendationMath::currency($currency);
        if (
            preg_match('/^[a-z0-9]{2,40}$/D', $region) !== 1 || preg_match('/^[A-Za-z0-9_.-]{2,100}$/D', $sku) !== 1
            || $currency === ''
        ) {
            throw new PriceException(PriceException::R_QUERY);
        }

        return ['region' => $region, 'sku' => $sku, 'currency' => $currency];
    }

    /**
     * @param array{region: string, sku: string, currency: string} $query
     */
    public static function url(array $query): string
    {
        return self::ENDPOINT . '?' . http_build_query([
            'currencyCode' => "'" . $query['currency'] . "'",
            '$filter'      => "armRegionName eq '" . $query['region'] . "' and armSkuName eq '" . $query['sku']
                . "' and priceType eq 'Consumption'",
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * @param array{region: string, sku: string, currency: string} $query
     * @return list<Offer> Vide : Azure ne publie aucun prix pour cette demande.
     * @throws PriceException
     */
    public function read(array $query): array
    {
        try {
            [$status, , $body] = $this->transport->send(
                'GET',
                self::url($query),
                ['Accept' => 'application/json'],
                '',
                self::MAX_BYTES
            );
        } catch (AzureException $e) {
            throw new PriceException($e->reason === AzureException::R_URL_NOT_ALLOWED
                ? PriceException::R_URL_NOT_ALLOWED : PriceException::R_NETWORK);
        }
        if ($status !== 200) {
            throw new PriceException(match (true) {
                $status === 429 => PriceException::R_RATE,
                $status >= 500  => PriceException::R_SERVER,
                default         => PriceException::R_RESPONSE,
            });
        }
        if (strlen($body) > self::MAX_BYTES) {
            throw new PriceException(PriceException::R_TOO_LARGE);
        }
        $data = json_decode($body, true, 16);
        if (!is_array($data) || !is_array($data['Items'] ?? null)) {
            throw new PriceException(PriceException::R_RESPONSE);
        }

        return self::offers($data['Items']);
    }

    /**
     * @param array<mixed> $items
     * @return list<Offer>
     */
    private static function offers(array $items): array
    {
        $tiers = [];
        foreach ($items as $item) {
            if (is_array($item) && (float) self::number($item['tierMinimumUnits'] ?? 0) > 0) {
                $tiers[self::text($item, 'meterId')] = true;
            }
        }
        $offers = [];
        foreach ($items as $item) {
            $price = is_array($item) ? self::number($item['retailPrice'] ?? null) : null;
            $currency = is_array($item) ? RecommendationMath::currency($item['currencyCode'] ?? '') : '';
            if (
                $price === null || $price < 0 || $currency === '' || ($item['type'] ?? '') !== 'Consumption'
                || ($item['isPrimaryMeterRegion'] ?? true) === false
            ) {
                continue;
            }
            $offer = [
                'product'    => self::text($item, 'productName'),
                'sku'        => self::text($item, 'skuName'),
                'meter'      => self::text($item, 'meterName'),
                'unit'       => self::text($item, 'unitOfMeasure'),
                'price'      => $price,
                'currency'   => $currency,
                'price_unit' => self::priceUnit(self::text($item, 'unitOfMeasure')),
                'tiered'     => isset($tiers[self::text($item, 'meterId')]),
                'since'      => substr(self::text($item, 'effectiveStartDate'), 0, 10),
            ];
            $key = substr(hash('sha256', serialize($offer)), 0, 16);
            $offers[$key] = ['key' => $key] + $offer;
        }
        usort($offers, static fn (array $a, array $b): int => [$a['product'], $a['meter'], $a['price']]
            <=> [$b['product'], $b['meter'], $b['price']]);

        return array_slice($offers, 0, self::MAX_OFFERS);
    }

    /** « hour », « month », ou vide si le plugin ne sait pas compter cette unité. */
    private static function priceUnit(string $unit): string
    {
        return match (true) {
            $unit === '1 Hour'                                   => EstimateMath::UNIT_HOUR,
            preg_match('#^1(?: [A-Za-z]+)?/Month$#D', $unit) === 1 => EstimateMath::UNIT_MONTH,
            default                                              => '',
        };
    }

    private static function number(mixed $value): ?float
    {
        return is_int($value) || is_float($value) ? (float) $value : null;
    }

    /**
     * @param array<mixed> $item
     */
    private static function text(array $item, string $key): string
    {
        return is_string($item[$key] ?? null) ? CsvCostParser::clean($item[$key]) : '';
    }
}
