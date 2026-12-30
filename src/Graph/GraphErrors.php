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

namespace GlpiPlugin\Finops\Graph;

use GlpiPlugin\Finops\Azure\AzureException;

/**
 * Messages traduits des lectures de Microsoft Graph en échec, sans donnée venue de Microsoft. Les
 * motifs sont ceux d'AzureException (même jeton) ; erreurs de Microsoft Graph, code HTTP et
 * « error.code » : https://learn.microsoft.com/en-us/graph/errors.
 */
final class GraphErrors
{
    /** Lecture des abonnements. */
    public static function label(string $reason): string
    {
        return match ($reason) {
            AzureException::R_DENIED   => __(
                'Microsoft Graph refused access: grant the application permission LicenseAssignment.Read.All to '
                . 'this application, then give admin consent.',
                'finops'
            ),
            AzureException::R_NETWORK  => __(
                'Microsoft Graph cannot be reached (network, proxy or firewall).',
                'finops'
            ),
            AzureException::R_RATE     => __(
                'Microsoft Graph limits the number of calls: try again in a few minutes.',
                'finops'
            ),
            AzureException::R_SERVER   => __('Microsoft Graph is unavailable: try again later.', 'finops'),
            AzureException::R_KEYS     => __('The identifiers of this Microsoft 365 tenant are incomplete.', 'finops'),
            AzureException::R_AUTH, AzureException::R_URL_NOT_ALLOWED => (new AzureException($reason))->label(),
            default                    => __('Microsoft Graph sent an unexpected answer.', 'finops'),
        };
    }

    /** Lecture facultative des comptes désactivés. */
    public static function disabledLabel(string $reason): string
    {
        return match ($reason) {
            AzureException::R_DENIED   => __(
                'Disabled accounts not read: grant the application permission User.Read.All to this application, '
                . 'then give admin consent, or turn this optional reading off.',
                'finops'
            ),
            AzureException::R_TOO_MUCH => __(
                'Disabled accounts not counted: this tenant has too many of them for one read.',
                'finops'
            ),
            default                    => self::label($reason),
        };
    }
}
