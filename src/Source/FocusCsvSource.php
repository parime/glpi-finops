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
 * Export de coûts au format FOCUS (FinOps Open Cost and Usage Specification 1.0 et suivantes,
 * https://focus.finops.org/focus-specification/), déposé comme un CSV : reconnu à ses colonnes par
 * CsvCostParser et lu d'après la spécification (voir Import\FocusFormat). Issue #105.
 */
final class FocusCsvSource implements CostSource
{
    public function key(): string
    {
        return CsvCostParser::FORMAT_FOCUS;
    }

    public function label(): string
    {
        return __('FOCUS file (FinOps Foundation)', 'finops');
    }

    public function description(): string
    {
        return __(
            'Cost export in the FOCUS format (AWS, Azure, Google Cloud, Oracle...), recognised from its '
            . 'columns: the billed cost of each line is imported.',
            'finops'
        );
    }

    public function icon(): string
    {
        return 'ti ti-file-certificate';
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
