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
 * VMware vSphere lu en API ou par un fichier CSV (issue #10), coût du jour d'après les prix réglés.
 */
final class VsphereSource implements CostSource
{
    public function key(): string
    {
        return 'vmware';
    }

    public function label(): string
    {
        return 'VMware vSphere';
    }

    public function description(): string
    {
        return __(
            'Virtual machines read from vCenter in read-only mode, or from a CSV file, with a daily cost from their '
            . 'allocations and your prices.',
            'finops'
        );
    }

    public function icon(): string
    {
        return 'ti ti-stack-2';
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
