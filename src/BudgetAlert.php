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

namespace GlpiPlugin\Finops;

use GlpiPlugin\Finops\Compat\Base\RecordBase;

/**
 * Alerte émise pour un budget (issue #9) : une ligne par budget, par période et par niveau (seuil
 * d'alerte, dépassement, projection), écrite par BudgetMonitor et jamais modifiée. Elle garde les
 * montants du moment et sert d'historique ; son existence empêche de renvoyer la même alerte.
 */
class BudgetAlert extends RecordBase
{
    public const RIGHTNAME = Menu::RIGHTNAME;

    public static function getTypeName($nb = 0)
    {
        return _n('Budget alert', 'Budget alerts', $nb, 'finops');
    }

    /**
     * @return string
     */
    public static function getIcon()
    {
        return 'ti ti-bell-ringing';
    }

    /**
     * @param bool $full
     *
     * @return string
     */
    public static function getFormURL($full = true)
    {
        return Menu::url(Menu::TAB_BUDGETS, [], (bool) $full);
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canUpdate(): bool
    {
        return false;
    }

    public static function canPurge(): bool
    {
        return false;
    }

    /**
     * Alertes d'un budget, les plus récentes d'abord.
     *
     * @return list<array<string, mixed>>
     */
    public static function history(int $budgetId, int $limit = 50): array
    {
        global $DB;

        $rows = [];
        $iterator = $DB->request([
            'FROM'  => self::getTable(),
            'WHERE' => ['plugin_finops_costbudgets_id' => $budgetId],
            'ORDER' => ['date_creation DESC', 'id DESC'],
            'LIMIT' => $limit,
        ]);
        foreach ($iterator as $row) {
            $rows[] = [
                'id'         => (int) $row['id'],
                'period_key' => (string) $row['period_key'],
                'level'      => (string) $row['level'],
                'amount'     => (float) $row['amount'],
                'consumed'   => (float) $row['consumed'],
                'projected'  => (float) $row['projected'],
                'ratio'      => (int) $row['ratio'],
                'currency'   => (string) $row['currency'],
                'date'       => (string) $row['date_creation'],
            ];
        }

        return $rows;
    }
}
