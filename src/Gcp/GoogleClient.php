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

namespace GlpiPlugin\Finops\Gcp;

use GlpiPlugin\Finops\Azure\AzureException;
use GlpiPlugin\Finops\Azure\AzureTransport;

/**
 * Appels en lecture à Google Cloud avec un compte de service, communs à BigQuery et à Recommender : jeton
 * OAuth 2.0 (https://developers.google.com/identity/protocols/oauth2/service-account#httprest) puis envoi
 * par le transport HTTPS du plugin.
 */
abstract class GoogleClient
{
    /** Portée du jeton demandé. */
    protected const SCOPE = ServiceAccountKey::SCOPE;
    /** Une page fait 10 Mo au plus d'après Google (BigQuery). */
    private const MAX_BYTES = 20971520;

    private string $token = '';

    public function __construct(
        private readonly AzureTransport $transport,
        private readonly ServiceAccountKey $key,
        private readonly int $now,
    ) {
    }

    /** Jeton d'accès, demandé une fois par lecture et jamais enregistré. */
    protected function token(): string
    {
        if ($this->token !== '') {
            return $this->token;
        }
        [$status, $answer] = $this->send('POST', ServiceAccountKey::TOKEN_URL, [
            'Content-Type' => 'application/x-www-form-urlencoded',
            'Accept'       => 'application/json',
        ], http_build_query([
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion'  => $this->key->assertion($this->now, static::SCOPE),
        ]));
        if ($status !== 200) {
            throw GcpException::fromToken($status);
        }
        $token = $answer['access_token'] ?? null;
        if (!is_string($token) || preg_match('/^[\x21-\x7E]{1,16384}$/D', $token) !== 1) {
            throw new GcpException(GcpException::R_RESPONSE, 'token');
        }

        return $this->token = $token;
    }

    /**
     * @param array<string, string> $headers
     * @return array{0: int, 1: array<string, mixed>|null} Code HTTP et objet JSON (null s'il est illisible).
     */
    protected function send(string $method, string $url, array $headers, string $body): array
    {
        try {
            [$status, , $text] = $this->transport->send($method, $url, $headers, $body, self::MAX_BYTES);
        } catch (AzureException $e) {
            // Transport commun : seuls ses motifs réseau et adresse refusée arrivent ici, de même nom.
            throw new GcpException($e->reason);
        }
        $answer = json_decode($text, true, 64);

        return [$status, is_array($answer) ? $answer : null];
    }
}
