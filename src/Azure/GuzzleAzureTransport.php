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

use GlpiPlugin\Finops\Compat\Http;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;

/**
 * Transport réel : client HTTP livré avec GLPI, derrière le proxy de la configuration de GLPI,
 * sans suivre de redirection. Les adresses sont vérifiées avant l'appel par CostDetailsClient
 * (hôtes fixes de Microsoft). En GLPI 11, une adresse refusée par la liste d'adresses autorisées
 * côté serveur de GLPI (GLPI_SERVERSIDE_URL_ALLOWLIST ; voir Compat\Http::allowlistUrl()) n'est
 * jamais appelée (motif R_URL_NOT_ALLOWED).
 */
final class GuzzleAzureTransport implements AzureTransport
{
    private Client $client;

    /**
     * @param bool $allowSelfSigned Certificat non vérifié, sur choix explicite de l'administrateur.
     * @param bool $rawBody Corps tel qu'il est stocké, sans décompresser un objet marqué « gzip ».
     * @param int|null $maxSeconds Durée totale au plus d'une réponse ; sinon 120 secondes sans donnée reçue.
     */
    public function __construct(
        bool $allowSelfSigned = false,
        bool $rawBody = false,
        private readonly ?int $maxSeconds = null
    ) {
        global $CFG_GLPI;

        $options = ['timeout' => $maxSeconds ?? 120, 'connect_timeout' => 5, 'http_errors' => false,
            'allow_redirects' => false, 'verify' => !$allowSelfSigned, 'decode_content' => !$rawBody];
        $options += Http::proxyOption((array) $CFG_GLPI);
        $this->client = new Client($options);
    }

    public function send(string $method, string $url, array $headers, string $body, int $maxBytes): array
    {
        if (method_exists(\Toolbox::class, 'isUrlSafe') && !\Toolbox::isUrlSafe(Http::allowlistUrl($url))) {
            throw new AzureException(AzureException::R_URL_NOT_ALLOWED);
        }
        $options = ['headers' => $headers, 'stream' => true];
        if ($body !== '') {
            $options['body'] = $body;
        }
        $deadline = $this->maxSeconds === null ? INF : microtime(true) + $this->maxSeconds;
        try {
            $response = $this->client->request($method, $url, $options);
            $stream = $response->getBody();
            $content = '';
            while (!$stream->eof() && strlen($content) <= $maxBytes) {
                $content .= $stream->read(65536);
                if (microtime(true) > $deadline) {
                    $stream->close();
                    throw new AzureException(AzureException::R_NETWORK, 'timeout');
                }
            }
            $stream->close();
        } catch (GuzzleException $e) {
            throw new AzureException(AzureException::R_NETWORK, $e::class);
        } catch (\RuntimeException $e) {
            throw new AzureException(AzureException::R_NETWORK, $e::class);
        }
        $responseHeaders = [];
        foreach ($response->getHeaders() as $name => $values) {
            $responseHeaders[strtolower((string) $name)] = implode(', ', $values);
        }

        return [$response->getStatusCode(), $responseHeaders, $content];
    }
}
