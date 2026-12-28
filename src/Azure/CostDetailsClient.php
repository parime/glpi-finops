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

namespace GlpiPlugin\Finops\Azure;

/**
 * Client en lecture seule de l'API Cost Details d'Azure Cost Management, authentifié par un
 * principal de service (flux « client credentials » de Microsoft Entra ID). Trois sortes d'appels,
 * tous comptés et bornés par lecture : jeton, demande et suivi du rapport, téléchargement.
 *
 * Sources officielles :
 * - jeton : POST https://login.microsoftonline.com/{tenant}/oauth2/v2.0/token, corps
 *   application/x-www-form-urlencoded (client_id, scope, client_secret, grant_type
 *   client_credentials), réponse { token_type, expires_in, access_token } :
 *   https://learn.microsoft.com/en-us/entra/identity-platform/v2-oauth2-client-creds-grant-flow#get-a-token ;
 * - portée d'Azure Resource Manager avec la double barre « https://management.azure.com//.default » :
 *   https://learn.microsoft.com/en-us/entra/identity-platform/scopes-oidc#trailing-slash-and-default ;
 * - demande du rapport : POST https://management.azure.com/{scope}/providers/Microsoft.CostManagement/
 *   generateCostDetailsReport?api-version=2025-03-01, corps { metric, timePeriod { start, end } },
 *   réponse 202 avec Location et Retry-After, 200 quand le rapport est prêt, 204 sans contenu :
 *   https://learn.microsoft.com/en-us/rest/api/cost-management/generate-cost-details-report/create-operation ;
 * - suivi : GET de l'adresse Location (costDetailsOperationResults), 202 tant que le rapport se
 *   prépare, puis 200 avec status (Completed, NoDataFound, Failed) et manifest.blobs[].blobLink :
 *   https://learn.microsoft.com/en-us/rest/api/cost-management/generate-cost-details-report/get-operation-results ;
 * - attendre la durée de Retry-After avant de relancer le suivi :
 *   https://learn.microsoft.com/en-us/azure/cost-management-billing/automate/get-small-usage-datasets-on-demand
 *
 * Seuls trois hôtes sont appelés : login.microsoftonline.com (jeton), management.azure.com (le
 * jeton n'est envoyé qu'à lui) et un compte de stockage *.blob.core.windows.net (lien signé du
 * rapport, sans le jeton), d'après l'exemple de blobLink de la référence de l'API.
 */
final class CostDetailsClient
{
    public const LOGIN_HOST = 'login.microsoftonline.com';
    public const MANAGEMENT = 'https://management.azure.com';
    public const SCOPE = 'https://management.azure.com//.default';
    public const API_VERSION = '2025-03-01';

    public const METRIC_ACTUAL = 'ActualCost';
    public const METRIC_AMORTIZED = 'AmortizedCost';
    public const METRICS = [self::METRIC_ACTUAL, self::METRIC_AMORTIZED];

    /** GUID d'un abonnement, d'une application ou d'un locataire. */
    public const GUID_PATTERN = '/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/';
    /** Locataire : GUID ou nom de domaine (paramètre « tenant » de la documentation). */
    public const TENANT_PATTERN = '/^([0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}'
        . '|[A-Za-z0-9]([A-Za-z0-9-]{0,62})(\.[A-Za-z0-9]([A-Za-z0-9-]{0,62}))+)$/';
    /** Secret client : aucun format publié ; caractères visibles seulement, longueur bornée. */
    public const SECRET_PATTERN = '/^[\x21-\x7E]{8,256}$/';
    /** Hôte du lien de téléchargement d'un rapport. */
    public const BLOB_HOST_PATTERN = '/^[a-z0-9]{3,24}\.blob\.core\.windows\.net$/';

    /**
     * Recommandations d'Azure Advisor (issue #132) : même jeton et même principal de service que
     * Cost Details (le rôle Cost Management Reader comprend Microsoft.Advisor/recommendations/read,
     * https://learn.microsoft.com/en-us/azure/role-based-access-control/built-in-roles/management-and-governance#cost-management-reader).
     * Opération « Recommendations - List », en lecture seule (generateRecommendations n'est jamais
     * appelé) : https://learn.microsoft.com/en-us/rest/api/advisor/recommendations/list
     */
    public const ADVISOR_API_VERSION = '2026-10-01';
    public const ADVISOR_FILTER = "Category eq 'Cost'";

    /** Taille maximale des réponses JSON (jeton, suivi). */
    private const JSON_MAX_BYTES = 1048576;

    private int $calls = 0;
    private string $token = '';

    public function __construct(
        private readonly AzureTransport $transport,
        private readonly string $tenantId,
        private readonly string $clientId,
        private readonly string $clientSecret,
        private readonly string $subscriptionId,
        private readonly int $maxCalls
    ) {
        if (
            preg_match(self::TENANT_PATTERN, $tenantId) !== 1
            || preg_match(self::GUID_PATTERN, $clientId) !== 1
            || preg_match(self::SECRET_PATTERN, $clientSecret) !== 1
            || preg_match(self::GUID_PATTERN, $subscriptionId) !== 1
        ) {
            throw new AzureException(AzureException::R_KEYS);
        }
    }

    /** Appels déjà faits par ce client. */
    public function calls(): int
    {
        return $this->calls;
    }

    /** Adresse de demande du rapport, pour l'abonnement réglé. */
    public function generateUrl(): string
    {
        return self::MANAGEMENT . '/subscriptions/' . strtolower($this->subscriptionId)
            . '/providers/Microsoft.CostManagement/generateCostDetailsReport?api-version=' . self::API_VERSION;
    }

    /** Première page des recommandations de coût d'Azure Advisor de l'abonnement réglé. */
    public function advisorUrl(): string
    {
        return self::MANAGEMENT . '/subscriptions/' . strtolower($this->subscriptionId)
            . '/providers/Microsoft.Advisor/recommendations?' . http_build_query([
                'api-version' => self::ADVISOR_API_VERSION,
                '$filter'     => self::ADVISOR_FILTER,
            ], '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Une page de recommandations d'Azure Advisor (première page ou lien « nextLink » reçu) ; seules
     * les adresses de cette opération pour l'abonnement réglé sont appelées.
     *
     * @return array<string, mixed>
     */
    public function advisorPage(string $url): array
    {
        if (!$this->isAdvisorUrl($url)) {
            throw new AzureException(AzureException::R_RESPONSE, 'nextLink');
        }
        $headers = ['Authorization' => 'Bearer ' . $this->token(), 'Accept' => 'application/json'];
        [$status, , $answer] = $this->call('GET', $url, $headers, '', self::JSON_MAX_BYTES);
        $decoded = self::decode($answer);
        if ($status !== 200) {
            $error = $decoded['error'] ?? null;
            $code = AzureException::code(is_array($error) ? ($error['code'] ?? null) : null);
            throw AzureException::fromApi($status, $code);
        }
        if ($decoded === []) {
            throw new AzureException(AzureException::R_RESPONSE, 'HTTP 200');
        }

        return $decoded;
    }

    /**
     * Adresse de l'opération Recommendations - List de l'abonnement réglé : HTTPS, hôte
     * management.azure.com, sans port ni identifiants.
     */
    public function isAdvisorUrl(string $url): bool
    {
        $parts = parse_url($url);
        $path = '/subscriptions/' . strtolower($this->subscriptionId) . '/providers/Microsoft.Advisor/recommendations';

        return is_array($parts)
            && ($parts['scheme'] ?? '') === 'https'
            && strtolower($parts['host'] ?? '') === 'management.azure.com'
            && !isset($parts['port'])
            && !isset($parts['user'])
            && strcasecmp($parts['path'] ?? '', $path) === 0
            && strlen($url) <= 4096;
    }

    /** Jeton d'accès d'Azure Resource Manager (un appel, puis gardé pour la lecture). */
    public function token(): string
    {
        if ($this->token !== '') {
            return $this->token;
        }
        $url = 'https://' . self::LOGIN_HOST . '/' . rawurlencode($this->tenantId) . '/oauth2/v2.0/token';
        $body = http_build_query([
            'client_id'     => $this->clientId,
            'scope'         => self::SCOPE,
            'client_secret' => $this->clientSecret,
            'grant_type'    => 'client_credentials',
        ], '', '&', PHP_QUERY_RFC3986);
        [$status, , $answer] = $this->call('POST', $url, [
            'Content-Type' => 'application/x-www-form-urlencoded',
            'Accept'       => 'application/json',
        ], $body, self::JSON_MAX_BYTES);
        $decoded = self::decode($answer);
        if ($status !== 200) {
            throw AzureException::fromToken($status, AzureException::code($decoded['error'] ?? null));
        }
        $token = $decoded['access_token'] ?? null;
        if (
            !is_string($token) || $token === '' || strlen($token) > 16384
            || strcasecmp((string) ($decoded['token_type'] ?? ''), 'Bearer') !== 0
            || preg_match('/^[\x21-\x7E]+$/', $token) !== 1
        ) {
            throw new AzureException(AzureException::R_RESPONSE, 'token');
        }
        $this->token = $token;

        return $token;
    }

    /**
     * Demande d'un rapport Cost Details.
     *
     * @return array{state: string, location: string, retry: int, result: array<string, mixed>}
     *     state : « pending » (202, suivre location après retry secondes), « done » (200, result),
     *     « empty » (204).
     */
    public function generate(string $start, string $end, string $metric): array
    {
        $body = (string) json_encode([
            'metric'     => in_array($metric, self::METRICS, true) ? $metric : self::METRIC_ACTUAL,
            'timePeriod' => ['start' => $start, 'end' => $end],
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        return $this->operation('POST', $this->generateUrl(), $body);
    }

    /**
     * Suivi d'un rapport demandé (adresse Location reçue de generate() ou d'un suivi précédent).
     *
     * @return array{state: string, location: string, retry: int, result: array<string, mixed>}
     */
    public function poll(string $location): array
    {
        if (!self::isOperationUrl($location)) {
            throw new AzureException(AzureException::R_RESPONSE, 'Location');
        }

        return $this->operation('GET', $location, '');
    }

    /** Téléchargement d'une partie du rapport (lien signé, sans le jeton). */
    public function download(string $blobLink, int $maxBytes): string
    {
        if (!self::isBlobUrl($blobLink)) {
            throw new AzureException(AzureException::R_RESPONSE, 'blobLink');
        }
        [$status, , $content] = $this->call('GET', $blobLink, [], '', $maxBytes);
        if ($status !== 200) {
            throw new AzureException(
                $status >= 500 ? AzureException::R_SERVER : AzureException::R_RESPONSE,
                'blob HTTP ' . $status
            );
        }
        if (strlen($content) > $maxBytes) {
            throw new AzureException(AzureException::R_TOO_LARGE);
        }

        return $content;
    }

    /** Adresse de suivi acceptée : HTTPS, hôte management.azure.com, sans port ni identifiants. */
    public static function isOperationUrl(string $url): bool
    {
        $parts = parse_url($url);

        return is_array($parts)
            && ($parts['scheme'] ?? '') === 'https'
            && strtolower($parts['host'] ?? '') === 'management.azure.com'
            && !isset($parts['port'])
            && !isset($parts['user'])
            && str_contains($parts['path'] ?? '', '/providers/Microsoft.CostManagement/')
            && strlen($url) <= 2048;
    }

    /** Lien de téléchargement accepté : HTTPS vers un compte de stockage Azure, sans port ni identifiants. */
    public static function isBlobUrl(string $url): bool
    {
        $parts = parse_url($url);

        return is_array($parts)
            && ($parts['scheme'] ?? '') === 'https'
            && preg_match(self::BLOB_HOST_PATTERN, strtolower($parts['host'] ?? '')) === 1
            && !isset($parts['port'])
            && !isset($parts['user'])
            && strlen($url) <= 4096;
    }

    /**
     * @return array{state: string, location: string, retry: int, result: array<string, mixed>}
     */
    private function operation(string $method, string $url, string $body): array
    {
        $headers = ['Authorization' => 'Bearer ' . $this->token(), 'Accept' => 'application/json'];
        if ($body !== '') {
            $headers['Content-Type'] = 'application/json';
        }
        [$status, $responseHeaders, $answer] = $this->call($method, $url, $headers, $body, self::JSON_MAX_BYTES);
        if ($status === 202) {
            $location = $responseHeaders['location'] ?? $url;
            if (!self::isOperationUrl($location)) {
                throw new AzureException(AzureException::R_RESPONSE, 'Location');
            }

            return [
                'state'    => 'pending',
                'location' => $location,
                'retry'    => self::retryAfter($responseHeaders['retry-after'] ?? ''),
                'result'   => [],
            ];
        }
        if ($status === 204) {
            return ['state' => 'empty', 'location' => '', 'retry' => 0, 'result' => []];
        }
        $decoded = self::decode($answer);
        if ($status !== 200) {
            $error = $decoded['error'] ?? null;
            $code = AzureException::code(is_array($error) ? ($error['code'] ?? null) : null);
            throw AzureException::fromApi($status, $code);
        }
        if ($decoded === []) {
            throw new AzureException(AzureException::R_RESPONSE, 'HTTP 200');
        }

        return ['state' => 'done', 'location' => '', 'retry' => 0, 'result' => $decoded];
    }

    /** Délai Retry-After en secondes (entier), borné entre 1 seconde et 1 heure ; 30 s s'il manque. */
    public static function retryAfter(string $value): int
    {
        $value = trim($value);

        return preg_match('/^\d{1,6}$/', $value) === 1 ? max(1, min(3600, (int) $value)) : 30;
    }

    /**
     * @param array<string, string> $headers
     * @return array{0: int, 1: array<string, string>, 2: string}
     */
    private function call(string $method, string $url, array $headers, string $body, int $maxBytes): array
    {
        if ($this->calls >= $this->maxCalls) {
            throw new AzureException(AzureException::R_TOO_MUCH);
        }
        $this->calls++;

        return $this->transport->send($method, $url, $headers, $body, $maxBytes);
    }

    /**
     * Objet JSON décodé ; [] si le corps n'est pas un objet JSON.
     *
     * @return array<string, mixed>
     */
    private static function decode(string $body): array
    {
        try {
            $decoded = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }

        return is_array($decoded) && !array_is_list($decoded) ? $decoded : [];
    }
}
