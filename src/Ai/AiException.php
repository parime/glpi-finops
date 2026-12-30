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

namespace GlpiPlugin\Finops\Ai;

use GlpiPlugin\Finops\Compat\Http;

/**
 * Lecture d'un fournisseur d'IA en échec. Le motif (constantes R_*) donne le message traduit
 * affiché ; le détail technique ne contient jamais la clé ni le texte renvoyé par le fournisseur.
 */
final class AiException extends \RuntimeException
{
    public const R_NETWORK = 'network';
    public const R_AUTH = 'auth';
    public const R_REFUSED = 'refused';
    public const R_EXPIRED = 'expired';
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
        return new self(match (true) {
            $status === 401, $status === 403 => self::R_AUTH,
            $status === 400, $status === 404 => self::R_REFUSED,
            // Anthropic : curseur de page expiré après un rafraîchissement des données.
            $status === 410                  => self::R_EXPIRED,
            $status === 429                  => self::R_RATE,
            $status >= 500                   => self::R_SERVER,
            default                          => self::R_RESPONSE,
        }, 'HTTP ' . $status);
    }

    /** Message traduit, sans donnée venue du fournisseur. */
    public function label(): string
    {
        return match ($this->reason) {
            self::R_NETWORK  => __('The AI provider cannot be reached (network, proxy or firewall).', 'finops'),
            self::R_AUTH     => __(
                'The AI provider refused the key: an administration key of the organization is needed.',
                'finops'
            ),
            self::R_REFUSED  => __(
                'The AI provider refused the request: check that this organization has access to the cost API.',
                'finops'
            ),
            self::R_EXPIRED  => __('The AI provider refreshed its data during the read: read again.', 'finops'),
            self::R_RATE     => __(
                'The AI provider limits the number of calls: try again in a few minutes.',
                'finops'
            ),
            self::R_SERVER   => __('The AI provider is unavailable: try again later.', 'finops'),
            self::R_TOO_MUCH => __('Too much data to read at once: reduce the number of months.', 'finops'),
            self::R_KEY      => __('The key of this account is missing.', 'finops'),
            self::R_URL_NOT_ALLOWED => Http::urlNotAllowedMessage(),
            default          => __('The AI provider sent an unexpected answer.', 'finops'),
        };
    }
}
