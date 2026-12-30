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
 * Faux Microsoft Entra ID et faux Azure Cost Management, bâtis sur la documentation officielle de
 * Microsoft, sans abonnement Azure :
 * - jeton du flux « client credentials » (POST /{tenant}/oauth2/v2.0/token, corps
 *   application/x-www-form-urlencoded, réponse { token_type, expires_in, access_token }, erreur 400
 *   { error, error_description, error_codes, timestamp, trace_id, correlation_id }) :
 *   https://learn.microsoft.com/en-us/entra/identity-platform/v2-oauth2-client-creds-grant-flow ;
 *   codes AADSTS7000215 (secret invalide) et AADSTS90002 (locataire inconnu) :
 *   https://learn.microsoft.com/en-us/entra/identity-platform/reference-error-codes ;
 * - portée « https://management.azure.com//.default » exigée :
 *   https://learn.microsoft.com/en-us/entra/identity-platform/scopes-oidc#trailing-slash-and-default ;
 * - demande du rapport (POST .../generateCostDetailsReport, corps { metric, timePeriod }, 202 avec
 *   Location et Retry-After, erreurs 400 pour une période de plus d'un mois ou de plus de 13 mois,
 *   corps d'erreur { error: { code, message } }) :
 *   https://learn.microsoft.com/en-us/rest/api/cost-management/generate-cost-details-report/create-operation ;
 * - suivi (GET costDetailsOperationResults : 202 avec Retry-After tant que le rapport se prépare,
 *   puis 200 avec status Completed, NoDataFound ou Failed et manifest.blobs[].blobLink ; exemple de
 *   blobLink sur ccmreportstorageeastus.blob.core.windows.net) :
 *   https://learn.microsoft.com/en-us/rest/api/cost-management/generate-cost-details-report/get-operation-results ;
 * - erreurs AuthorizationFailed et SubscriptionNotFound :
 *   https://learn.microsoft.com/en-us/azure/cost-management-billing/costs/cost-management-error-codes ;
 * - colonnes du rapport (Microsoft Customer Agreement) :
 *   https://learn.microsoft.com/en-us/azure/cost-management-billing/automate/understand-usage-details-fields
 *
 * Données fictives : chaque mois demandé a deux parties (jours 1 à 12 en dates à barres, ambiguës
 * sans le mois du rapport ; jours 13 et suivants en dates AAAA-MM-JJ), deux services par jour.
 * Le mois EMPTY_MONTH est sans coût (NoDataFound).
 */
final class FakeAzureCostManagement implements AzureTransport
{
    public const TENANT = 'aaaabbbb-0000-cccc-1111-dddd2222eeee';
    public const CLIENT_ID = '00001111-aaaa-2222-bbbb-3333cccc4444';
    public const SECRET = 'fake~Azure.Secret-7f3a0000000000000001';
    public const SUBSCRIPTION = 'aaaa0a0a-bb1b-cc2c-dd3d-eeeeee4e4e4e';
    /** Abonnement connu, mais sans le rôle Cost Management Reader pour le principal de service. */
    public const DENIED_SUBSCRIPTION = 'bbbb1b1b-cc2c-dd3d-ee4e-ffffff5f5f5f';
    public const EMPTY_MONTH = '2026-08';
    public const RETRY = 60;
    public const SERVICES = ['Virtual Machines' => '12.5', 'Storage' => '0.75'];

    /** @var list<array{method: string, url: string, headers: array<string, string>, body: string}> */
    public array $requests = [];

    /** Portée exigée : Azure Resource Manager, ou Microsoft Graph (FakeGraph). */
    public string $scope = 'https://management.azure.com//.default';

    /** Suivis répondus 202 avant que le rapport soit prêt. */
    public int $pollsBeforeReady = 1;

    /** Statut imposé au rapport prêt (Completed par défaut). */
    public string $status = 'Completed';

    /** @var array{0: int, 1: array<string, string>, 2: string}|null Réponse imposée aux appels de Cost Management. */
    public ?array $forced = null;

    /** @var array<string, array{month: string, polls: int}> Rapports demandés. */
    private array $operations = [];
    private int $next = 0;
    private string $token = '';

    public function send(string $method, string $url, array $headers, string $body, int $maxBytes): array
    {
        $this->requests[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body];
        $parts = (array) parse_url($url);
        $host = (string) ($parts['host'] ?? '');
        $path = (string) ($parts['path'] ?? '');
        if ($host === 'login.microsoftonline.com') {
            return $this->tokenAnswer($method, $path, $headers, $body);
        }
        if (str_ends_with($host, '.blob.core.windows.net')) {
            return $this->blob($method, $path, $headers, $maxBytes);
        }
        if ($host !== 'management.azure.com') {
            return [404, [], ''];
        }
        if ($this->forced !== null) {
            return $this->forced;
        }
        if (($headers['Authorization'] ?? '') !== 'Bearer ' . $this->token || $this->token === '') {
            return self::error(401, 'InvalidAuthenticationToken');
        }
        parse_str((string) ($parts['query'] ?? ''), $query);
        if (($query['api-version'] ?? '') === '') {
            return self::error(400, 'MissingApiVersionParameter');
        }
        $pattern = '#^/subscriptions/([0-9a-f-]{36})/providers/Microsoft\.CostManagement/(.+)$#';
        if (preg_match($pattern, $path, $m) !== 1) {
            return self::error(404, 'NotFound');
        }
        if ($m[1] === self::DENIED_SUBSCRIPTION) {
            return self::error(403, 'AuthorizationFailed');
        }
        if ($m[1] !== self::SUBSCRIPTION) {
            return self::error(404, 'SubscriptionNotFound');
        }
        if ($method === 'POST' && $m[2] === 'generateCostDetailsReport') {
            return $this->generate($body);
        }
        if ($method === 'GET' && preg_match('#^costDetailsOperationResults/(op-\d+)$#', $m[2], $op) === 1) {
            return $this->poll($op[1]);
        }

        return self::error(404, 'NotFound');
    }

    /**
     * @param array<string, string> $headers
     * @return array{0: int, 1: array<string, string>, 2: string}
     */
    private function tokenAnswer(string $method, string $path, array $headers, string $body): array
    {
        parse_str($body, $form);
        if ($method !== 'POST' || ($headers['Content-Type'] ?? '') !== 'application/x-www-form-urlencoded') {
            return self::tokenError('invalid_request', 900144);
        }
        if ($path !== '/' . self::TENANT . '/oauth2/v2.0/token') {
            return self::tokenError('invalid_request', 90002);
        }
        if (
            ($form['grant_type'] ?? '') !== 'client_credentials'
            || ($form['scope'] ?? '') !== $this->scope
        ) {
            return self::tokenError('invalid_scope', 70011);
        }
        if (($form['client_id'] ?? '') !== self::CLIENT_ID) {
            return self::tokenError('unauthorized_client', 700016);
        }
        if (($form['client_secret'] ?? '') !== self::SECRET) {
            return self::tokenError('invalid_client', 7000215);
        }
        $this->token = 'eyJ0eXAiOiJKV1QifQ.fake-token-' . (count($this->requests));

        return [200, ['content-type' => 'application/json'], (string) json_encode([
            'token_type'   => 'Bearer',
            'expires_in'   => 3599,
            'access_token' => $this->token,
        ])];
    }

    /**
     * @return array{0: int, 1: array<string, string>, 2: string}
     */
    private function generate(string $body): array
    {
        $request = json_decode($body, true);
        $start = is_array($request) ? (string) ($request['timePeriod']['start'] ?? '') : '';
        $end = is_array($request) ? (string) ($request['timePeriod']['end'] ?? '') : '';
        $metric = is_array($request) ? (string) ($request['metric'] ?? 'ActualCost') : '';
        if (
            !in_array($metric, ['ActualCost', 'AmortizedCost'], true)
            || preg_match('/^\d{4}-\d{2}-\d{2}$/', $start) !== 1
            || preg_match('/^\d{4}-\d{2}-\d{2}$/', $end) !== 1
            || $end < $start
            || (strtotime($end) - strtotime($start)) > 31 * 86400
        ) {
            return self::error(400, 'BadRequest');
        }
        $id = 'op-' . (++$this->next);
        $this->operations[$id] = ['month' => substr($start, 0, 7), 'polls' => 0];

        return [202, [
            'location'    => $this->location($id),
            'retry-after' => (string) self::RETRY,
        ], ''];
    }

    /**
     * @return array{0: int, 1: array<string, string>, 2: string}
     */
    private function poll(string $id): array
    {
        if (!isset($this->operations[$id])) {
            return self::error(404, 'NotFound');
        }
        if ($this->operations[$id]['polls']++ < $this->pollsBeforeReady) {
            return [202, ['location' => $this->location($id), 'retry-after' => (string) self::RETRY], ''];
        }
        $month = $this->operations[$id]['month'];
        $status = $month === self::EMPTY_MONTH ? 'NoDataFound' : $this->status;
        $answer = [
            'id'     => '/subscriptions/' . self::SUBSCRIPTION
                . '/providers/Microsoft.CostManagement/costDetailsOperationResults/' . $id,
            'name'   => $id,
            'status' => $status,
        ];
        if ($status === 'Completed') {
            $blobs = [];
            foreach ([1, 2] as $part) {
                $blobs[] = [
                    'blobLink'  => 'https://ccmreportstorageeastus.blob.core.windows.net/armreports/00000/'
                        . $id . '-' . $part . '?sv=2020-05-31&sr=b&sig=abcd',
                    'byteCount' => strlen($this->csv($month, $part)),
                ];
            }
            $answer['manifest'] = [
                'manifestVersion' => '2025-03-01',
                'dataFormat'      => 'Csv',
                'blobCount'       => 2,
                'byteCount'       => array_sum(array_column($blobs, 'byteCount')),
                'compressData'    => false,
                'blobs'           => $blobs,
            ];
            $answer['validTill'] = '2026-12-31T08:08:46.1973252Z';
        }

        return [200, ['content-type' => 'application/json'], (string) json_encode($answer)];
    }

    /**
     * @param array<string, string> $headers
     * @return array{0: int, 1: array<string, string>, 2: string}
     */
    private function blob(string $method, string $path, array $headers, int $maxBytes): array
    {
        // Lien signé (SAS) : un jeton d'Azure Resource Manager n'a rien à faire ici.
        if ($method !== 'GET' || isset($headers['Authorization'])) {
            return [403, [], 'AuthenticationFailed'];
        }
        if (preg_match('#^/armreports/00000/(op-\d+)-([12])$#', $path, $m) !== 1 || !isset($this->operations[$m[1]])) {
            return [404, [], 'BlobNotFound'];
        }

        $csv = $this->csv($this->operations[$m[1]]['month'], (int) $m[2]);

        return [200, ['content-type' => 'text/csv'], substr($csv, 0, $maxBytes + 1)];
    }

    /** Partie de rapport (colonnes Microsoft Customer Agreement de la documentation). */
    public function csv(string $month, int $part): string
    {
        $lines = ['billingAccountId,billingProfileId,invoiceSectionId,subscriptionId,subscriptionName,date,'
            . 'meterCategory,productName,resourceId,chargeType,pricingModel,costInBillingCurrency,'
            . 'billingCurrency,tags'];
        $last = (int) date('t', (int) strtotime($month . '-01'));
        [$from, $to] = $part === 1 ? [1, 12] : [13, $last];
        for ($day = $from; $day <= $to; $day++) {
            $date = $part === 1
                ? sprintf('%02d/%02d/%s', (int) substr($month, 5, 2), $day, substr($month, 0, 4))
                : sprintf('%s-%02d', $month, $day);
            foreach (self::SERVICES as $service => $cost) {
                $resource = '/subscriptions/' . self::SUBSCRIPTION . '/resourceGroups/rg-finops/providers/'
                    . ($service === 'Storage'
                        ? 'Microsoft.Storage/storageAccounts/stfinops'
                        : 'Microsoft.Compute/virtualMachines/vm-finops');
                $lines[] = implode(',', [
                    '12345678', 'AAAA-BBBB-CCC-DDD', 'EEEE-FFFF-GGG-HHH', self::SUBSCRIPTION, 'finops-test-azure',
                    $date, $service, $service . ' product', $resource, 'Usage', 'OnDemand', $cost, 'EUR',
                    '"{""env"": ""test""}"',
                ]);
            }
        }

        return implode("\n", $lines) . "\n";
    }

    private function location(string $id): string
    {
        return 'https://management.azure.com/subscriptions/' . self::SUBSCRIPTION
            . '/providers/Microsoft.CostManagement/costDetailsOperationResults/' . $id . '?api-version=2025-03-01';
    }

    /**
     * @return array{0: int, 1: array<string, string>, 2: string}
     */
    public static function error(int $status, string $code): array
    {
        return [$status, ['content-type' => 'application/json'], (string) json_encode([
            'error' => ['code' => $code, 'message' => 'finops-detail-7f3a ' . $code],
        ])];
    }

    /**
     * @return array{0: int, 1: array<string, string>, 2: string}
     */
    private static function tokenError(string $error, int $code): array
    {
        return [400, ['content-type' => 'application/json'], (string) json_encode([
            'error'             => $error,
            'error_description' => 'AADSTS' . $code . ': finops-detail-7f3a',
            'error_codes'       => [$code],
            'timestamp'         => '2026-12-27 02:02:12Z',
            'trace_id'          => '0000aaaa-11bb-cccc-dd22-eeeeee333333',
            'correlation_id'    => 'aaaa0000-bb11-2222-33cc-444444dddddd',
        ])];
    }
}
