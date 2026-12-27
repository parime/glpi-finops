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

use GlpiPlugin\Finops\Aws\CeTransport;
use GlpiPlugin\Finops\Aws\CostExplorerClient;
use GlpiPlugin\Finops\Aws\SigV4;

/**
 * Faux AWS Cost Explorer, bâti sur la documentation officielle d'AWS, sans compte AWS :
 * - requête et réponse de GetCostAndUsage (POST /, Content-Type application/x-amz-json-1.1,
 *   X-Amz-Target AWSInsightsIndexService.GetCostAndUsage, ResultsByTime, Groups, Keys, Metrics,
 *   Estimated, NextPageToken) :
 *   https://docs.aws.amazon.com/aws-cost-management/latest/APIReference/API_GetCostAndUsage.html
 * - TimePeriod, début inclus et fin exclue :
 *   https://docs.aws.amazon.com/aws-cost-management/latest/APIReference/API_DateInterval.html
 * - erreurs et codes HTTP (UnrecognizedClientException 403, IncompleteSignature 403,
 *   AccessDeniedException 403, ValidationError 400, InvalidNextTokenException 400) :
 *   https://docs.aws.amazon.com/aws-cost-management/latest/APIReference/CommonErrors.html
 * - corps d'erreur { "__type": ..., "message": ... } du protocole awsJson1_1 :
 *   https://smithy.io/2.0/aws/protocols/aws-json-1_1-protocol.html
 * - signature SigV4 vérifiée comme AWS : en-têtes signés relus dans la requête reçue, clé dérivée
 *   de la clé secrète connue du serveur :
 *   https://docs.aws.amazon.com/IAM/latest/UserGuide/reference_sigv-create-signed-request.html
 *
 * Données fictives : deux comptes, trois services (dont un à coût nul), chaque jour ; les jours à
 * partir de ESTIMATED_FROM sont estimés. Une page porte PAGE_SIZE jours.
 */
final class FakeCostExplorer implements CeTransport
{
    public const ACCESS_KEY = 'AKIAFINOPSTEST000001';
    public const SECRET = 'finops/Fake+Secret0000000000000000000001';
    /** Clé connue d'AWS, mais sans le droit ce:GetCostAndUsage. */
    public const DENIED_KEY = 'AKIAFINOPSDENIED0001';
    public const ACCOUNT_A = '111111111111';
    public const ACCOUNT_B = '222222222222';
    public const ESTIMATED_FROM = '2026-10-01';
    public const PAGE_SIZE = 10;

    /** @var list<array<string, mixed>> Requêtes reçues (JSON décodé). */
    public array $requests = [];

    /** @var array{0: int, 1: string}|null Réponse imposée à chaque appel : [code HTTP, corps]. */
    public ?array $forced = null;

    public function post(string $url, array $headers, string $body): array
    {
        $request = json_decode($body, true);
        $this->requests[] = is_array($request) ? $request : [];
        if ($this->forced !== null) {
            return $this->forced;
        }
        if (
            $url !== CostExplorerClient::ENDPOINT
            || ($headers['Content-Type'] ?? '') !== 'application/x-amz-json-1.1'
            || ($headers['X-Amz-Target'] ?? '') !== 'AWSInsightsIndexService.GetCostAndUsage'
        ) {
            return self::error(404, 'UnknownOperationException');
        }
        $auth = $this->authenticate($url, $headers, $body);
        if ($auth !== '') {
            return self::error(403, $auth);
        }
        if (!is_array($request)) {
            return self::error(400, 'ValidationError');
        }

        return $this->answer($request);
    }

    /**
     * Type d'erreur d'authentification, '' si la signature est bonne.
     *
     * @param array<string, string> $headers
     */
    private function authenticate(string $url, array $headers, string $body): string
    {
        $pattern = '#^AWS4-HMAC-SHA256 Credential=(\w+)/(\d{8})/us-east-1/ce/aws4_request, '
            . 'SignedHeaders=([a-z0-9;-]+), Signature=([0-9a-f]{64})$#';
        if (preg_match($pattern, $headers['Authorization'] ?? '', $m) !== 1) {
            return 'IncompleteSignature';
        }
        [, $key, $date, $signedHeaders, $signature] = $m;
        if ($key === self::DENIED_KEY) {
            return 'AccessDeniedException';
        }
        if ($key !== self::ACCESS_KEY) {
            return 'UnrecognizedClientException';
        }
        $received = ['host' => (string) parse_url($url, PHP_URL_HOST)];
        foreach ($headers as $name => $value) {
            $received[strtolower($name)] = $value;
        }
        $signed = [];
        foreach (explode(';', $signedHeaders) as $name) {
            if (!isset($received[$name])) {
                return 'IncompleteSignature';
            }
            $signed[$name] = $received[$name];
        }
        foreach (['host', 'x-amz-date', 'content-type', 'x-amz-target'] as $required) {
            if (!isset($signed[$required])) {
                return 'IncompleteSignature';
            }
        }
        $amzDate = $signed['x-amz-date'];
        if (substr($amzDate, 0, 8) !== $date) {
            return 'IncompleteSignature';
        }
        [$canonical] = SigV4::canonicalRequest('POST', '/', '', $signed, hash('sha256', $body));
        $scope = SigV4::scope($amzDate, 'us-east-1', 'ce');
        $expected = hash_hmac(
            'sha256',
            SigV4::stringToSign($amzDate, $scope, $canonical),
            SigV4::signingKey(self::SECRET, $date, 'us-east-1', 'ce')
        );

        return hash_equals($expected, $signature) ? '' : 'IncompleteSignature';
    }

    /**
     * @param array<string, mixed> $request
     * @return array{0: int, 1: string}
     */
    private function answer(array $request): array
    {
        $start = (string) ($request['TimePeriod']['Start'] ?? '');
        $end = (string) ($request['TimePeriod']['End'] ?? '');
        $granularity = (string) ($request['Granularity'] ?? '');
        $metrics = $request['Metrics'] ?? null;
        $groupBy = $request['GroupBy'] ?? [];
        if (
            preg_match('/^\d{4}-\d{2}-\d{2}$/', $start) !== 1
            || preg_match('/^\d{4}-\d{2}-\d{2}$/', $end) !== 1
            || $start >= $end
            || !in_array($granularity, ['DAILY', 'MONTHLY', 'HOURLY'], true)
            || !is_array($metrics) || $metrics === []
            || !is_array($groupBy) || count($groupBy) > 2
        ) {
            return self::error(400, 'ValidationError');
        }
        $days = [];
        for ($day = $start; $day < $end; $day = date('Y-m-d', (int) strtotime($day . ' +1 day'))) {
            $days[] = $day;
        }
        $token = (string) ($request['NextPageToken'] ?? '');
        $offset = 0;
        if ($token !== '') {
            if (preg_match('/^fake-page-(\d+)$/', $token, $m) !== 1 || (int) $m[1] >= count($days)) {
                return self::error(400, 'InvalidNextTokenException');
            }
            $offset = (int) $m[1];
        }
        $results = [];
        foreach (array_slice($days, $offset, self::PAGE_SIZE) as $day) {
            $results[] = [
                'Estimated'  => $day >= self::ESTIMATED_FROM,
                'Groups'     => $groupBy === [] ? [] : $this->groups($metrics),
                'TimePeriod' => ['End' => date('Y-m-d', (int) strtotime($day . ' +1 day')), 'Start' => $day],
                'Total'      => $groupBy === [] ? ['UnblendedCost' => ['Amount' => '1.75', 'Unit' => 'USD']] : [],
            ];
        }
        $answer = [
            'GroupDefinitions' => $groupBy,
            'ResultsByTime'    => $results,
            'DimensionValueAttributes' => [],
        ];
        if ($offset + self::PAGE_SIZE < count($days)) {
            $answer['NextPageToken'] = 'fake-page-' . ($offset + self::PAGE_SIZE);
        }

        return [200, (string) json_encode($answer)];
    }

    /**
     * @param list<string> $metrics
     * @return list<array<string, mixed>>
     */
    private function groups(array $metrics): array
    {
        $groups = [];
        foreach (
            [
                [self::ACCOUNT_A, 'Amazon Elastic Compute Cloud - Compute', '1.5000000001'],
                [self::ACCOUNT_A, 'Amazon Simple Storage Service', '0.25'],
                [self::ACCOUNT_B, 'AWS Lambda', '0'],
            ] as [$account, $service, $amount]
        ) {
            $values = [];
            foreach ($metrics as $metric) {
                $values[$metric] = ['Amount' => $amount, 'Unit' => 'USD'];
            }
            $groups[] = ['Keys' => [$account, $service], 'Metrics' => $values];
        }

        return $groups;
    }

    /**
     * @return array{0: int, 1: string}
     */
    public static function error(int $status, string $type): array
    {
        return [$status, (string) json_encode(['__type' => $type, 'message' => '<b>fake failure</b>'])];
    }
}
