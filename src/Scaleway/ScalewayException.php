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

namespace GlpiPlugin\Finops\Scaleway;

use GlpiPlugin\Finops\Compat\Http;

/**
 * Lecture de Scaleway en échec. Le motif (constantes R_*) donne le message traduit affiché ; le détail
 * technique ne contient jamais la clé ni le texte renvoyé par Scaleway.
 */
final class ScalewayException extends \RuntimeException
{
    public const R_NETWORK = 'network';
    public const R_AUTH = 'auth';
    public const R_FORBIDDEN = 'forbidden';
    public const R_REFUSED = 'refused';
    public const R_RATE = 'rate';
    public const R_SERVER = 'server';
    public const R_RESPONSE = 'response';
    public const R_URL_NOT_ALLOWED = 'url_not_allowed';
    public const R_TOO_MUCH = 'too_much';
    public const R_KEY = 'key';

    public function __construct(public readonly string $reason, string $detail = '')
    {
        parent::__construct($detail === '' ? $reason : $reason . ': ' . $detail);
    }

    /** Motif d'un code HTTP en erreur. */
    public static function fromStatus(int $status): self
    {
        $reasons = [400 => self::R_REFUSED, 401 => self::R_AUTH, 403 => self::R_FORBIDDEN,
            404 => self::R_REFUSED, 429 => self::R_RATE];

        return new self(
            $reasons[$status] ?? ($status >= 500 ? self::R_SERVER : self::R_RESPONSE),
            'HTTP ' . $status
        );
    }

    /** Message traduit, sans donnée venue de Scaleway. */
    public function label(): string
    {
        return match ($this->reason) {
            self::R_NETWORK   => __('Scaleway cannot be reached (network, proxy or firewall).', 'finops'),
            self::R_AUTH      => __(
                'Scaleway does not recognise the secret key: it is wrong, expired or deleted.',
                'finops'
            ),
            self::R_FORBIDDEN => __(
                'This key may not read the billing: give it the BillingReadOnly permission set.',
                'finops'
            ),
            self::R_REFUSED   => __('Scaleway refused the request: check the Organization ID.', 'finops'),
            self::R_RATE      => __('Scaleway limits the number of calls: try again in a few minutes.', 'finops'),
            self::R_SERVER    => __('Scaleway is unavailable: try again later.', 'finops'),
            self::R_TOO_MUCH  => __('Too much data to read at once: reduce the number of months.', 'finops'),
            self::R_KEY       => __('The key of this account is missing.', 'finops'),
            self::R_URL_NOT_ALLOWED => Http::urlNotAllowedMessage(),
            default           => __('Scaleway sent an unexpected answer.', 'finops'),
        };
    }
}
