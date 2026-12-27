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

namespace GlpiPlugin\Finops\Aws;

/**
 * Signature AWS Signature Version 4 (AWS4-HMAC-SHA256) d'une requête, sans SDK, d'après la
 * documentation officielle d'AWS :
 * https://docs.aws.amazon.com/IAM/latest/UserGuide/reference_sigv-create-signed-request.html
 * (requête canonique, chaîne à signer, clé dérivée kDate > kRegion > kService > kSigning, en-tête
 * Authorization). Vérifiée par les vecteurs officiels de la suite de tests d'AWS
 * (https://github.com/awslabs/aws-c-auth/tree/main/tests/aws-signing-test-suite/v4), voir
 * tests/Unit/SigV4Test.php.
 *
 * Limites voulues : signature dans l'en-tête Authorization seulement (pas d'URL présignée), chemin
 * déjà normalisé (le plugin n'appelle que « / »), en-têtes sur une seule ligne.
 */
final class SigV4
{
    public const ALGORITHM = 'AWS4-HMAC-SHA256';
    public const TERMINATOR = 'aws4_request';

    /**
     * En-têtes à ajouter à la requête : X-Amz-Date et Authorization (plus X-Amz-Security-Token pour
     * des identifiants temporaires). Les en-têtes reçus (Content-Type, X-Amz-Target...) sont signés
     * avec l'hôte de l'adresse.
     *
     * @param array<string, string> $headers En-têtes envoyés, hors Host et X-Amz-Date.
     * @return array<string, string>
     */
    public static function sign(
        string $method,
        string $url,
        array $headers,
        string $body,
        string $accessKeyId,
        string $secretAccessKey,
        string $region,
        string $service,
        int $time,
        string $sessionToken = ''
    ): array {
        $amzDate = gmdate('Ymd\THis\Z', $time);
        $added = ['X-Amz-Date' => $amzDate];
        if ($sessionToken !== '') {
            $added['X-Amz-Security-Token'] = $sessionToken;
        }
        $parts = parse_url($url);
        $host = strtolower((string) ($parts['host'] ?? ''));
        if (isset($parts['port'])) {
            $host .= ':' . $parts['port'];
        }
        $signed = ['Host' => $host] + $headers + $added;
        [$canonical, $signedHeaders] = self::canonicalRequest(
            $method,
            (string) ($parts['path'] ?? '/'),
            (string) ($parts['query'] ?? ''),
            $signed,
            hash('sha256', $body)
        );
        $scope = self::scope($amzDate, $region, $service);
        $signature = hash_hmac(
            'sha256',
            self::stringToSign($amzDate, $scope, $canonical),
            self::signingKey($secretAccessKey, substr($amzDate, 0, 8), $region, $service)
        );

        return $added + [
            'Authorization' => self::ALGORITHM . ' Credential=' . $accessKeyId . '/' . $scope
                . ', SignedHeaders=' . $signedHeaders . ', Signature=' . $signature,
        ];
    }

    /**
     * Requête canonique et liste des en-têtes signés.
     *
     * @param array<string, string> $headers Tous les en-têtes signés, Host compris.
     * @return array{0: string, 1: string}
     */
    public static function canonicalRequest(
        string $method,
        string $path,
        string $query,
        array $headers,
        string $payloadHash
    ): array {
        $canonicalHeaders = [];
        foreach ($headers as $name => $value) {
            // Nom en minuscules ; valeur sans espaces autour, espaces successifs réduits à un seul.
            $canonicalHeaders[strtolower(trim((string) $name))] = preg_replace('/ +/', ' ', trim($value));
        }
        ksort($canonicalHeaders, SORT_STRING);
        $lines = '';
        foreach ($canonicalHeaders as $name => $value) {
            $lines .= $name . ':' . $value . "\n";
        }
        $signedHeaders = implode(';', array_keys($canonicalHeaders));

        return [
            implode("\n", [
                strtoupper($method),
                self::canonicalPath($path),
                self::canonicalQuery($query),
                $lines,
                $signedHeaders,
                $payloadHash,
            ]),
            $signedHeaders,
        ];
    }

    public static function stringToSign(string $amzDate, string $scope, string $canonicalRequest): string
    {
        return implode("\n", [self::ALGORITHM, $amzDate, $scope, hash('sha256', $canonicalRequest)]);
    }

    /** Clé de signature (binaire) : HMAC successifs de la date, de la région, du service et du terminateur. */
    public static function signingKey(string $secretAccessKey, string $date, string $region, string $service): string
    {
        $key = hash_hmac('sha256', $date, 'AWS4' . $secretAccessKey, true);
        $key = hash_hmac('sha256', $region, $key, true);
        $key = hash_hmac('sha256', $service, $key, true);

        return hash_hmac('sha256', self::TERMINATOR, $key, true);
    }

    public static function scope(string $amzDate, string $region, string $service): string
    {
        return substr($amzDate, 0, 8) . '/' . $region . '/' . $service . '/' . self::TERMINATOR;
    }

    /**
     * UriEncode() de la documentation : tout octet encodé sauf A-Z, a-z, 0-9, « - », « . », « _ »
     * et « ~ », hexadécimal en majuscules, espace en %20 ; c'est rawurlencode() de PHP (RFC 3986).
     */
    public static function uriEncode(string $value): string
    {
        return rawurlencode($value);
    }

    private static function canonicalPath(string $path): string
    {
        if ($path === '' || $path === '/') {
            return '/';
        }

        return implode('/', array_map(
            static fn (string $segment): string => self::uriEncode(rawurldecode($segment)),
            explode('/', $path)
        ));
    }

    /** Paramètres encodés un à un puis triés par nom (puis par valeur), après encodage. */
    private static function canonicalQuery(string $query): string
    {
        if ($query === '') {
            return '';
        }
        $pairs = [];
        foreach (explode('&', $query) as $pair) {
            if ($pair === '') {
                continue;
            }
            [$name, $value] = array_pad(explode('=', $pair, 2), 2, '');
            $pairs[] = [self::uriEncode(rawurldecode($name)), self::uriEncode(rawurldecode($value))];
        }
        // Ordre des octets (strcmp), jamais numérique.
        usort($pairs, static fn (array $a, array $b): int => strcmp($a[0], $b[0]) ?: strcmp($a[1], $b[1]));

        return implode('&', array_map(static fn (array $pair): string => $pair[0] . '=' . $pair[1], $pairs));
    }
}
