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

namespace GlpiPlugin\Finops\Source;

/**
 * Licences Microsoft 365 lues dans Microsoft Graph, en lecture seule (issue #172). Locataires : onglet
 * « Sources de coûts » de la configuration ; lecture et résultat : Optimisation > Licences
 * Microsoft 365. Cette source ne crée aucune ligne de coût.
 */
final class Microsoft365Source implements CostSource
{
    public const KEY = 'microsoft365';

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return __('Microsoft 365 licenses (Microsoft Graph)', 'finops');
    }

    public function description(): string
    {
        return __(
            'Licenses bought, assigned and unused, with the estimated saving. No cost line is created: the '
            . 'totals never change.',
            'finops'
        );
    }

    public function icon(): string
    {
        return 'ti ti-license';
    }

    public function kind(): string
    {
        return self::KIND_API;
    }

    public function isAvailable(): bool
    {
        return true;
    }
}
