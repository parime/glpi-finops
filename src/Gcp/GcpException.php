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

use GlpiPlugin\Finops\Compat\Http;

/**
 * Lecture de Google Cloud en échec. Le motif (constantes R_*) donne le message traduit affiché ; le
 * détail technique ne contient jamais la clé, le jeton ni le texte renvoyé par Google.
 *
 * Codes d'erreur : https://docs.cloud.google.com/bigquery/docs/errors (champ « reason ») et, pour le jeton,
 * https://developers.google.com/identity/protocols/oauth2/service-account#error-codes
 */
final class GcpException extends \RuntimeException
{
    public const R_NETWORK = 'network';
    public const R_URL_NOT_ALLOWED = 'url_not_allowed';
    /** Clé absente, illisible, ou qui n'est pas celle d'un compte de service. */
    public const R_KEY = 'key';
    public const R_AUTH = 'auth';
    public const R_FORBIDDEN = 'forbidden';
    public const R_NOT_FOUND = 'not_found';
    public const R_BILLING = 'billing';
    public const R_QUOTA = 'quota';
    public const R_RATE = 'rate';
    /** La requête lirait plus que le plafond réglé : elle n'est pas lancée, rien n'est facturé. */
    public const R_VOLUME = 'volume';
    /** Table sans partition par date d'arrivée : tout serait lu à chaque fois. */
    public const R_PARTITION = 'partition';
    public const R_TIMEOUT = 'timeout';
    public const R_TOO_MUCH = 'too_much';
    public const R_REFUSED = 'refused';
    public const R_SERVER = 'server';
    public const R_RESPONSE = 'response';

    private const API_REASONS = [
        'unauthenticated'          => self::R_AUTH,
        'accessDenied'             => self::R_FORBIDDEN,
        'notFound'                 => self::R_NOT_FOUND,
        'billingNotEnabled'        => self::R_BILLING,
        'quotaExceeded'            => self::R_QUOTA,
        'rateLimitExceeded'        => self::R_RATE,
        'jobRateLimitExceeded'     => self::R_RATE,
        'apiLimitExceeded'         => self::R_RATE,
        'bytesBilledLimitExceeded' => self::R_VOLUME,
        'responseTooLarge'         => self::R_TOO_MUCH,
        'resourcesExceeded'        => self::R_TOO_MUCH,
        'timeout'                  => self::R_TIMEOUT,
        'backendError'             => self::R_SERVER,
        'internalError'            => self::R_SERVER,
        'jobBackendError'          => self::R_SERVER,
        'jobInternalError'         => self::R_SERVER,
    ];

    private const STATUS_REASONS = [
        400 => self::R_REFUSED, 401 => self::R_AUTH, 403 => self::R_FORBIDDEN, 404 => self::R_NOT_FOUND,
        429 => self::R_RATE,
    ];

    public function __construct(public readonly string $reason, string $detail = '')
    {
        parent::__construct($detail === '' ? $reason : $reason . ': ' . $detail);
    }

    /** Erreur de l'API BigQuery : le champ « reason » d'abord, sinon le code HTTP. */
    public static function fromApi(int $status, string $reason): self
    {
        return new self(self::API_REASONS[$reason] ?? self::fromStatus($status), 'HTTP ' . $status);
    }

    /** Demande de jeton refusée : clé supprimée, mauvaise signature, horloge décalée, compte désactivé. */
    public static function fromToken(int $status): self
    {
        return new self(
            $status >= 400 && $status < 500 && $status !== 429 ? self::R_AUTH : self::fromStatus($status),
            'HTTP ' . $status
        );
    }

    private static function fromStatus(int $status): string
    {
        return self::STATUS_REASONS[$status] ?? ($status >= 500 ? self::R_SERVER : self::R_RESPONSE);
    }

    /** Message traduit, sans donnée venue de Google. */
    public function label(): string
    {
        return match ($this->reason) {
            self::R_NETWORK   => __('Google Cloud cannot be reached (network, proxy or firewall).', 'finops'),
            self::R_KEY       => __('The service account key of this connection is missing or unreadable.', 'finops'),
            self::R_AUTH      => __(
                'Google refuses the service account key: it is deleted, disabled or expired, or the clock of '
                    . 'the GLPI server is wrong.',
                'finops'
            ),
            self::R_FORBIDDEN => __(
                'The service account lacks a right: BigQuery Data Viewer on the billing export dataset and '
                    . 'BigQuery Job User on the project that runs the queries.',
                'finops'
            ),
            self::R_NOT_FOUND => __('Google finds no such project, dataset or table: check the table.', 'finops'),
            self::R_BILLING   => __('Billing is not enabled on the project that runs the queries.', 'finops'),
            self::R_QUOTA     => __('The BigQuery quota of the project is used up: try again later.', 'finops'),
            self::R_RATE      => __('Google limits the number of calls: try again in a few minutes.', 'finops'),
            self::R_VOLUME    => __(
                'The query would read more than the limit of this connection: it was not run and nothing is '
                    . 'billed. Reduce the number of months or raise the limit.',
                'finops'
            ),
            self::R_PARTITION => __(
                'This table is not partitioned by arrival date (for example a view or a copy): each read would '
                    . 'scan it entirely. Enter the table that Cloud Billing exports.',
                'finops'
            ),
            self::R_TIMEOUT   => __('The query is not finished yet: try again in a few minutes.', 'finops'),
            self::R_TOO_MUCH  => __(
                'Too many cost lines to read at once: reduce the number of months, or use the standard export.',
                'finops'
            ),
            self::R_REFUSED   => __('Google refused the query: check the table.', 'finops'),
            self::R_SERVER    => __('Google Cloud is unavailable: try again later.', 'finops'),
            self::R_URL_NOT_ALLOWED => Http::urlNotAllowedMessage(),
            default           => __('Google Cloud sent an unexpected answer.', 'finops'),
        };
    }
}
