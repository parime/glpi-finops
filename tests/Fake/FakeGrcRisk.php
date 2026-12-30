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

namespace GlpiPlugin\Finops\Tests\Fake;

/**
 * GlpiPlugin\Grcmanager\SupplierRisk, and the tiers of SupplierCriticality.
 */
final class FakeGrcRisk extends FakeGrcRecord
{
    /** @var array<int, string> */
    public static array $tiers = [];

    /**
     * @return array<string, string>
     */
    public static function getRiskLevels(): array
    {
        return ['low' => 'L', 'medium' => 'M', 'high' => 'H', 'critical' => 'C'];
    }

    public static function tierOf(int $suppliersId): string
    {
        return self::$tiers[$suppliersId] ?? '';
    }

    /**
     * @return array<string, array{label: string}>
     */
    public static function tierInfos(): array
    {
        return ['critical' => ['label' => 'C'], 'low' => ['label' => 'L']];
    }
}
