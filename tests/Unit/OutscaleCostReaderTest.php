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

use GlpiPlugin\Finops\Aws\AwsException;
use GlpiPlugin\Finops\Outscale\OscSignature;
use GlpiPlugin\Finops\Outscale\OutscaleCostReader;
use GlpiPlugin\Finops\Outscale\OutscaleException;
use GlpiPlugin\Finops\Tests\Fake\FakeOutscale;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OutscaleCostReaderTest extends TestCase
{
    private const TODAY = '2026-09-04';

    private static function reader(FakeOutscale $api, bool $linked = false): OutscaleCostReader
    {
        return new OutscaleCostReader($api, 'eu-west-2', FakeOutscale::ACCESS_KEY, FakeOutscale::SECRET, $linked);
    }

    private function assertReason(string $reason, \Closure $action): void
    {
        try {
            $action();
        } catch (OutscaleException $e) {
            $this->assertSame($reason, $e->reason);
            $this->assertStringNotContainsString('detail-fictif', $e->getMessage());

            return;
        }
        $this->fail('Aucune erreur, attendue : ' . $reason);
    }

    /** Valeur calculée par le SDK Python officiel (osc_sdk_python/authentication.py), date figée. */
    public function testTheSignatureIsTheOneOfTheOfficialSdk(): void
    {
        $headers = OscSignature::sign(
            OutscaleCostReader::url('eu-west-2'),
            ['Content-Type' => 'application/json; charset=utf-8'],
            '{"FromDate":"2026-09-01"}',
            FakeOutscale::ACCESS_KEY,
            FakeOutscale::SECRET,
            'eu-west-2',
            (int) gmmktime(10, 0, 0, 9, 4, 2026)
        );
        $this->assertSame('20260904T100000Z', $headers['X-Osc-Date']);
        $this->assertSame(
            'OSC4-HMAC-SHA256 Credential=' . FakeOutscale::ACCESS_KEY . '/20260904/eu-west-2/api/osc4_request, '
                . 'SignedHeaders=content-type;host;x-osc-date, '
                . 'Signature=a4b4a00f64ca9b40dc0fe8f8a28f50ffa0cdd37dc2d16daab8050333bb890c13',
            $headers['Authorization']
        );
    }

    public function testOneLinePerMonthAndResourceUpToYesterday(): void
    {
        $api = new FakeOutscale();
        $read = self::reader($api)->read(2, self::TODAY);

        $this->assertSame(['2026-09-03', 2], [$read['until'], $read['rejected']]);
        $this->assertSame(
            [
                ['2026-08-31', 'TinaOS-FCU', FakeOutscale::VM, '20.000000'],
                ['2026-08-31', 'TinaOS-OSU', '', '1.250000'],
                ['2026-08-31', 'TinaOS-FCU', 'vol-12345678', '0.000000'],
                ['2026-09-03', 'TinaOS-FCU', FakeOutscale::VM, '10.500000'],
                ['2026-09-03', 'TinaOS-OSU', '', '1.250000'],
                ['2026-09-03', 'TinaOS-FCU', 'vol-12345678', '0.000000'],
            ],
            array_map(
                static fn (array $row): array => [
                    $row['usage_date'], $row['service'], $row['resource'], $row['cost'],
                ],
                $read['rows']
            )
        );
        $first = $read['rows'][0];
        $this->assertSame(
            ['outscale', FakeOutscale::ACCOUNT, 'EUR', '2026-08'],
            [$first['provider'], $first['account'], $first['currency'], $first['usage_month']]
        );
        $this->assertStringContainsString('eu-west-2a', $first['tags']);
        $this->assertCount(6, array_unique(array_column($read['rows'], 'source_key')));

        // Fin exclue : le premier du mois suivant, puis le jour en cours.
        $this->assertSame(
            [['2026-08-01', '2026-09-01'], ['2026-09-01', self::TODAY]],
            array_map(
                static fn (array $request): array => [$request['body']['FromDate'], $request['body']['ToDate']],
                $api->requests
            )
        );
        $this->assertSame(
            'https://api.eu-west-2.outscale.com/api/v1/ReadConsumptionAccount',
            $api->requests[0]['url']
        );
        $this->assertSame(
            [false, true, true],
            [
                $api->requests[0]['body']['Overall'],
                $api->requests[0]['body']['ShowPrice'],
                $api->requests[0]['body']['ShowResourceDetails'],
            ]
        );
    }

    public function testTheFirstDayOfAMonthReadsTheFinishedMonth(): void
    {
        $api = new FakeOutscale();
        $this->assertSame('2026-08-31', self::reader($api, true)->read(1, '2026-09-01')['until']);
        $this->assertCount(1, $api->requests);
        $this->assertTrue($api->requests[0]['body']['Overall']);
    }

    public function testDaysNotComputedYetAreLeftForLater(): void
    {
        $api = new FakeOutscale();
        $api->computedUntil = '2026-09-02';
        $this->assertSame('2026-09-02', self::reader($api)->read(1, self::TODAY)['until']);

        // Aucun jour du mois en cours : le mois précédent reste lu, seul il serait un échec.
        $api->computedUntil = '2026-08-31';
        $this->assertSame('2026-08-31', self::reader($api)->read(2, self::TODAY)['until']);
        $this->assertReason(
            OutscaleException::R_NOT_READY,
            static fn () => self::reader($api)->read(1, self::TODAY)
        );
        $before = count($api->requests);
        self::reader($api)->test(self::TODAY);
        $this->assertCount($before + 1, $api->requests);
    }

    /**
     * @return array<string, array{int, string, string}>
     */
    public static function refusals(): array
    {
        return [
            'clé inconnue'           => [401, '1', OutscaleException::R_AUTH],
            'clé inactive'           => [400, '4000', OutscaleException::R_AUTH],
            'action non permise'     => [401, '7', OutscaleException::R_FORBIDDEN],
            'accès verrouillé'       => [401, '13', OutscaleException::R_LOCKED],
            'adresse non permise'    => [401, '14', OutscaleException::R_RULES],
            'limite par compte'      => [429, '24', OutscaleException::R_RATE],
            'limite par action'      => [429, '25', OutscaleException::R_RATE],
            'paramètre refusé'       => [400, '3001', OutscaleException::R_REFUSED],
            '401 sans code'          => [401, '', OutscaleException::R_AUTH],
            '403 sans code'          => [403, '', OutscaleException::R_FORBIDDEN],
            'erreur interne'         => [500, '2007', OutscaleException::R_SERVER],
            'redirection non suivie' => [302, '', OutscaleException::R_RESPONSE],
        ];
    }

    #[DataProvider('refusals')]
    public function testARefusalHasItsReason(int $status, string $code, string $reason): void
    {
        $api = new FakeOutscale();
        $api->status = $status;
        $api->errorCode = $code;
        $this->assertReason($reason, static fn () => self::reader($api)->read(1, self::TODAY));
        $this->assertReason($reason, static fn () => self::reader($api)->test(self::TODAY));
    }

    public function testAWrongKeyIsRefused(): void
    {
        $wrong = new OutscaleCostReader(new FakeOutscale(), 'eu-west-2', 'AUTRECLEFICTIVE01', FakeOutscale::SECRET);
        $this->assertReason(OutscaleException::R_AUTH, static fn () => $wrong->test(self::TODAY));
    }

    public function testATimeoutOrARefusedAddressIsExplained(): void
    {
        $api = new FakeOutscale();
        foreach ([AwsException::R_NETWORK, AwsException::R_URL_NOT_ALLOWED] as $reason) {
            $api->networkReason = $reason;
            $this->assertReason($reason, static fn () => self::reader($api)->read(1, self::TODAY));
        }
    }

    public function testAnEmptyAnswerIsNotAnError(): void
    {
        $api = new FakeOutscale();
        $api->body = '{"ConsumptionEntries":[],"Currency":null}';
        $this->assertSame(
            ['rows' => [], 'rejected' => 0, 'until' => '2026-09-03'],
            self::reader($api)->read(1, self::TODAY)
        );
    }

    public function testAnInvalidAnswerIsRefused(): void
    {
        $api = new FakeOutscale();
        foreach (['', '<html>', '[]', '{"ConsumptionEntries":{"a":1}}', '{"ConsumptionEntries":["x"]}'] as $body) {
            $api->body = $body;
            $this->assertReason(
                OutscaleException::R_RESPONSE,
                static fn () => self::reader($api)->read(1, self::TODAY)
            );
        }
    }

    public function testNoCostIsInventedWithoutPriceOrCurrency(): void
    {
        $api = new FakeOutscale();
        foreach ([null, '', 'euro'] as $currency) {
            $api->currency = $currency;
            $this->assertReason(
                OutscaleException::R_CURRENCY,
                static fn () => self::reader($api)->read(1, self::TODAY)
            );
        }
        $api->body = '{"Currency":"EUR","ConsumptionEntries":[{"UnitPrice":0.18,"Value":720,"Price":null}]}';
        $this->assertReason(OutscaleException::R_PRICE, static fn () => self::reader($api)->read(1, self::TODAY));
    }

    public function testMissingKeysOrAnUnknownRegionCallNothing(): void
    {
        $refused = [['eu-west-2', '', 'x'], ['eu-west-2', 'x', ''], ['region.exemple', 'x', 'x']];
        foreach ($refused as [$region, $access, $secret]) {
            $this->assertReason(
                OutscaleException::R_KEYS,
                static fn () => new OutscaleCostReader(new FakeOutscale(), $region, $access, $secret)
            );
        }
    }
}
