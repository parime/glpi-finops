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

use GlpiPlugin\Finops\Import\CsvCostParser;

/**
 * Export de facturation Google Cloud déposé en CSV (issue #5) : résultat de la requête affichée sur la page
 * d'import (Gcp\BillingQuery), lancée dans la console de BigQuery. Lecture directe : GcpBigQuerySource.
 */
final class GcpBillingFileSource implements CostSource
{
    public function key(): string
    {
        return CsvCostParser::FORMAT_GCP;
    }

    public function label(): string
    {
        return __('Google Cloud billing export file', 'finops');
    }

    public function description(): string
    {
        return __(
            'Result, in CSV, of the query shown on the import page, run in the BigQuery console on the '
            . 'standard or detailed billing export: costs, credits, taxes and adjustments.',
            'finops'
        );
    }

    public function icon(): string
    {
        return 'ti ti-brand-google';
    }

    public function kind(): string
    {
        return self::KIND_FILE;
    }

    public function isAvailable(): bool
    {
        return true;
    }
}
