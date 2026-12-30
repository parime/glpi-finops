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
 * API /allocation d'OpenCost en lecture seule (issue #131) : coûts d'un cluster Kubernetes par
 * namespace et par charge de travail. Clusters : onglet « Sources de coûts » de la configuration ;
 * lecture : page d'import.
 */
final class OpenCostSource implements CostSource
{
    public const KEY = 'opencost';

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return __('OpenCost (Kubernetes)', 'finops');
    }

    public function description(): string
    {
        return __(
            'Costs of a Kubernetes cluster per namespace and workload: they split the cost of the nodes '
            . 'already imported, or are added if the cluster is billed nowhere else.',
            'finops'
        );
    }

    public function icon(): string
    {
        return 'ti ti-topology-star-3';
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
