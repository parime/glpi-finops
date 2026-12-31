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

use GlpiPlugin\Finops\Compat\Http;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;

/**
 * Transport réel : client HTTP livré avec GLPI, derrière le proxy de la configuration de GLPI.
 * Seulement des POST vers une adresse fixe (Cost Explorer, API OUTSCALE), sans suivre de redirection.
 * En GLPI 11, une adresse refusée par la liste d'adresses autorisées côté serveur de GLPI
 * (GLPI_SERVERSIDE_URL_ALLOWLIST ; protocole et hôte, voir Compat\Http::allowlistUrl()) n'est
 * jamais appelée (motif R_URL_NOT_ALLOWED).
 */
final class GuzzleCeTransport implements CeTransport
{
    private Client $client;

    public function __construct()
    {
        global $CFG_GLPI;

        $options = ['timeout' => 60, 'connect_timeout' => 5, 'http_errors' => false, 'allow_redirects' => false];
        $options += Http::proxyOption((array) $CFG_GLPI);
        $this->client = new Client($options);
    }

    public function post(string $url, array $headers, string $body): array
    {
        if (method_exists(\Toolbox::class, 'isUrlSafe') && !\Toolbox::isUrlSafe(Http::allowlistUrl($url))) {
            throw new AwsException(AwsException::R_URL_NOT_ALLOWED);
        }
        try {
            $response = $this->client->request('POST', $url, ['headers' => $headers, 'body' => $body]);
        } catch (GuzzleException $e) {
            throw new AwsException(AwsException::R_NETWORK, $e::class);
        }

        return [$response->getStatusCode(), (string) $response->getBody()];
    }
}
