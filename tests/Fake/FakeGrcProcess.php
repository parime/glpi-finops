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
     * Like the real classes: links of items when the criteria name items, else processes.
     *
     * @param array<string, mixed> $condition
     * @param list<string> $order
     * @param int|null $limit
     * @return array<int, array<string, mixed>>
     */
    public function find($condition = [], $order = [], $limit = null)
    {
        if (isset($condition['id'])) {
            $rows = self::$rows[self::class] ?? [];

            return array_filter($rows, static fn (array $row): bool => in_array($row['id'], $condition['id'], true));
        }
        if (!isset($condition['items_id'])) {
            return parent::find($condition, $order, $limit);
        }
        $rows = [];
        foreach (self::$links as $process => $links) {
            foreach ($links as $link) {
                if (
                    $link['itemtype'] === $condition['itemtype']
                    && in_array($link['items_id'], $condition['items_id'], true)
                ) {
                    $rows[] = $link + ['plugin_grcmanager_businessprocesses_id' => $process];
                }
            }
        }

        return $rows;
    }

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
