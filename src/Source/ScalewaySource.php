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
 * Scaleway en lecture seule (issue #27) : consommation mensuelle par projet et catégorie de produit, lue
 * sur clic par l'API Billing. Comptes et clés : onglet « Sources de coûts » de la configuration ;
 * lecture : page d'import.
 */
final class ScalewaySource implements CostSource
{
    public function key(): string
    {
        return 'scaleway-billing';
    }

    public function label(): string
    {
        return 'Scaleway';
    }

    public function description(): string
    {
        return __(
            'Monthly consumption per project and product category, read on request from the Billing API.',
            'finops'
        );
    }

    public function icon(): string
    {
        return 'ti ti-cloud-computing';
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
