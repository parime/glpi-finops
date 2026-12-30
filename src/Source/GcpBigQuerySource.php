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
 * Export de facturation Google Cloud lu dans BigQuery par un compte de service en lecture seule
 * (issue #5). Connexions et clés : onglet « Sources de coûts » de la configuration ; estimation et
 * lecture : page d'import.
 */
final class GcpBigQuerySource implements CostSource
{
    public function key(): string
    {
        return 'gcp-bigquery';
    }

    public function label(): string
    {
        return 'Google Cloud (BigQuery)';
    }

    public function description(): string
    {
        return __(
            'Daily costs, credits, taxes and adjustments per project, service and resource, read on request '
            . 'from the BigQuery billing export, within a volume limit.',
            'finops'
        );
    }

    public function icon(): string
    {
        return 'ti ti-brand-google';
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
