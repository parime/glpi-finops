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

namespace GlpiPlugin\Finops\Outscale;

use GlpiPlugin\Finops\Aws\SigV4;

/**
 * Signature d'une requête à l'API OUTSCALE par une clé d'accès. Le procédé est celui d'AWS Signature
 * Version 4 ; les exemples de la référence de l'API (curl --aws-sigv4 'osc') et le SDK officiel
 * emploient les noms d'OUTSCALE : OSC4-HMAC-SHA256, X-Osc-Date, osc4_request, service « api ».
 * - https://docs.outscale.com/en/userguide/Signature-of-API-Requests.html
 * - https://docs.outscale.com/api.html (exemples de requêtes de ReadConsumptionAccount)
 * - https://github.com/outscale/osc-sdk-python/blob/master/osc_sdk_python/authentication.py
 * - https://curl.se/libcurl/c/CURLOPT_AWS_SIGV4.html (région et service tirés de l'hôte)
 */
final class OscSignature
{
    public const ALGORITHM = 'OSC4-HMAC-SHA256';
    public const SERVICE = 'api';
    private const TERMINATOR = 'osc4_request';

    /**
     * En-têtes à envoyer : ceux reçus, la date et la signature.
     *
     * @param array<string, string> $headers
     * @return array<string, string>
     */
    public static function sign(
        string $url,
        array $headers,
        string $body,
        string $accessKey,
        #[\SensitiveParameter] string $secretKey,
        string $region,
        int $time
    ): array {
        $date = gmdate('Ymd\THis\Z', $time);
        $headers += ['X-Osc-Date' => $date];
        [$canonical, $signedHeaders] = SigV4::canonicalRequest(
            'POST',
            (string) parse_url($url, PHP_URL_PATH),
            '',
            ['Host' => (string) parse_url($url, PHP_URL_HOST)] + $headers,
            hash('sha256', $body)
        );
        $steps = [substr($date, 0, 8), $region, self::SERVICE, self::TERMINATOR];
        $scope = implode('/', $steps);
        $key = array_reduce(
            $steps,
            static fn (string $key, string $step): string => hash_hmac('sha256', $step, $key, true),
            'OSC4' . $secretKey
        );
        $toSign = implode("\n", [self::ALGORITHM, $date, $scope, hash('sha256', $canonical)]);

        return $headers + ['Authorization' => sprintf(
            '%s Credential=%s/%s, SignedHeaders=%s, Signature=%s',
            self::ALGORITHM,
            $accessKey,
            $scope,
            $signedHeaders,
            hash_hmac('sha256', $toSign, $key)
        )];
    }
}
