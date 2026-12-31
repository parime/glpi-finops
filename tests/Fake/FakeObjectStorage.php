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

use GlpiPlugin\Finops\Aws\SigV4;
use GlpiPlugin\Finops\Azure\AzureException;
use GlpiPlugin\Finops\Azure\AzureTransport;

/**
 * Faux stockage objet : Amazon S3 (ListObjectsV2, GetObject) et Azure Blob (List Blobs, Get Blob, jeton
 * d'Entra ID). Adresses, champs et erreurs de la documentation officielle :
 * - https://docs.aws.amazon.com/AmazonS3/latest/API/API_ListObjectsV2.html
 * - https://docs.aws.amazon.com/AmazonS3/latest/API/API_GetObject.html
 * - https://docs.aws.amazon.com/AmazonS3/latest/API/API_Error.html
 * - https://learn.microsoft.com/en-us/rest/api/storageservices/list-blobs
 * - https://learn.microsoft.com/en-us/rest/api/storageservices/get-blob
 * - https://learn.microsoft.com/en-us/entra/identity-platform/v2-oauth2-client-creds-grant-flow
 *
 * Données et identifiants fictifs.
 */
final class FakeObjectStorage implements AzureTransport
{
    public const BUCKET = 'exports-fictifs';
    public const REGION = 'eu-west-3';
    public const KEY_ID = 'CLEFICTIVE24';
    public const ACCOUNT = 'comptefictif';
    public const TENANT = 'locataire.example.org';
    public const CLIENT = '00000000-0000-0000-0000-000000000024';

    /** @var array<string, string> Nom de l'objet => contenu. */
    public array $objects = [];
    /** Objets par page. */
    public int $page = 1000;
    /** Erreur renvoyée aux appels du stockage : code HTTP et code d'erreur. */
    public int $status = 200;
    public string $code = '';
    /** L'erreur ne touche que la lecture d'un objet. */
    public bool $onlyRead = false;
    public string $networkReason = '';
    /** Corps coupé à cette longueur. */
    public ?int $cut = null;
    public ?string $rawBody = null;
    /** @var list<string> Adresses appelées. */
    public array $urls = [];

    public static function secret(): string
    {
        return 'secret-' . 'fictif-' . '24';
    }

    public function send(string $method, string $url, array $headers, string $body, int $maxBytes): array
    {
        $this->urls[] = $url;
        if ($this->networkReason !== '') {
            throw new AzureException($this->networkReason);
        }
        if (str_starts_with($url, 'https://login.microsoftonline.com/')) {
            parse_str($body, $form);
            $known = $form['client_secret'] === self::secret()
                && $form['scope'] === 'https://storage.azure.com/.default';

            return [$known ? 200 : 401, [], (string) json_encode($known
                ? ['token_type' => 'Bearer', 'expires_in' => 3599, 'access_token' => 'jeton-fictif']
                : ['error' => 'invalid_client'])];
        }
        if ($method !== 'GET') {
            return [405, [], self::error('MethodNotAllowed')];
        }
        $azure = str_contains($url, '.blob.core.windows.net/');
        $refused = $azure ? $this->refusesToken($headers) : $this->refusesSignature($url, $headers);
        if ($refused !== '') {
            return [403, [], self::error($refused)];
        }
        $parts = parse_url($url);
        parse_str($parts['query'] ?? '', $query);
        $path = explode('/', ltrim($parts['path'] ?? '', '/'), 2);
        $key = isset($path[1]) ? rawurldecode($path[1]) : '';
        if ($this->status !== 200 && (!$this->onlyRead || $key !== '')) {
            return [$this->status, [], self::error($this->code)];
        }
        if ($path[0] !== self::BUCKET) {
            return [404, [], self::error($azure ? 'ContainerNotFound' : 'NoSuchBucket')];
        }
        if ($this->rawBody !== null) {
            return [200, [], $this->rawBody];
        }
        if ($key === '') {
            return [200, [], $azure ? $this->blobs($query) : $this->contents($query)];
        }
        if (!isset($this->objects[$key])) {
            return [404, [], self::error($azure ? 'BlobNotFound' : 'NoSuchKey')];
        }

        return [200, [], substr($this->objects[$key], 0, $this->cut ?? $maxBytes + 1)];
    }

    /**
     * @param array<string, string> $headers
     */
    private function refusesToken(array $headers): string
    {
        return $headers['Authorization'] === 'Bearer jeton-fictif' && $headers['x-ms-version'] >= '2017-11-09'
            ? ''
            : 'AuthenticationFailed';
    }

    /**
     * Signature recalculée avec la clé attendue, comme le fait le stockage.
     *
     * @param array<string, string> $headers
     */
    private function refusesSignature(string $url, array $headers): string
    {
        if (!str_contains($headers['Authorization'], 'Credential=' . self::KEY_ID . '/')) {
            return 'InvalidAccessKeyId';
        }
        $time = (int) strtotime($headers['X-Amz-Date']);
        $signed = ['x-amz-content-sha256' => $headers['x-amz-content-sha256']];
        $expected = SigV4::sign(
            'GET',
            $url,
            $signed,
            '',
            self::KEY_ID,
            self::secret(),
            self::REGION,
            's3',
            $time
        );

        return $expected['Authorization'] === $headers['Authorization'] ? '' : 'SignatureDoesNotMatch';
    }

    /**
     * @param array<int|string, mixed> $query
     * @return array{0: array<string, string>, 1: string} Objets de la page et suite éventuelle.
     */
    private function slice(array $query, string $marker): array
    {
        $prefix = (string) ($query['prefix'] ?? '');
        $kept = array_filter(
            $this->objects,
            static fn (int|string $key): bool => str_starts_with((string) $key, $prefix),
            ARRAY_FILTER_USE_KEY
        );
        ksort($kept, SORT_STRING);
        $start = (int) ltrim((string) ($query[$marker] ?? '0'), 'p');
        $next = $start + $this->page;

        return [array_slice($kept, $start, $this->page, true), $next < count($kept) ? 'p' . $next : ''];
    }

    /**
     * @param array<int|string, mixed> $query
     */
    private function contents(array $query): string
    {
        [$objects, $next] = $this->slice($query, 'continuation-token');
        $xml = '<?xml version="1.0" encoding="UTF-8"?>'
            . '<ListBucketResult xmlns="http://s3.amazonaws.com/doc/2006-03-01/"><Name>' . self::BUCKET . '</Name>'
            . '<IsTruncated>' . ($next === '' ? 'false' : 'true') . '</IsTruncated>'
            . ($next === '' ? '' : '<NextContinuationToken>' . $next . '</NextContinuationToken>');
        foreach ($objects as $key => $content) {
            $xml .= '<Contents><Key>' . htmlspecialchars((string) $key, ENT_XML1) . '</Key>'
                . '<LastModified>2026-06-01T10:00:00.000Z</LastModified><ETag>&quot;' . md5($content)
                . '&quot;</ETag><Size>' . strlen($content) . '</Size></Contents>';
        }

        return $xml . '</ListBucketResult>';
    }

    /**
     * @param array<int|string, mixed> $query
     */
    private function blobs(array $query): string
    {
        [$objects, $next] = $this->slice($query, 'marker');
        $xml = "\xEF\xBB\xBF" . '<?xml version="1.0" encoding="utf-8"?><EnumerationResults '
            . 'ServiceEndpoint="https://' . self::ACCOUNT . '.blob.core.windows.net/" ContainerName="'
            . self::BUCKET . '"><Blobs>';
        foreach ($objects as $key => $content) {
            $folder = str_ends_with((string) $key, '/');
            $xml .= '<Blob><Name>' . htmlspecialchars(rtrim((string) $key, '/'), ENT_XML1) . '</Name><Properties>'
                . '<Last-Modified>Mon, 01 Jun 2026 10:00:00 GMT</Last-Modified><Etag>0x' . md5($content) . '</Etag>'
                . '<ResourceType>' . ($folder ? 'directory' : 'file') . '</ResourceType>'
                . '<Content-Length>' . strlen($content) . '</Content-Length></Properties></Blob>';
        }

        return $xml . '</Blobs><NextMarker>' . $next . '</NextMarker></EnumerationResults>';
    }

    private static function error(string $code): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?><Error><Code>' . $code
            . '</Code><Message>finops-detail-24</Message></Error>';
    }
}
