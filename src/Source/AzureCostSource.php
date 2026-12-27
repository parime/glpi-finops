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
 * Export Azure Cost Management « Cost and usage details » (coût réel ou amorti) déposé en CSV,
 * éventuellement compressé en gzip : reconnu à ses colonnes par CsvCostParser et lu d'après la
 * documentation de Microsoft (voir Import\AzureCostFormat). Issue #4 ; l'API Cost Details : AzureCostApiSource.
 */
final class AzureCostSource implements CostSource
{
    public function key(): string
    {
        return CsvCostParser::FORMAT_AZURE;
    }

    public function label(): string
    {
        return __('Azure Cost Management export file', 'finops');
    }

    public function description(): string
    {
        return __(
            'Azure Cost Management export (cost and usage details, actual or amortized cost) in CSV, '
            . 'compressed or not, recognised from its columns: the cost in billing currency of each line is imported.',
            'finops'
        );
    }

    public function icon(): string
    {
        return 'ti ti-brand-azure';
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
