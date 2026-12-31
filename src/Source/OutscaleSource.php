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
 * OUTSCALE en lecture seule (issue #28) : consommation mensuelle par ressource, lue sur clic par
 * l'action ReadConsumptionAccount. Comptes et clés : onglet « Sources de coûts » de la configuration ;
 * lecture : page d'import.
 */
final class OutscaleSource implements CostSource
{
    public function key(): string
    {
        return 'outscale-consumption';
    }

    public function label(): string
    {
        return 'OUTSCALE';
    }

    public function description(): string
    {
        return __(
            'Monthly consumption per resource, read on request from the OUTSCALE API.',
            'finops'
        );
    }

    public function icon(): string
    {
        return 'ti ti-cloud-lock';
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
