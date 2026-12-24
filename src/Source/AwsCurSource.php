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
 * Export AWS Cost and Usage Report (CUR historique ou CUR 2.0) déposé en CSV, éventuellement
 * compressé en gzip : reconnu à ses colonnes par CsvCostParser et lu d'après la documentation
 * d'AWS (voir Import\AwsCurFormat). Issue #3 ; l'API Cost Explorer : AwsCostExplorerSource.
 */
final class AwsCurSource implements CostSource
{
    public function key(): string
    {
        return CsvCostParser::FORMAT_AWS_CUR;
    }

    public function label(): string
    {
        return __('AWS Cost and Usage Report file', 'finops');
    }

    public function description(): string
    {
        return __(
            'AWS Cost and Usage Report (legacy CUR or CUR 2.0) in CSV, compressed or not, recognised from '
            . 'its columns: the unblended cost of each line is imported.',
            'finops'
        );
    }

    public function icon(): string
    {
        return 'ti ti-brand-aws';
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
