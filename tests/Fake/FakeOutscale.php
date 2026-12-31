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

use GlpiPlugin\Finops\Aws\AwsException;
use GlpiPlugin\Finops\Aws\CeTransport;

/**
 * Fausse API OUTSCALE (ReadConsumptionAccount), d'après le schéma OpenAPI officiel et ses exemples :
 * https://github.com/outscale/osc-api/blob/master/outscale.yaml (ConsumptionEntry, ErrorResponse) et
 * https://docs.outscale.com/api-errors.html. Données fictives.
 */
final class FakeOutscale implements CeTransport
{
    public const ACCESS_KEY = 'CLEFICTIVE' . '0123456789';
    public const SECRET = 'secret-fictif-' . 'pour-les-tests-0123456789';
    public const ACCOUNT = '123456789012';
    public const VM = 'i-12345678';

    public int $status = 200;
    /** Code d'erreur OUTSCALE renvoyé avec un code HTTP autre que 200. */
    public string $errorCode = '';
    public string $networkReason = '';
    public ?string $body = null;
    public ?string $currency = 'EUR';
    /** Prix de la machine virtuelle pour le mois 2026-09. */
    public int|float $price = 10.5;
    /** Dernier jour calculé par OUTSCALE : une ToDate postérieure à son lendemain est refusée (code 3005). */
    public string $computedUntil = '9999-12-31';
    /** @var list<array{url: string, headers: array<string, string>, body: array<string, mixed>}> */
    public array $requests = [];

    public function post(string $url, array $headers, string $body): array
    {
        if ($this->networkReason !== '') {
            throw new AwsException($this->networkReason);
        }
        /** @var array<string, mixed> $request */
        $request = json_decode($body, true);
        $this->requests[] = ['url' => $url, 'headers' => $headers, 'body' => $request];
        $credential = 'OSC4-HMAC-SHA256 Credential=' . self::ACCESS_KEY . '/';
        if (!str_starts_with($headers['Authorization'] ?? '', $credential)) {
            return self::error(401, '1', 'AccessDenied');
        }
        if ($this->status !== 200) {
            return self::error($this->status, $this->errorCode, 'Fictif');
        }
        if (strtotime($request['ToDate'] . ' -1 day') > strtotime($this->computedUntil)) {
            return self::error(400, '3005', 'InvalidParameter');
        }

        return [200, $this->body ?? (string) json_encode([
            'ResponseContext'    => ['RequestId' => '0475ca1e-d0c5-441d-712a-da55a4175157'],
            'Currency'           => $this->currency,
            'ConsumptionEntries' => $this->entries(str_starts_with($request['FromDate'], '2026-09')),
        ])];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function entries(bool $september): array
    {
        $vm = [
            'FromDate' => '2026-09-01T00:00:00.000+0000', 'ToDate' => '2026-09-30T00:00:00.000+0000',
            'SubregionName' => 'eu-west-2a', 'Value' => 720, 'Category' => 'compute', 'Service' => 'TinaOS-FCU',
            'Title' => 'Instance - On demand - tinav5.c4r8 high performance - par heure',
            'AccountId' => self::ACCOUNT, 'PayingAccountId' => self::ACCOUNT, 'Operation' => 'RunInstances-OD',
            'Type' => 'BoxUsage:tinav5.c4r8p2', 'UnitPrice' => 0.18, 'ResourceId' => self::VM,
            'Price' => $september ? $this->price : 20,
        ];

        return [
            $vm,
            ['Service' => 'TinaOS-OSU', 'Category' => 'storage', 'ResourceId' => '', 'Price' => 1.25] + $vm,
            ['ResourceId' => 'vol-12345678', 'Type' => 'BSU:VolumeUsage:gp2', 'Price' => 0] + $vm,
            // Ligne sans prix, telle que dans le premier exemple de la documentation.
            ['UnitPrice' => 0.18, 'Type' => 'BoxUsage:tinav5.c4r8p2'],
        ];
    }

    /**
     * @return array{0: int, 1: string}
     */
    private static function error(int $status, string $code, string $type): array
    {
        return [$status, (string) json_encode([
            'Errors'          => [['Type' => $type, 'Details' => 'detail-fictif', 'Code' => $code]],
            'ResponseContext' => ['RequestId' => '0475ca1e-d0c5-441d-712a-da55a4175157'],
        ])];
    }
}
