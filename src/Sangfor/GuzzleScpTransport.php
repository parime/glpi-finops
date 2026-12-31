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

namespace GlpiPlugin\Finops\Sangfor;

use GlpiPlugin\Finops\Compat\Http;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;

/**
 * Transport réel : client HTTP livré avec GLPI, derrière le proxy de la configuration de GLPI, sans
 * suivre de redirection. Le certificat de SCP est vérifié, sauf si l'administrateur a coché
 * explicitement « certificat auto-signé accepté » pour cette plateforme.
 * En GLPI 11, une adresse refusée par la liste d'adresses autorisées côté serveur de GLPI
 * (GLPI_SERVERSIDE_URL_ALLOWLIST ; protocole et hôte, voir Compat\Http::allowlistUrl()) n'est
 * jamais appelée (motif R_URL_NOT_ALLOWED).
 */
final class GuzzleScpTransport implements ScpTransport
{
    /** Erreurs cURL d'une négociation TLS refusée (certificat inconnu, expiré, nom différent...). */
    private const TLS_ERRNO = [35, 51, 53, 54, 58, 59, 60, 64, 66, 77, 80, 82, 83, 90, 91];

    private Client $client;

    public function __construct(bool $allowSelfSigned = false)
    {
        global $CFG_GLPI;

        $options = [
            'timeout'         => 60,
            'connect_timeout' => 10,
            'http_errors'     => false,
            'allow_redirects' => false,
            'verify'          => !$allowSelfSigned,
        ];
        $options += Http::proxyOption((array) $CFG_GLPI);
        $this->client = new Client($options);
    }

    public function request(string $method, string $url, array $headers, string $body = ''): array
    {
        if (method_exists(\Toolbox::class, 'isUrlSafe') && !\Toolbox::isUrlSafe(Http::allowlistUrl($url))) {
            throw new ScpException(ScpException::R_URL_NOT_ALLOWED);
        }
        $options = ['headers' => $headers];
        if ($body !== '') {
            $options['body'] = $body;
        }
        try {
            $response = $this->client->request($method, $url, $options);
        } catch (ConnectException | RequestException $e) {
            // Un certificat refusé (cURL 60) arrive en RequestException, un refus de connexion en ConnectException.
            $errno = (int) ($e->getHandlerContext()['errno'] ?? 0);
            throw new ScpException(
                in_array($errno, self::TLS_ERRNO, true) ? ScpException::R_TLS : ScpException::R_NETWORK,
                'cURL ' . $errno
            );
        } catch (GuzzleException $e) {
            throw new ScpException(ScpException::R_NETWORK, $e::class);
        }

        return [$response->getStatusCode(), (string) $response->getBody()];
    }
}
