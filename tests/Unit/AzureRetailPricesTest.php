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

namespace GlpiPlugin\Finops\Tests\Unit;

use GlpiPlugin\Finops\Azure\AzureException;
use GlpiPlugin\Finops\Azure\AzureTransport;
use GlpiPlugin\Finops\Pricing\AzureRetailPrices;
use GlpiPlugin\Finops\Pricing\PriceException;
use GlpiPlugin\Finops\Tests\Fake\FakeRetailPrices;
use PHPUnit\Framework\TestCase;

/** Prix publics d'Azure, contre le faux serveur bâti sur la documentation de Microsoft. */
final class AzureRetailPricesTest extends TestCase
{
    private const QUERY = ['region' => 'westeurope', 'sku' => 'Standard_D2s_v5', 'currency' => 'EUR'];

    private static function reason(callable $call): string
    {
        try {
            $call();
        } catch (PriceException $e) {
            self::assertNotSame('', $e->label());

            return $e->reason;
        }
        self::fail('PriceException attendue');
    }

    public function testOnlyTheRegionTheSizeAndTheCurrencyLeaveInOneCall(): void
    {
        $fake = new FakeRetailPrices();
        $offers = (new AzureRetailPrices($fake))->read(self::QUERY);

        $this->assertCount(1, $fake->requests);
        $request = $fake->requests[0];
        $this->assertSame(['GET', '', ['Accept' => 'application/json']], [
            $request['method'], $request['body'], $request['headers'],
        ]);
        $this->assertStringStartsWith('https://prices.azure.com/api/retail/prices?', $request['url']);
        parse_str((string) parse_url($request['url'], PHP_URL_QUERY), $query);
        $this->assertSame([
            'currencyCode' => "'EUR'",
            '$filter'      => "armRegionName eq 'westeurope' and armSkuName eq 'Standard_D2s_v5' "
                . "and priceType eq 'Consumption'",
        ], $query);
        // Ni réservation, ni tarif de développement, ni compteur secondaire.
        $this->assertSame(['D2s v5', 'D2s v5 Spot'], array_column($offers, 'meter'));
        $this->assertSame([0.1, 0.02], array_column($offers, 'price'));
        $this->assertSame(['hour', 'hour'], array_column($offers, 'price_unit'));
        $this->assertSame('2026-01-01', $offers[0]['since']);
        $this->assertCount(2, array_unique(array_column($offers, 'key')));
    }

    public function testUnitsAndTiersThatCannotBeCountedAreNotGuessed(): void
    {
        $fake = new FakeRetailPrices();
        $fake->items = [
            FakeRetailPrices::item(['meterName' => 'a', 'unitOfMeasure' => '1/Month', 'meterId' => 'a']),
            FakeRetailPrices::item(['meterName' => 'b', 'unitOfMeasure' => '1 GB/Month', 'meterId' => 'b']),
            FakeRetailPrices::item(['meterName' => 'c', 'unitOfMeasure' => '10K', 'meterId' => 'c']),
            FakeRetailPrices::item(['meterName' => 'd', 'meterId' => 'd']),
            FakeRetailPrices::item(['meterName' => 'd', 'meterId' => 'd', 'tierMinimumUnits' => 100.0,
                'retailPrice' => 0.2]),
            FakeRetailPrices::item(['meterName' => 'e', 'retailPrice' => 'gratuit']),
            FakeRetailPrices::item(['meterName' => 'f', 'retailPrice' => -1]),
        ];
        $offers = (new AzureRetailPrices($fake))->read(self::QUERY);
        $this->assertSame(['month', 'month', '', 'hour', 'hour'], array_column($offers, 'price_unit'));
        $this->assertSame([false, false, false, true, true], array_column($offers, 'tiered'));
    }

    public function testNothingFoundIsAnEmptyListAndNotAPrice(): void
    {
        $query = ['sku' => 'standard_inconnu'] + self::QUERY;
        $this->assertSame([], (new AzureRetailPrices(new FakeRetailPrices()))->read($query));
    }

    public function testTheSearchIsValidatedBeforeAnyCall(): void
    {
        $this->assertSame(
            self::QUERY,
            AzureRetailPrices::query(' WestEurope ', ' Standard_D2s_v5 ', 'eur')
        );
        $bad = [
            ["westeurope' or 1 eq 1", 'Standard_D2s_v5', 'EUR'], ['westeurope', "x' or serviceName eq 'y", 'EUR'],
            ['westeurope', 'Standard_D2s_v5', 'euro'], ['', 'Standard_D2s_v5', 'EUR'], [['x'], null, 'EUR'],
        ];
        foreach ($bad as $input) {
            $this->assertSame(
                PriceException::R_QUERY,
                self::reason(static fn (): array => AzureRetailPrices::query(...$input))
            );
        }
    }

    public function testEveryFailureHasItsReason(): void
    {
        $cases = [
            PriceException::R_RATE      => [429, ''],
            PriceException::R_SERVER    => [500, '{"Error":{"Code":"InternalServerError"}}'],
            PriceException::R_RESPONSE  => [302, ''],
            PriceException::R_TOO_LARGE => [200, str_repeat(' ', AzureRetailPrices::MAX_BYTES + 10)],
        ];
        $fake = new FakeRetailPrices();
        $prices = new AzureRetailPrices($fake);
        foreach ($cases as $reason => $forced) {
            $fake->forced = $forced;
            $this->assertSame($reason, self::reason(static fn (): array => $prices->read(self::QUERY)));
        }
        $fake->forced = [200, '{"Items": 3}'];
        $this->assertSame(
            PriceException::R_RESPONSE,
            self::reason(static fn (): array => $prices->read(self::QUERY))
        );
        foreach (
            [AzureException::R_NETWORK => PriceException::R_NETWORK,
                AzureException::R_URL_NOT_ALLOWED => PriceException::R_URL_NOT_ALLOWED] as $cause => $reason
        ) {
            $down = $this->createStub(AzureTransport::class);
            $down->method('send')->willThrowException(new AzureException($cause));
            $this->assertSame(
                $reason,
                self::reason(static fn (): array => (new AzureRetailPrices($down))->read(self::QUERY))
            );
        }
    }
}
