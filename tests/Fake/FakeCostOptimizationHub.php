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
use GlpiPlugin\Finops\Aws\CostOptimizationHubClient;
use GlpiPlugin\Finops\Aws\SigV4;

/**
 * Faux AWS Cost Optimization Hub, bâti sur la documentation officielle d'AWS, sans compte AWS :
 * - adresse cost-optimization-hub.us-east-1.amazonaws.com :
 *   https://docs.aws.amazon.com/general/latest/gr/billing.html#billing-cost-optimization-hub
 * - requête et réponse de ListRecommendations (maxResults de 0 à 1000, nextToken ; items[],
 *   nextToken) et ses erreurs (AccessDeniedException, ThrottlingException et ValidationException
 *   en HTTP 400, InternalServerException en HTTP 500) :
 *   https://docs.aws.amazon.com/aws-cost-management/latest/APIReference/API_CostOptimizationHub_ListRecommendations.html
 * - champs d'une recommandation (lastRefreshTimestamp en nombre de secondes) :
 *   https://docs.aws.amazon.com/aws-cost-management/latest/APIReference/API_CostOptimizationHub_Recommendation.html
 * - UnrecognizedClientException (HTTP 403) et IncompleteSignature (HTTP 403) :
 *   https://docs.aws.amazon.com/aws-cost-management/latest/APIReference/CommonErrors.html
 * - protocole awsJson1_0 (Content-Type application/x-amz-json-1.0, X-Amz-Target
 *   CostOptimizationHubService.ListRecommendations, corps d'erreur { "__type", "message" }) :
 *   https://smithy.io/2.0/aws/protocols/aws-json-1_0-protocol.html et le modèle publié par AWS
 *   https://github.com/boto/botocore/blob/develop/botocore/data/cost-optimization-hub/2022-07-26/service-2.json
 * - signature SigV4 vérifiée comme AWS, nom de service « cost-optimization-hub » :
 *   https://docs.aws.amazon.com/IAM/latest/UserGuide/reference_sigv-create-signed-request.html
 *
 * Données fictives : $items recommandations (par défaut trois : redimensionnement d'une instance
 * EC2, volume EBS inutilisé, Savings Plan), servies par pages de $pageSize.
 */
final class FakeCostOptimizationHub implements CeTransport
{
    public const ACCESS_KEY = FakeCostExplorer::ACCESS_KEY;
    public const SECRET = FakeCostExplorer::SECRET;
    /** Clé connue d'AWS, sans le droit cost-optimization-hub:ListRecommendations. */
    public const DENIED_KEY = FakeCostExplorer::DENIED_KEY;
    public const ACCOUNT = '111111111111';
    public const INSTANCE = 'i-0fake00000000000a';
    public const VOLUME = 'vol-0fake0000000000b';
    public const VOLUME_ARN = 'arn:aws:ec2:eu-west-3:111111111111:volume/vol-0fake0000000000b';

    /** @var list<array<string, mixed>> Requêtes reçues (JSON décodé). */
    public array $requests = [];

    /** @var array{0: int, 1: string}|null Réponse imposée à chaque appel : [code HTTP, corps]. */
    public ?array $forced = null;

    /** @var list<array<string, mixed>> */
    public array $items;

    public int $pageSize = 2;

    public function __construct()
    {
        $this->items = self::defaultItems();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function defaultItems(): array
    {
        return [
            [
                'recommendationId'           => 'fake-reco-ec2-rightsize',
                'accountId'                  => self::ACCOUNT,
                'region'                     => 'eu-west-3',
                'resourceId'                 => self::INSTANCE,
                'resourceArn'                => 'arn:aws:ec2:eu-west-3:111111111111:instance/' . self::INSTANCE,
                'currentResourceType'        => 'Ec2Instance',
                'recommendedResourceType'    => 'Ec2Instance',
                'estimatedMonthlySavings'    => 41.5,
                'estimatedSavingsPercentage' => 50.0,
                'estimatedMonthlyCost'       => 83.0,
                'currencyCode'               => 'USD',
                'implementationEffort'       => 'Medium',
                'restartNeeded'              => true,
                'actionType'                 => 'Rightsize',
                'rollbackPossible'           => true,
                'currentResourceSummary'     => 'm5.xlarge',
                'recommendedResourceSummary' => 'm5.large',
                'lastRefreshTimestamp'       => 1797724800,
                'recommendationLookbackPeriodInDays' => 14,
                'source'                     => 'ComputeOptimizer',
                'tags'                       => [['key' => 'owner', 'value' => 'finops-test']],
            ],
            [
                'recommendationId'           => 'fake-reco-ebs-delete',
                'accountId'                  => self::ACCOUNT,
                'region'                     => 'eu-west-3',
                'resourceId'                 => self::VOLUME,
                'resourceArn'                => self::VOLUME_ARN,
                'currentResourceType'        => 'EbsVolume',
                'estimatedMonthlySavings'    => 8,
                'currencyCode'               => 'USD',
                'implementationEffort'       => 'VeryLow',
                'restartNeeded'              => false,
                'actionType'                 => 'Delete',
                'rollbackPossible'           => false,
                'currentResourceSummary'     => '100 GiB gp2',
                'lastRefreshTimestamp'       => 1797724800,
                'source'                     => 'ComputeOptimizer',
            ],
            [
                'recommendationId'           => 'fake-reco-savings-plan',
                'accountId'                  => self::ACCOUNT,
                'region'                     => 'Global',
                'resourceId'                 => '111111111111_ComputeSavingsPlans',
                'currentResourceType'        => 'ComputeSavingsPlans',
                'estimatedMonthlySavings'    => 120.25,
                'currencyCode'               => 'USD',
                'implementationEffort'       => 'VeryLow',
                'actionType'                 => 'PurchaseSavingsPlans',
                'currentResourceSummary'     => '1 year, No upfront',
                'recommendedResourceSummary' => '0.50 USD per hour',
                'lastRefreshTimestamp'       => 1797724800,
                'source'                     => 'CostExplorer',
            ],
        ];
    }

    public function post(string $url, array $headers, string $body): array
    {
        $request = json_decode($body, true);
        $this->requests[] = is_array($request) ? $request : [];
        if ($this->forced !== null) {
            return $this->forced;
        }
        if (
            $url !== CostOptimizationHubClient::ENDPOINT
            || ($headers['Content-Type'] ?? '') !== 'application/x-amz-json-1.0'
            || ($headers['X-Amz-Target'] ?? '') !== 'CostOptimizationHubService.ListRecommendations'
        ) {
            return self::error(404, 'UnknownOperationException');
        }
        $auth = $this->authenticate($url, $headers, $body);
        if ($auth === 'AccessDeniedException') {
            return self::error(400, $auth);
        }
        if ($auth !== '') {
            return self::error(403, $auth);
        }
        if (!is_array($request)) {
            return self::error(400, 'ValidationException');
        }
        $max = $request['maxResults'] ?? null;
        if ($max !== null && (!is_int($max) || $max < 0 || $max > 1000)) {
            return self::error(400, 'ValidationException');
        }
        $token = (string) ($request['nextToken'] ?? '');
        $offset = 0;
        if ($token !== '') {
            if (preg_match('/^fake-next-(\d+)$/', $token, $m) !== 1 || (int) $m[1] >= count($this->items)) {
                return self::error(400, 'ValidationException');
            }
            $offset = (int) $m[1];
        }
        $answer = ['items' => array_slice($this->items, $offset, $this->pageSize)];
        if ($offset + $this->pageSize < count($this->items)) {
            $answer['nextToken'] = 'fake-next-' . ($offset + $this->pageSize);
        }

        return [200, (string) json_encode($answer)];
    }

    /**
     * Type d'erreur d'authentification, '' si la signature est bonne.
     *
     * @param array<string, string> $headers
     */
    private function authenticate(string $url, array $headers, string $body): string
    {
        $pattern = '#^AWS4-HMAC-SHA256 Credential=(\w+)/(\d{8})/us-east-1/cost-optimization-hub/aws4_request, '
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
        [$canonical] = SigV4::canonicalRequest('POST', '/', '', $signed, hash('sha256', $body));
        $scope = SigV4::scope($amzDate, 'us-east-1', 'cost-optimization-hub');
        $expected = hash_hmac(
            'sha256',
            SigV4::stringToSign($amzDate, $scope, $canonical),
            SigV4::signingKey(self::SECRET, $date, 'us-east-1', 'cost-optimization-hub')
        );

        return hash_equals($expected, $signature) ? '' : 'IncompleteSignature';
    }

    /**
     * @return array{0: int, 1: string}
     */
    public static function error(int $status, string $type): array
    {
        return [$status, (string) json_encode(['__type' => $type, 'message' => '<b>fake failure</b>'])];
    }
}
