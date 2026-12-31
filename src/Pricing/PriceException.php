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

namespace GlpiPlugin\Finops\Pricing;

use GlpiPlugin\Finops\Compat\Http;

/** Lecture de prix publics en échec (issue #170). Le motif donne le message traduit ; rien ne vient du fournisseur. */
final class PriceException extends \RuntimeException
{
    public const R_NETWORK = 'network';
    public const R_RATE = 'rate';
    public const R_SERVER = 'server';
    public const R_RESPONSE = 'response';
    public const R_TOO_LARGE = 'too_large';
    public const R_URL_NOT_ALLOWED = 'url_not_allowed';
    /** Région, taille ou devise mal écrite : aucun appel n'est fait. */
    public const R_QUERY = 'query';

    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }

    public function label(): string
    {
        return match ($this->reason) {
            self::R_NETWORK         => __(
                'The Azure public prices cannot be reached (network, proxy or firewall).',
                'finops'
            ),
            self::R_RATE            => __('Azure limits the number of calls: try again in a few minutes.', 'finops'),
            self::R_SERVER          => __(
                'The Azure public prices are unavailable, or Azure does not know this currency: check it, or try '
                    . 'again later.',
                'finops'
            ),
            self::R_TOO_LARGE       => __('The answer of Azure is too large: give a more precise size.', 'finops'),
            self::R_URL_NOT_ALLOWED => Http::urlNotAllowedMessage(),
            self::R_QUERY           => __(
                'Give the Azure region (for example westeurope), the size (for example Standard_D2s_v5) and a '
                    . 'three-letter currency.',
                'finops'
            ),
            default                 => __('Azure sent an unexpected answer.', 'finops'),
        };
    }
}
