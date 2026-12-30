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

namespace GlpiPlugin\Finops\OpenCost;

use GlpiPlugin\Finops\Compat\Http;

/**
 * Lecture d'OpenCost en échec. Le motif (constantes R_*) donne le message traduit affiché ; le détail
 * technique ne contient jamais le jeton ni le texte renvoyé par le serveur.
 */
final class OpenCostException extends \RuntimeException
{
    public const R_NETWORK = 'network';
    public const R_TLS = 'tls';
    public const R_AUTH = 'auth';
    public const R_NOT_FOUND = 'not_found';
    public const R_RATE = 'rate';
    public const R_SERVER = 'server';
    public const R_RESPONSE = 'response';
    public const R_URL_NOT_ALLOWED = 'url_not_allowed';
    public const R_TOO_MUCH = 'too_much';
    public const R_CONFIG = 'config';
    /** Une autre lecture du même cluster a avancé pendant celle-ci. */
    public const R_BUSY = 'busy';

    public function __construct(public readonly string $reason, string $detail = '')
    {
        parent::__construct($detail === '' ? $reason : $reason . ': ' . $detail);
    }

    /** Message traduit, sans donnée venue du serveur. */
    public function label(): string
    {
        return match ($this->reason) {
            self::R_NETWORK   => __('OpenCost cannot be reached (address, network, proxy or firewall).', 'finops'),
            self::R_TLS       => __(
                'The certificate of OpenCost is not trusted: install its authority on the GLPI server, '
                . 'or allow self-signed certificates for this cluster.',
                'finops'
            ),
            self::R_AUTH      => __('OpenCost refused the access: check the token.', 'finops'),
            self::R_NOT_FOUND => __(
                'This address does not answer like OpenCost (/allocation not found). Give the address of '
                . 'the API, not the one of the web interface.',
                'finops'
            ),
            self::R_RATE      => __('Too many calls to OpenCost: try again in a few minutes.', 'finops'),
            self::R_SERVER    => __(
                'OpenCost could not compute the costs: check its connection to Prometheus, then try again.',
                'finops'
            ),
            self::R_TOO_MUCH  => __('Too many workloads to read at once.', 'finops'),
            self::R_CONFIG    => __('The address of this cluster is incomplete.', 'finops'),
            self::R_BUSY      => __('Another read of this cluster is running: try again later.', 'finops'),
            self::R_URL_NOT_ALLOWED => Http::urlNotAllowedMessage(),
            default           => __('OpenCost sent an unexpected answer.', 'finops'),
        };
    }
}
