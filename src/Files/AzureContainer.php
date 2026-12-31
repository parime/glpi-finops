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

use GlpiPlugin\Finops\Azure\AzureException;
use GlpiPlugin\Finops\Azure\AzureTransport;
use GlpiPlugin\Finops\Azure\EntraClient;
use GlpiPlugin\Finops\Import\CsvCostParser;

/**
 * Conteneur Azure Blob Storage en lecture seule : List Blobs et Get Blob seulement, avec une application de
 * Microsoft Entra ID qui a le rôle « Storage Blob Data Reader » sur ce conteneur. Documentation officielle :
 * - liste : https://learn.microsoft.com/en-us/rest/api/storageservices/list-blobs
 * - lecture : https://learn.microsoft.com/en-us/rest/api/storageservices/get-blob
 * - jeton, en-tête x-ms-version et droits de chaque appel :
 *   https://learn.microsoft.com/en-us/rest/api/storageservices/authorize-with-azure-active-directory
 *
 * Le jeton ne part que vers <compte>.blob.core.windows.net.
 */
final class AzureContainer extends EntraClient implements FileStore
{
    public const ACCOUNT_PATTERN = '/^[a-z0-9]{3,24}$/D';
    public const CONTAINER_PATTERN = '/^(?=.{3,63}$)[a-z0-9]+(?:-[a-z0-9]+)*$/D';
    /** Donne ResourceType (dossiers d'un espace de noms hiérarchique) sans encoder les noms (2021-02-12). */
    private const VERSION = '2020-10-02';
    private const PAGE = 1000;
    private const MAX_CALLS = 200;

    public function __construct(
        AzureTransport $transport,
        private readonly string $account,
        private readonly string $container,
        private readonly string $prefix,
        string $tenantId,
        string $clientId,
        #[\SensitiveParameter] string $clientSecret,
    ) {
        if (
            preg_match(self::ACCOUNT_PATTERN, $account) !== 1
            || preg_match(self::CONTAINER_PATTERN, $container) !== 1
        ) {
            throw new FileSourceException(FileSourceException::R_SETTINGS);
        }
        try {
            parent::__construct($transport, $tenantId, $clientId, $clientSecret, self::MAX_CALLS);
        } catch (AzureException $e) {
            throw FileSourceException::fromAzure($e);
        }
    }

    protected function scope(): string
    {
        return 'https://storage.azure.com/.default';
    }

    public function location(): string
    {
        return 'https://' . $this->account . '.blob.core.windows.net/' . $this->container;
    }

    public function listing(): array
    {
        $found = ['files' => [], 'waiting' => 0, 'ignored' => 0];
        $marker = '';
        // Une page peut contenir moins de blobs que demandé : c'est le nombre de pages qui est borné.
        for ($seen = 0; $seen < self::MAX_ENTRIES; $seen += self::PAGE) {
            $query = ['restype' => 'container', 'comp' => 'list', 'maxresults' => (string) self::PAGE]
                + ($this->prefix === '' ? [] : ['prefix' => $this->prefix])
                + ($marker === '' ? [] : ['marker' => $marker]);
            [$status, $body] = $this->get(
                '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986),
                StorageXml::MAX_BYTES
            );
            if ($status !== 200) {
                throw FileSourceException::fromResponse($status, StorageXml::errorCode($body));
            }
            // La réponse commence par une marque d'ordre des octets.
            $page = StorageXml::parse(
                str_starts_with($body, "\xEF\xBB\xBF") ? substr($body, 3) : $body,
                'EnumerationResults'
            );
            foreach ($page->Blobs->Blob ?? [] as $blob) {
                $name = (string) $blob->Name;
                if ((string) $blob->Properties->ResourceType === 'directory') {
                    continue;
                }
                if (!CsvCostParser::isAllowedName($name) || !S3Bucket::isPlain($name)) {
                    $found['ignored']++;
                    continue;
                }
                $size = (string) $blob->Properties->{'Content-Length'};
                $found['files'][] = new StoredFile(
                    $name,
                    (int) $size,
                    StorageXml::time((string) $blob->Properties->{'Last-Modified'}),
                    trim((string) $blob->Properties->Etag, '"') . '-' . $size
                );
            }
            $marker = (string) $page->NextMarker;
            if ($marker === '') {
                return $found;
            }
        }

        throw new FileSourceException(FileSourceException::R_TOO_MANY);
    }

    public function read(StoredFile $file, int $maxBytes): ?string
    {
        [$status, $body] = $this->get(
            '/' . implode('/', array_map('rawurlencode', explode('/', $file->path))),
            $maxBytes
        );
        $code = $status === 200 ? '' : StorageXml::errorCode($body);
        if ($code === 'BlobNotFound') {
            return null;
        }
        if ($status !== 200) {
            throw FileSourceException::fromResponse($status, $code);
        }

        // Coupé en route, ou remplacé depuis la liste : relu la prochaine fois.
        return strlen($body) > $maxBytes || strlen($body) === $file->size ? $body : null;
    }

    /**
     * @return array{0: int, 1: string}
     */
    private function get(string $path, int $maxBytes): array
    {
        try {
            [$status, , $body] = $this->call('GET', $this->location() . $path, [
                'Authorization' => 'Bearer ' . $this->token(),
                'x-ms-version'  => self::VERSION,
                'x-ms-date'     => gmdate('D, d M Y H:i:s') . ' GMT',
            ], '', $maxBytes);
        } catch (AzureException $e) {
            throw FileSourceException::fromAzure($e);
        }

        return [$status, $body];
    }
}
