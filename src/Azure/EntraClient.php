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
 * Socle des clients en lecture seule d'une API de Microsoft (Azure Cost Management et Advisor,
 * Microsoft Graph), authentifiés par une application de Microsoft Entra ID (flux « client
 * credentials ») : contrôle des identifiants, jeton, appels comptés et bornés, réponses JSON.
 *
 * Jeton : POST https://login.microsoftonline.com/{tenant}/oauth2/v2.0/token, corps
 * application/x-www-form-urlencoded (client_id, scope, client_secret, grant_type
 * client_credentials), réponse { token_type, expires_in, access_token } :
 * https://learn.microsoft.com/en-us/entra/identity-platform/v2-oauth2-client-creds-grant-flow#get-a-token
 *
 * Le secret n'est envoyé qu'à login.microsoftonline.com ; chaque client n'envoie le jeton qu'à l'hôte
 * officiel de son API.
 */
abstract class EntraClient
{
    public const LOGIN_HOST = 'login.microsoftonline.com';

    /** GUID d'un abonnement, d'une application ou d'un locataire. */
    public const GUID_PATTERN = '/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/';
    /** Locataire : GUID ou nom de domaine (paramètre « tenant » de la documentation). */
    public const TENANT_PATTERN = '/^([0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}'
        . '|[A-Za-z0-9]([A-Za-z0-9-]{0,62})(\.[A-Za-z0-9]([A-Za-z0-9-]{0,62}))+)$/';
    /** Secret client : aucun format publié ; caractères visibles seulement, longueur bornée. */
    public const SECRET_PATTERN = '/^[\x21-\x7E]{8,256}$/';

    /** Taille maximale des réponses JSON (jeton, suivi). */
    protected const JSON_MAX_BYTES = 1048576;

    private int $calls = 0;
    private string $token = '';

    public function __construct(
        private readonly AzureTransport $transport,
        private readonly string $tenantId,
        private readonly string $clientId,
        private readonly string $clientSecret,
        private readonly int $maxCalls
    ) {
        if (
            preg_match(self::TENANT_PATTERN, $tenantId) !== 1
            || preg_match(self::GUID_PATTERN, $clientId) !== 1
            || preg_match(self::SECRET_PATTERN, $clientSecret) !== 1
        ) {
            throw new AzureException(AzureException::R_KEYS);
        }
    }

    /** Portée du jeton : l'API visée, suivie de « /.default ». */
    abstract protected function scope(): string;

    /** Appels déjà faits par ce client. */
    public function calls(): int
    {
        return $this->calls;
    }

    /** Jeton d'accès de l'API visée par scope() (un appel, puis gardé pour la lecture). */
    public function token(): string
    {
        if ($this->token !== '') {
            return $this->token;
        }
        $url = 'https://' . self::LOGIN_HOST . '/' . rawurlencode($this->tenantId) . '/oauth2/v2.0/token';
        $body = http_build_query([
            'client_id'     => $this->clientId,
            'scope'         => $this->scope(),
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
     * Objet JSON lu par GET avec le jeton. L'appelant a vérifié l'adresse.
     *
     * @return array<string, mixed>
     */
    protected function getJson(string $url, int $maxBytes = self::JSON_MAX_BYTES): array
    {
        $headers = ['Authorization' => 'Bearer ' . $this->token(), 'Accept' => 'application/json'];
        [$status, , $answer] = $this->call('GET', $url, $headers, '', $maxBytes);

        return self::jsonAnswer($status, $answer);
    }

    /**
     * Corps d'une réponse 200 ; toute autre réponse lève l'exception de son code d'erreur.
     *
     * @return array<string, mixed>
     */
    protected static function jsonAnswer(int $status, string $answer): array
    {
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
     * @param array<string, string> $headers
     * @return array{0: int, 1: array<string, string>, 2: string}
     */
    protected function call(string $method, string $url, array $headers, string $body, int $maxBytes): array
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
    protected static function decode(string $body): array
    {
        try {
            $decoded = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }

        return is_array($decoded) && !array_is_list($decoded) ? $decoded : [];
    }
}
