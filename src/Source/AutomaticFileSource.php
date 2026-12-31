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
 * Fichiers de coûts repris automatiquement d'un dossier du serveur, d'un stockage S3 ou d'Azure Blob
 * (issue #24) : mêmes formats que le dépôt manuel.
 */
final class AutomaticFileSource implements CostSource
{
    public function key(): string
    {
        return 'automatic-files';
    }

    public function label(): string
    {
        return __('Files read automatically', 'finops');
    }

    public function description(): string
    {
        return __(
            'Cost files dropped in a folder of the GLPI server, an S3 bucket or an Azure Blob container, in any '
            . 'of the file formats listed here.',
            'finops'
        );
    }

    public function icon(): string
    {
        return 'ti ti-folder-down';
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
