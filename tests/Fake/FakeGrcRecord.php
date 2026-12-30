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

use CommonDBTM;

/**
 * Object of GRC Manager without its tables (issue #14), for a GLPI where that plugin is not installed.
 * Same methods as the real classes of parime/glpi-iso27001-management (BusinessProcess, SupplierRisk).
 * Rows with "hidden" cannot be read by the session.
 */
abstract class FakeGrcRecord extends CommonDBTM
{
    /** @var array<class-string, list<array<string, mixed>>> */
    public static array $rows = [];

    public static bool $view = true;

    public static function canView(): bool
    {
        return self::$view;
    }

    /**
     * @param array<string, mixed> $condition
     * @param list<string> $order
     * @param int|null $limit
     * @return array<int, array<string, mixed>>
     */
    public function find($condition = [], $order = [], $limit = null)
    {
        return array_filter(
            self::$rows[static::class] ?? [],
            static fn (array $row): bool => array_intersect_assoc($condition, $row) === $condition
        );
    }

    /**
     * Fourth parameter of GLPI 12, accepted as an extra optional one over GLPI 11.
     *
     * @param-out bool|null $reauth_needed
     */
    public function can($ID, int $right, ?array &$input = null, null &$reauth_needed = null): bool
    {
        foreach (self::$rows[static::class] ?? [] as $row) {
            if ($row['id'] === $ID) {
                $this->fields = $row;

                return !isset($row['hidden']);
            }
        }

        return false;
    }

    public function getName($options = [])
    {
        return $this->fields['name'];
    }

    public function getLinkURL()
    {
        return '/fake/' . $this->fields['id'];
    }
}
