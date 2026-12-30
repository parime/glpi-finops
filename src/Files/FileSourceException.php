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
use GlpiPlugin\Finops\Compat\Http;

/**
 * Lecture d'une source de fichiers en échec. Le motif (constantes R_*) donne le message traduit affiché ;
 * le détail technique ne contient ni secret ni texte renvoyé par le stockage.
 *
 * Codes d'erreur d'après les documentations officielles :
 * - Amazon S3 : https://docs.aws.amazon.com/AmazonS3/latest/API/API_Error.html
 * - Azure Blob : https://learn.microsoft.com/en-us/rest/api/storageservices/common-rest-api-error-codes et
 *   https://learn.microsoft.com/en-us/rest/api/storageservices/blob-service-error-codes
 */
final class FileSourceException extends \RuntimeException
{
    public const R_FOLDER_DENIED = 'folder_denied';
    public const R_FOLDER_MISSING = 'folder_missing';
    public const R_FOLDER_UNREADABLE = 'folder_unreadable';
    public const R_TOO_MANY = 'too_many';
    public const R_NETWORK = 'network';
    public const R_AUTH = 'auth';
    public const R_DENIED = 'denied';
    public const R_NOT_FOUND = 'not_found';
    public const R_REGION = 'region';
    public const R_CLOCK = 'clock';
    public const R_RATE = 'rate';
    public const R_SERVER = 'server';
    public const R_RESPONSE = 'response';
    public const R_URL_NOT_ALLOWED = 'url_not_allowed';
    public const R_SETTINGS = 'settings';
    public const R_BUSY = 'busy';
    public const R_IMPORT = 'import';
    // Motifs propres à un fichier : lui seul est refusé, la lecture continue.
    public const R_FILE_UNREADABLE = 'file_unreadable';
    public const R_FILE_ARCHIVED = 'file_archived';

    public const FILE_REASONS = [self::R_FILE_UNREADABLE, self::R_FILE_ARCHIVED];

    /** Codes d'erreur d'Amazon S3 et d'Azure Blob => motif ; les autres sont lus d'après le code HTTP. */
    public const CODES = [
        'InvalidAccessKeyId'              => self::R_AUTH,
        'SignatureDoesNotMatch'           => self::R_AUTH,
        'InvalidSecurity'                 => self::R_AUTH,
        'AuthenticationFailed'            => self::R_AUTH,
        'InvalidAuthenticationInfo'       => self::R_AUTH,
        'AccessDenied'                    => self::R_DENIED,
        'AllAccessDisabled'               => self::R_DENIED,
        'AuthorizationFailure'            => self::R_DENIED,
        'AuthorizationPermissionMismatch' => self::R_DENIED,
        'InsufficientAccountPermissions'  => self::R_DENIED,
        'NoSuchBucket'                    => self::R_NOT_FOUND,
        'InvalidBucketName'               => self::R_NOT_FOUND,
        'ContainerNotFound'               => self::R_NOT_FOUND,
        'PermanentRedirect'               => self::R_REGION,
        'TemporaryRedirect'               => self::R_REGION,
        'AuthorizationHeaderMalformed'    => self::R_REGION,
        'RequestTimeTooSkewed'            => self::R_CLOCK,
        'SlowDown'                        => self::R_RATE,
        'ServerBusy'                      => self::R_RATE,
        'InvalidObjectState'              => self::R_FILE_ARCHIVED,
        'BlobArchived'                    => self::R_FILE_ARCHIVED,
        'BlobBeingRehydrated'             => self::R_FILE_ARCHIVED,
    ];

    public function __construct(public readonly string $reason, string $detail = '')
    {
        parent::__construct($detail === '' ? $reason : $reason . ': ' . $detail);
    }

    /** Motif d'une réponse en erreur, d'après son code puis son code HTTP. */
    public static function fromResponse(int $status, string $code): self
    {
        $reason = self::CODES[$code] ?? match (true) {
            $status >= 300 && $status < 400 => self::R_REGION,
            $status === 401                 => self::R_AUTH,
            $status === 403                 => self::R_DENIED,
            $status === 404                 => self::R_NOT_FOUND,
            $status === 429                 => self::R_RATE,
            $status >= 500                  => self::R_SERVER,
            default                         => self::R_RESPONSE,
        };

        return new self($reason, 'HTTP ' . $status . ($code === '' ? '' : ' ' . $code));
    }

    /** Échec du transport commun ou de Microsoft Entra ID. */
    public static function fromAzure(AzureException $e): self
    {
        return new self(match ($e->reason) {
            AzureException::R_NETWORK         => self::R_NETWORK,
            AzureException::R_URL_NOT_ALLOWED => self::R_URL_NOT_ALLOWED,
            AzureException::R_AUTH            => self::R_AUTH,
            AzureException::R_DENIED          => self::R_DENIED,
            AzureException::R_RATE            => self::R_RATE,
            AzureException::R_SERVER          => self::R_SERVER,
            AzureException::R_KEYS            => self::R_SETTINGS,
            AzureException::R_TOO_MUCH        => self::R_TOO_MANY,
            default                           => self::R_RESPONSE,
        });
    }

    /** Message traduit, sans donnée venue du stockage. */
    public function label(): string
    {
        return match ($this->reason) {
            self::R_FOLDER_DENIED     => __(
                'This folder is not in the list of folders allowed on the GLPI server.',
                'finops'
            ),
            self::R_FOLDER_MISSING    => __(
                'This folder does not exist on the GLPI server, or GLPI may not open it.',
                'finops'
            ),
            self::R_FOLDER_UNREADABLE => __(
                'GLPI may not read this folder or one of its subfolders: give read access to the account of '
                . 'the web server.',
                'finops'
            ),
            self::R_TOO_MANY          => sprintf(
                __('More than %d files here: choose a more precise folder or prefix.', 'finops'),
                FileStore::MAX_ENTRIES
            ),
            self::R_NETWORK           => __(
                'The storage cannot be reached: check its address, the network, the proxy and its certificate.',
                'finops'
            ),
            self::R_AUTH              => __(
                'The storage refused the identifiers: check the key or the application, and its secret.',
                'finops'
            ),
            self::R_DENIED            => __(
                'The storage refused access: check the key or application, then its right to list and read files.',
                'finops'
            ),
            self::R_NOT_FOUND         => __('The bucket or container does not exist at this address.', 'finops'),
            self::R_REGION            => __(
                'The bucket is in another region: correct the region or the address.',
                'finops'
            ),
            self::R_CLOCK             => __(
                'The clock of the GLPI server is wrong: the storage refuses its requests.',
                'finops'
            ),
            self::R_RATE              => __('The storage limits the number of calls: try again later.', 'finops'),
            self::R_SERVER            => __('The storage is unavailable: try again later.', 'finops'),
            self::R_URL_NOT_ALLOWED   => Http::urlNotAllowedMessage(),
            self::R_SETTINGS          => __('The settings of this source are incomplete.', 'finops'),
            self::R_BUSY              => __('This source is already being read: try again in a few minutes.', 'finops'),
            self::R_IMPORT            => __(
                'GLPI could not save the costs of a file: it will be read again next time.',
                'finops'
            ),
            self::R_FILE_UNREADABLE   => __('GLPI may not open this file: check its access rights.', 'finops'),
            self::R_FILE_ARCHIVED     => __(
                'This file is in an archive tier: restore it in the storage first.',
                'finops'
            ),
            default                   => __('The storage sent an unexpected answer.', 'finops'),
        };
    }
}
