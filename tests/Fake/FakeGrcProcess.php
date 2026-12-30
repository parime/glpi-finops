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
 * GlpiPlugin\Grcmanager\BusinessProcess, and BusinessProcessItem::getForProcess().
 */
final class FakeGrcProcess extends FakeGrcRecord
{
    /** @var array<int, list<array{itemtype: string, items_id: int}>> */
    public static array $links = [];

    /**
     * @return array<int, string>
     */
    public static function getDurationOptions(): array
    {
        return [4 => 'four'];
    }

    /**
     * @return list<array{itemtype: string, items_id: int}>
     */
    public static function getForProcess(int $processId): array
    {
        return self::$links[$processId] ?? [];
    }
}
