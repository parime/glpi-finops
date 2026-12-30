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
 * Client BigQuery en lecture seule, authentifié par un compte de service. Deux hôtes seulement :
 * oauth2.googleapis.com (jeton) et bigquery.googleapis.com (API). Documentation officielle suivie :
 * - jeton : https://developers.google.com/identity/protocols/oauth2/service-account#httprest
 * - table : https://docs.cloud.google.com/bigquery/docs/reference/rest/v2/tables/get
 * - requête : https://docs.cloud.google.com/bigquery/docs/reference/rest/v2/jobs/query
 * - pages suivantes : https://docs.cloud.google.com/bigquery/docs/reference/rest/v2/jobs/getQueryResults
 *
 * Une requête est facturée au volume lu : maximumBytesBilled est toujours envoyé, la requête échoue
 * sans être facturée au-delà. L'échange avec le serveur passe par le transport HTTPS commun du plugin.
 */
final class BigQueryClient
{
    public const API = 'https://bigquery.googleapis.com/bigquery/v2/projects/';
    public const PAGE_SIZE = 5000;
    /** Lignes de coût au plus par lecture (gardées en mémoire jusqu'à l'écriture). */
    public const MAX_ROWS = 50000;
    /** Attente du résultat : durée demandée à chaque appel et nombre d'appels sans résultat. */
    public const WAIT_MS = 20000;
    public const MAX_WAITS = 5;
    /** Une page fait 10 Mo au plus d'après Google. */
    private const MAX_BYTES = 20971520;

    private string $token = '';

    public function __construct(
        private readonly AzureTransport $transport,
        private readonly ServiceAccountKey $key,
        private readonly string $jobProject,
        private readonly int $now,
    ) {
    }

    /**
     * Description d'une table, sans lire ses données (gratuit).
     *
     * @return array<string, mixed>
     */
    public function table(BillingTable $table): array
    {
        return $this->call('GET', self::API . rawurlencode($table->project) . '/datasets/'
            . rawurlencode($table->dataset) . '/tables/' . rawurlencode($table->table) . '?view=BASIC');
    }

    /** Volume que la requête lirait, en octets : exécution à blanc, ni lancée ni facturée. */
    public function estimate(string $sql, string $location): int
    {
        $answer = $this->call('POST', $this->queriesUrl(), [
            'query' => $sql, 'useLegacySql' => false, 'dryRun' => true, 'location' => $location,
        ]);

        return self::bytes($answer['totalBytesProcessed'] ?? null)
            ?? throw new GcpException(GcpException::R_RESPONSE, 'totalBytesProcessed');
    }

    /**
     * Toutes les lignes du résultat, page par page, remises une à une pour ne pas les garder deux fois.
     *
     * @param callable(array<string, string>, int): void $receive Ligne (colonne => valeur, vide si NULL)
     *     et son numéro.
     * @return int Volume facturé, en octets.
     */
    public function readRows(string $sql, string $location, int $maxBytes, callable $receive): int
    {
        $answer = $this->call('POST', $this->queriesUrl(), [
            'query'              => $sql,
            'useLegacySql'       => false,
            'location'           => $location,
            'maxResults'         => self::PAGE_SIZE,
            'timeoutMs'          => self::WAIT_MS,
            'maximumBytesBilled' => (string) $maxBytes,
        ]);
        $billed = self::bytes($answer['totalBytesBilled'] ?? null)
            ?? self::bytes($answer['totalBytesProcessed'] ?? null) ?? 0;
        $results = $this->resultsUrl($answer);
        for ($wait = 0; ($answer['jobComplete'] ?? null) !== true; $wait++) {
            if ($wait >= self::MAX_WAITS || ($answer['jobComplete'] ?? null) !== false) {
                $complete = ($answer['jobComplete'] ?? null) === false;
                throw new GcpException($complete ? GcpException::R_TIMEOUT : GcpException::R_RESPONSE);
            }
            $answer = $this->call('GET', $results . '&timeoutMs=' . self::WAIT_MS);
            $billed = max($billed, self::bytes($answer['totalBytesProcessed'] ?? null) ?? 0);
        }
        $total = self::bytes($answer['totalRows'] ?? null)
            ?? throw new GcpException(GcpException::R_RESPONSE, 'totalRows');
        if ($total > self::MAX_ROWS) {
            throw new GcpException(GcpException::R_TOO_MUCH);
        }
        $names = self::columns($answer);
        $received = 0;
        $read = self::rows($answer, $names);
        $page = (string) ($answer['pageToken'] ?? '');
        while ($read !== []) {
            foreach ($read as $row) {
                $receive($row, ++$received);
            }
            if ($page === '') {
                break;
            }
            $answer = $this->call('GET', $results . '&pageToken=' . rawurlencode($page));
            $read = self::rows($answer, $names);
            $page = (string) ($answer['pageToken'] ?? '');
        }
        // Une page perdue fausserait les montants : mieux vaut ne rien écrire.
        if ($received !== $total) {
            throw new GcpException(GcpException::R_RESPONSE, 'rows');
        }

        return $billed;
    }

    private function queriesUrl(): string
    {
        return self::API . rawurlencode($this->jobProject) . '/queries';
    }

    /**
     * Adresse des résultats d'une requête, d'après sa référence.
     *
     * @param array<string, mixed> $answer
     */
    private function resultsUrl(array $answer): string
    {
        $job = is_array($answer['jobReference'] ?? null) ? $answer['jobReference'] : [];
        $id = (string) ($job['jobId'] ?? '');
        if (preg_match('/^[A-Za-z0-9_-]{1,1024}$/D', $id) !== 1) {
            throw new GcpException(GcpException::R_RESPONSE, 'jobId');
        }

        return $this->queriesUrl() . '/' . $id . '?' . http_build_query([
            'location'   => (string) ($job['location'] ?? $answer['location'] ?? ''),
            'maxResults' => self::PAGE_SIZE,
        ]);
    }

    /**
     * @param array<string, mixed> $answer
     * @return list<string>
     */
    private static function columns(array $answer): array
    {
        $names = [];
        foreach ($answer['schema']['fields'] ?? [] as $field) {
            $names[] = (string) ($field['name'] ?? '');
        }
        if ($names === []) {
            throw new GcpException(GcpException::R_RESPONSE, 'schema');
        }

        return $names;
    }

    /**
     * Lignes au format « f, v » de l'API : {"f": [{"v": "valeur"}, {"v": null}]}.
     *
     * @param array<string, mixed> $answer
     * @param list<string> $names
     * @return list<array<string, string>>
     */
    private static function rows(array $answer, array $names): array
    {
        $rows = [];
        foreach ($answer['rows'] ?? [] as $row) {
            $cells = is_array($row) ? $row['f'] ?? null : null;
            if (!is_array($cells) || count($cells) !== count($names)) {
                throw new GcpException(GcpException::R_RESPONSE, 'row');
            }
            $values = [];
            foreach (array_values($cells) as $position => $cell) {
                $value = is_array($cell) ? $cell['v'] ?? '' : '';
                $values[$names[$position]] = is_scalar($value) ? (string) $value : '';
            }
            $rows[] = $values;
        }

        return $rows;
    }

    /** Entier 64 bits, écrit en texte par l'API ; null s'il manque ou est illisible. */
    private static function bytes(mixed $value): ?int
    {
        return is_scalar($value) && preg_match('/^\d{1,18}$/D', (string) $value) === 1 ? (int) $value : null;
    }

    /**
     * @param array<string, mixed>|null $body
     * @return array<string, mixed>
     */
    private function call(string $method, string $url, ?array $body = null): array
    {
        $headers = ['Authorization' => 'Bearer ' . $this->token(), 'Accept' => 'application/json'];
        if ($body !== null) {
            $headers['Content-Type'] = 'application/json';
        }
        [$status, $answer] = $this->send($method, $url, $headers, $body === null
            ? ''
            : (string) json_encode($body, JSON_UNESCAPED_SLASHES));
        if ($status !== 200) {
            throw GcpException::fromApi($status, (string) ($answer['error']['errors'][0]['reason'] ?? ''));
        }
        if ($answer === []) {
            throw new GcpException(GcpException::R_RESPONSE, 'HTTP 200');
        }

        return $answer;
    }

    /** Jeton d'accès, demandé une fois par lecture et jamais enregistré. */
    private function token(): string
    {
        if ($this->token !== '') {
            return $this->token;
        }
        [$status, $answer] = $this->send('POST', ServiceAccountKey::TOKEN_URL, [
            'Content-Type' => 'application/x-www-form-urlencoded',
            'Accept'       => 'application/json',
        ], http_build_query([
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion'  => $this->key->assertion($this->now),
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
     * @return array{0: int, 1: array<string, mixed>} Code HTTP et objet JSON ([] s'il est illisible).
     */
    private function send(string $method, string $url, array $headers, string $body): array
    {
        try {
            [$status, , $text] = $this->transport->send($method, $url, $headers, $body, self::MAX_BYTES);
        } catch (AzureException $e) {
            // Transport commun : seuls ses motifs réseau et adresse refusée arrivent ici, de même nom.
            throw new GcpException($e->reason);
        }
        $answer = json_decode($text, true, 64);

        return [$status, is_array($answer) ? $answer : []];
    }
}
