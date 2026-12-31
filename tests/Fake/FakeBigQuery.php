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

use GlpiPlugin\Finops\Azure\AzureException;
use GlpiPlugin\Finops\Azure\AzureTransport;

/**
 * Faux Google Cloud : jeton OAuth 2.0 d'un compte de service et API BigQuery v2. Adresses, champs et
 * erreurs de la documentation officielle :
 * - https://developers.google.com/identity/protocols/oauth2/service-account
 * - https://docs.cloud.google.com/bigquery/docs/reference/rest/v2/tables/get
 * - https://docs.cloud.google.com/bigquery/docs/reference/rest/v2/jobs/query
 * - https://docs.cloud.google.com/bigquery/docs/reference/rest/v2/jobs/getQueryResults
 * - https://docs.cloud.google.com/bigquery/docs/errors
 *
 * L'assertion JWT est vérifiée avec la clé publique, comme chez Google. La clé est créée à l'exécution ;
 * données fictives.
 */
final class FakeBigQuery implements AzureTransport
{
    public const EMAIL = 'finops-lecture@projet-fictif.iam.gserviceaccount.com';
    public const TABLE = 'projet-fictif.facturation.gcp_billing_export_v1_0A1B2C_3D4E5F_6A7B8C';
    public const DETAILED = 'projet-fictif.facturation.gcp_billing_export_resource_v1_0A1B2C_3D4E5F_6A7B8C';
    public const BILLING_ACCOUNT = '0A1B2C-3D4E5F-6A7B8C';
    private const API = 'https://bigquery.googleapis.com/bigquery/v2/projects/';

    /** @var array{0: string, 1: string}|null Clé privée et clé publique, en PEM. */
    private static ?array $pair = null;

    public string $networkReason = '';
    /** Portée attendue dans la demande de jeton. */
    public string $scope = 'https://www.googleapis.com/auth/bigquery.readonly';
    public int $tokenStatus = 200;
    /** Erreur de l'API : code HTTP et « reason », pour tous les appels ou une étape (table, dry, run, page). */
    public int $status = 200;
    public string $reason = '';
    public string $failingStep = '';
    /** @var array<string, mixed>|null */
    public ?array $partitioning = ['type' => 'DAY'];
    public int $volume = 52428800;
    public int $pageSize = 2;
    /** Appels de résultats encore sans réponse. */
    public int $waits = 0;
    /** Nombre de lignes annoncé, si différent du nombre réel. */
    public ?int $announced = null;
    public ?string $rawBody = null;
    /** @var list<array<string, string|null>> */
    public array $rows = [];
    /** @var list<array{step: string, url: string, body: array<string, mixed>}> */
    public array $requests = [];

    /**
     * @return array{0: string, 1: string}
     */
    private static function pair(): array
    {
        if (self::$pair === null) {
            $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
            if ($key === false || !openssl_pkey_export($key, $private)) {
                throw new \RuntimeException('openssl');
            }
            self::$pair = [$private, openssl_pkey_get_details($key)['key'] ?? ''];
        }

        return self::$pair;
    }

    /**
     * Fichier JSON d'un compte de service, champs de
     * https://docs.cloud.google.com/iam/docs/keys-create-delete
     *
     * @param array<string, mixed> $changes
     */
    public static function key(array $changes = []): string
    {
        return (string) json_encode($changes + [
            'type'           => 'service_account',
            'project_id'     => 'projet-fictif',
            'private_key_id' => 'identifiant-fictif',
            'private_key'    => self::pair()[0],
            'client_email'   => self::EMAIL,
            'client_id'      => '100000000000000000000',
            // Adresse étrangère : elle ne doit jamais être appelée.
            'token_uri'      => 'https://jeton.example.test/token',
        ], JSON_PRETTY_PRINT);
    }

    /**
     * Ligne du résultat de la requête.
     *
     * @param array<string, string|null> $changes
     * @return array<string, string|null>
     */
    public static function row(array $changes = []): array
    {
        return array_replace([
            'usage_date' => '2026-09-02', 'invoice_month' => '202609',
            'billing_account_id' => self::BILLING_ACCOUNT, 'project_id' => 'site-web',
            'project_name' => 'Site web', 'service_id' => '6F81-5844-456A',
            'service_description' => 'Compute Engine', 'region' => 'europe-west1', 'cost_type' => 'regular',
            'adjustment_type' => '', 'credit_type' => '', 'currency' => 'EUR',
            'labels' => '[{"key":"team","value":"web"},{"key":"env","value":"prod"}]', 'amount' => '12.5',
        ], $changes);
    }

    /**
     * Mois type : usage, remise, taxe sans projet et usage de fin août facturé en septembre.
     *
     * @return list<array<string, string|null>>
     */
    public static function month(): array
    {
        return [
            self::row(),
            self::row(['credit_type' => 'SUSTAINED_USAGE_DISCOUNT', 'amount' => '-2.5']),
            self::row(['usage_date' => '2026-08-31', 'service_id' => '95FF-2EF5-5EA1',
                'service_description' => 'Cloud Storage', 'region' => 'eu', 'labels' => '[]', 'amount' => '0.75']),
            self::row(['project_id' => '', 'project_name' => '', 'service_id' => 'E505-1604-58F8',
                'service_description' => 'Invoice', 'region' => '', 'cost_type' => 'tax', 'labels' => '[]',
                'amount' => '2.15']),
        ];
    }

    /**
     * Fichier CSV enregistré depuis la console.
     *
     * @param list<array<string, string|null>> $rows
     */
    public static function csv(array $rows): string
    {
        $stream = fopen('php://temp', 'r+');
        if ($stream === false) {
            throw new \RuntimeException('temp');
        }
        fputcsv($stream, array_keys($rows[0]), ',', '"', '');
        foreach ($rows as $row) {
            fputcsv($stream, $row, ',', '"', '');
        }
        rewind($stream);
        $csv = (string) stream_get_contents($stream);
        fclose($stream);

        return $csv;
    }

    public function send(string $method, string $url, array $headers, string $body, int $maxBytes): array
    {
        if ($this->networkReason !== '') {
            throw new AzureException($this->networkReason);
        }
        if ($url === 'https://oauth2.googleapis.com/token') {
            $this->requests[] = ['step' => 'token', 'url' => $url, 'body' => []];

            return $this->token($method, $headers, $body);
        }
        if (($headers['Authorization'] ?? '') !== 'Bearer jeton-fictif' || !str_starts_with($url, self::API)) {
            return self::error(401, 'unauthenticated');
        }
        /** @var array<string, mixed> $request */
        $request = json_decode($body, true) ?: [];
        [$path, $query] = explode('?', substr($url, strlen(self::API)), 2) + [1 => ''];
        parse_str($query, $parameters);
        $step = match (true) {
            str_contains($path, '/tables/')      => 'table',
            ($request['dryRun'] ?? false) === true => 'dry',
            $method === 'POST'                   => 'run',
            default                              => 'page',
        };
        $this->requests[] = ['step' => $step, 'url' => $url, 'body' => $request];
        if ($this->status !== 200 && in_array($this->failingStep, ['', $step], true)) {
            return self::error($this->status, $this->reason);
        }
        if ($this->rawBody !== null && in_array($this->failingStep, ['', $step], true)) {
            return [200, [], $this->rawBody];
        }

        return match ($step) {
            'table' => self::json(['type' => 'TABLE', 'location' => 'EU', 'timePartitioning' => $this->partitioning]),
            'dry'   => self::json(['jobComplete' => true, 'totalBytesProcessed' => (string) $this->volume,
                'jobReference' => ['projectId' => 'projet-fictif', 'location' => 'EU']]),
            'run'   => $this->volume > (int) $request['maximumBytesBilled']
                ? self::error(400, 'bytesBilledLimitExceeded')
                : $this->results(0),
            default => $this->results((int) ($parameters['pageToken'] ?? 0)),
        };
    }

    /**
     * @param array<string, string> $headers
     * @return array{0: int, 1: array<string, string>, 2: string}
     */
    private function token(string $method, array $headers, string $body): array
    {
        parse_str($body, $fields);
        $parts = explode('.', (string) ($fields['assertion'] ?? ''));
        $decode = static fn (string $part): string => (string) base64_decode(strtr($part, '-_', '+/'), true);
        $header = json_decode($decode($parts[0]), true);
        $claims = json_decode($decode($parts[1] ?? ''), true);
        $valid = $this->tokenStatus === 200 && $method === 'POST' && count($parts) === 3
            && $headers['Content-Type'] === 'application/x-www-form-urlencoded'
            && $fields['grant_type'] === 'urn:ietf:params:oauth:grant-type:jwt-bearer'
            && openssl_verify($parts[0] . '.' . $parts[1], $decode($parts[2]), self::pair()[1], 'sha256') === 1
            && $header === ['alg' => 'RS256', 'typ' => 'JWT', 'kid' => 'identifiant-fictif']
            && $claims['iss'] === self::EMAIL && $claims['aud'] === 'https://oauth2.googleapis.com/token'
            && $claims['scope'] === $this->scope
            && $claims['exp'] - $claims['iat'] <= 3600;

        return $valid
            ? self::json(['access_token' => 'jeton-fictif', 'expires_in' => 3600, 'token_type' => 'Bearer'])
            : [$this->tokenStatus === 200 ? 400 : $this->tokenStatus, [], (string) json_encode(
                ['error' => 'invalid_grant', 'error_description' => 'Invalid JWT Signature.']
            )];
    }

    /**
     * @return array{0: int, 1: array<string, string>, 2: string}
     */
    private function results(int $from): array
    {
        $job = ['jobReference' => ['projectId' => 'projet-fictif', 'jobId' => 'job_Fictif-1', 'location' => 'EU']];
        if ($this->waits > 0) {
            $this->waits--;

            return self::json($job + ['jobComplete' => false]);
        }
        $names = array_keys($this->rows[0] ?? self::row());
        $next = $from + $this->pageSize;
        $rows = array_map(
            static fn (array $row): array => ['f' => array_map(
                static fn (?string $value): array => ['v' => $value],
                array_values($row)
            )],
            array_slice($this->rows, $from, $this->pageSize)
        );

        return self::json($job + [
            'jobComplete'         => true,
            'schema'              => ['fields' => array_map(
                static fn (string $name): array => ['name' => $name, 'type' => 'STRING', 'mode' => 'NULLABLE'],
                $names
            )],
            'totalRows'           => (string) ($this->announced ?? count($this->rows)),
            'totalBytesProcessed' => (string) $this->volume,
            'totalBytesBilled'    => (string) $this->volume,
        ] + ($rows === [] ? [] : ['rows' => $rows])
            + ($next < count($this->rows) ? ['pageToken' => (string) $next] : []));
    }

    /**
     * @param array<string, mixed> $answer
     * @return array{0: int, 1: array<string, string>, 2: string}
     */
    private static function json(array $answer): array
    {
        return [200, ['content-type' => 'application/json'], (string) json_encode($answer)];
    }

    /**
     * @return array{0: int, 1: array<string, string>, 2: string}
     */
    private static function error(int $status, string $reason): array
    {
        $message = 'Message de Google à ne jamais afficher';

        return [$status, [], (string) json_encode(['error' => [
            'errors'  => [['domain' => 'global', 'reason' => $reason, 'message' => $message]],
            'code'    => $status,
            'message' => $message,
        ]])];
    }

    /** Étapes demandées, dans l'ordre. */
    public function steps(): string
    {
        return implode(' ', array_column($this->requests, 'step'));
    }
}
