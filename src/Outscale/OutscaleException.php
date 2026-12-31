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

namespace GlpiPlugin\Finops\Outscale;

use GlpiPlugin\Finops\Compat\Http;

/**
 * Lecture d'OUTSCALE en échec. Le motif (constantes R_*) donne le message traduit affiché ; le détail
 * technique ne contient jamais la clé ni le texte renvoyé par OUTSCALE. Codes d'erreur officiels :
 * https://docs.outscale.com/api-errors.html
 */
final class OutscaleException extends \RuntimeException
{
    public const R_NETWORK = 'network';
    public const R_AUTH = 'auth';
    public const R_FORBIDDEN = 'forbidden';
    public const R_LOCKED = 'locked';
    public const R_RULES = 'rules';
    public const R_NOT_READY = 'not_ready';
    public const R_REFUSED = 'refused';
    public const R_RATE = 'rate';
    public const R_SERVER = 'server';
    public const R_RESPONSE = 'response';
    public const R_CURRENCY = 'currency';
    public const R_PRICE = 'price';
    public const R_URL_NOT_ALLOWED = 'url_not_allowed';
    public const R_KEYS = 'keys';

    /** Code d'erreur de l'API => motif ; les autres sont jugés sur le code HTTP. */
    private const CODES = [
        1    => self::R_AUTH,
        5    => self::R_FORBIDDEN,
        7    => self::R_FORBIDDEN,
        11   => self::R_LOCKED,
        13   => self::R_LOCKED,
        14   => self::R_RULES,
        3005 => self::R_NOT_READY,
        3023 => self::R_NOT_READY,
        4000 => self::R_AUTH,
    ];

    public function __construct(public readonly string $reason, string $detail = '')
    {
        parent::__construct($detail === '' ? $reason : $reason . ': ' . $detail);
    }

    /** Motif d'une réponse en erreur : son code OUTSCALE s'il est connu, sinon son code HTTP. */
    public static function fromResponse(int $status, string $body): self
    {
        $answer = json_decode($body, true, 16);
        $error = is_array($answer) && is_array($answer['Errors'] ?? null) ? $answer['Errors'][0] ?? null : null;
        $code = is_array($error) && is_scalar($error['Code'] ?? null) ? (int) $error['Code'] : 0;
        $reason = self::CODES[$code] ?? match (true) {
            $status === 401                 => self::R_AUTH,
            $status === 403                 => self::R_FORBIDDEN,
            $status === 429                 => self::R_RATE,
            $status >= 500                  => self::R_SERVER,
            $status >= 400                  => self::R_REFUSED,
            default                         => self::R_RESPONSE,
        };

        return new self($reason, 'HTTP ' . $status . ', code ' . $code);
    }

    /** Message traduit, sans donnée venue d'OUTSCALE. */
    public function label(): string
    {
        return match ($this->reason) {
            self::R_NETWORK   => __('OUTSCALE cannot be reached (network, proxy or firewall).', 'finops'),
            self::R_AUTH      => __(
                'OUTSCALE does not recognise the access key: check the two keys and the region.',
                'finops'
            ),
            self::R_FORBIDDEN => __(
                'This key may not read the consumption: allow the api:ReadConsumptionAccount action.',
                'finops'
            ),
            self::R_LOCKED    => __(
                'OUTSCALE locked the access after too many failed attempts: wait before trying again.',
                'finops'
            ),
            self::R_RULES     => __(
                'The API access rules of the OUTSCALE account refuse this server: allow its IP address.',
                'finops'
            ),
            self::R_NOT_READY => __(
                'OUTSCALE has not computed the consumption of these days yet: read again tomorrow.',
                'finops'
            ),
            self::R_REFUSED   => __('OUTSCALE refused the request.', 'finops'),
            self::R_RATE      => __('OUTSCALE limits the number of calls: try again in a few minutes.', 'finops'),
            self::R_SERVER    => __('OUTSCALE is unavailable: try again later.', 'finops'),
            self::R_CURRENCY  => __(
                'OUTSCALE gives prices without their currency, so no cost is imported.',
                'finops'
            ),
            self::R_PRICE     => __(
                'OUTSCALE gives the consumption of this account without any price, so no cost is imported.',
                'finops'
            ),
            self::R_KEYS      => __('The keys of this account are missing.', 'finops'),
            self::R_URL_NOT_ALLOWED => Http::urlNotAllowedMessage(),
            default           => __('OUTSCALE sent an unexpected answer.', 'finops'),
        };
    }
}
