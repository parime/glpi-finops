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

namespace GlpiPlugin\Finops\Files;

use GlpiPlugin\Finops\Aws\SigV4;
use GlpiPlugin\Finops\Azure\AzureException;
use GlpiPlugin\Finops\Azure\AzureTransport;
use GlpiPlugin\Finops\Import\CsvCostParser;
use GlpiPlugin\Finops\Sangfor\ScpClient;

/**
 * Compartiment Amazon S3, ou d'un stockage compatible (MinIO, OVHcloud, Scaleway...), en lecture seule :
 * ListObjectsV2 et GetObject seulement. Documentation officielle suivie :
 * - liste : https://docs.aws.amazon.com/AmazonS3/latest/API/API_ListObjectsV2.html (droit s3:ListBucket) ;
 * - lecture : https://docs.aws.amazon.com/AmazonS3/latest/API/API_GetObject.html (droit s3:GetObject) ;
 * - signature : https://docs.aws.amazon.com/AmazonS3/latest/API/sig-v4-header-based-auth.html (en-tête
 *   x-amz-content-sha256 obligatoire) ;
 * - adresse « path-style », https://s3.<région>.amazonaws.com/<compartiment>/<clé>, seule forme commune à tous
 *   les stockages compatibles : https://docs.aws.amazon.com/AmazonS3/latest/userguide/VirtualHosting.html
 *
 * Google Cloud Storage accepte les mêmes appels avec une clé HMAC, à l'adresse storage.googleapis.com :
 * https://docs.cloud.google.com/storage/docs/interoperability et
 * https://docs.cloud.google.com/storage/docs/xml-api/get-bucket-list
 *
 * La clé secrète ne part jamais : elle ne sert qu'à signer. Aucune redirection n'est suivie.
 */
final class S3Bucket implements FileStore
{
    public const BUCKET_PATTERN = '/^[a-z0-9][a-z0-9._-]{1,61}[a-z0-9]$/D';
    public const REGION_PATTERN = '/^[a-z0-9][a-z0-9-]{0,39}$/D';
    /** Aucun format commun aux stockages compatibles : caractères visibles, longueur bornée. */
    public const KEY_PATTERN = '/^[A-Za-z0-9._\-]{3,128}$/D';
    public const SECRET_PATTERN = '/^[\x21-\x7E]{8,256}$/D';
    private const PAGE = 1000;

    /**
     * @param string $endpoint https://hôte[:port], sans chemin ; vide : Amazon S3 dans la région donnée.
     */
    public function __construct(
        private readonly AzureTransport $transport,
        private string $endpoint,
        private readonly string $region,
        private readonly string $bucket,
        private readonly string $prefix,
        private readonly string $accessKeyId,
        #[\SensitiveParameter] private readonly string $secretAccessKey,
    ) {
        if ($endpoint === '') {
            $this->endpoint = 'https://s3.' . $region . '.amazonaws.com';
        }
        if (
            ScpClient::normalizeUrl($this->endpoint) !== $this->endpoint
            || preg_match(self::REGION_PATTERN, $region) !== 1
            || preg_match(self::BUCKET_PATTERN, $bucket) !== 1
            || preg_match(self::KEY_PATTERN, $accessKeyId) !== 1
            || preg_match(self::SECRET_PATTERN, $secretAccessKey) !== 1
        ) {
            throw new FileSourceException(FileSourceException::R_SETTINGS);
        }
    }

    public function location(): string
    {
        return $this->endpoint . '/' . $this->bucket;
    }

    public function listing(): array
    {
        $found = ['files' => [], 'waiting' => 0, 'ignored' => 0];
        $token = '';
        for ($seen = 0; $seen < self::MAX_ENTRIES; $seen += self::PAGE) {
            $query = ['list-type' => '2', 'max-keys' => (string) self::PAGE]
                + ($this->prefix === '' ? [] : ['prefix' => $this->prefix])
                + ($token === '' ? [] : ['continuation-token' => $token]);
            [$status, $body] = $this->get('', $query, StorageXml::MAX_BYTES);
            if ($status !== 200) {
                throw FileSourceException::fromResponse($status, StorageXml::errorCode($body));
            }
            $page = StorageXml::parse($body, 'ListBucketResult');
            foreach ($page->Contents as $object) {
                $key = (string) $object->Key;
                // Une clé qui finit par « / » est un dossier créé par la console.
                if (str_ends_with($key, '/')) {
                    continue;
                }
                if (!CsvCostParser::isAllowedName($key) || !self::isPlain($key)) {
                    $found['ignored']++;
                    continue;
                }
                $found['files'][] = new StoredFile(
                    $key,
                    (int) $object->Size,
                    StorageXml::time((string) $object->LastModified),
                    trim((string) $object->ETag, '"') . '-' . (string) $object->Size
                );
            }
            if ((string) $page->IsTruncated !== 'true') {
                return $found;
            }
            $token = (string) $page->NextContinuationToken;
            if ($token === '') {
                throw new FileSourceException(FileSourceException::R_RESPONSE, 'NextContinuationToken');
            }
        }

        throw new FileSourceException(FileSourceException::R_TOO_MANY);
    }

    public function read(StoredFile $file, int $maxBytes): ?string
    {
        [$status, $body] = $this->get('/' . $file->path, [], $maxBytes);
        $code = $status === 200 ? '' : StorageXml::errorCode($body);
        if ($code === 'NoSuchKey') {
            return null;
        }
        if ($status !== 200) {
            throw FileSourceException::fromResponse($status, $code);
        }

        // Coupé en route, ou remplacé depuis la liste : relu la prochaine fois.
        return strlen($body) > $maxBytes || strlen($body) === $file->size ? $body : null;
    }

    /**
     * @param array<string, string> $query
     * @return array{0: int, 1: string}
     */
    private function get(string $path, array $query, int $maxBytes): array
    {
        $url = $this->endpoint . '/' . $this->bucket . implode('/', array_map('rawurlencode', explode('/', $path)))
            . ($query === [] ? '' : '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986));
        $headers = ['x-amz-content-sha256' => hash('sha256', '')];
        $headers += SigV4::sign(
            'GET',
            $url,
            $headers,
            '',
            $this->accessKeyId,
            $this->secretAccessKey,
            $this->region,
            's3',
            time()
        );
        try {
            [$status, , $body] = $this->transport->send('GET', $url, $headers, '', $maxBytes);
        } catch (AzureException $e) {
            throw FileSourceException::fromAzure($e);
        }

        return [$status, $body];
    }

    /** Clé sans segment « . » ou « .. », que le client HTTP réécrirait. */
    public static function isPlain(string $key): bool
    {
        return array_intersect(['.', '..'], explode('/', $key)) === [];
    }
}
