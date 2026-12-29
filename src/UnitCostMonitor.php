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

use GlpiPlugin\Finops\Install\UnitCostTables;
use NotificationEvent;

/**
 * Coûts unitaires par mois (issue #167) et leurs alertes, sur le modèle des budgets : la tâche
 * automatique ou le bouton de la page compte les métriques tirées de GLPI, puis signale une fois par
 * mois et par niveau un coût unitaire trop haut ou en forte hausse, sur le dernier mois terminé.
 */
final class UnitCostMonitor
{
    public const CRON_NAME = 'unitcostalerts';

    public const EVENT_THRESHOLD = 'unitcost_threshold';
    public const EVENT_INCREASE = 'unitcost_increase';
    public const EVENTS = [self::EVENT_THRESHOLD, self::EVENT_INCREASE];

    public static function eventName(string $event): string
    {
        return $event === self::EVENT_INCREASE
            ? __('Unit cost increase', 'finops')
            : __('Unit cost above the threshold', 'finops');
    }

    /**
     * Les douze derniers mois d'une métrique, du plus ancien au mois en cours. $restricted : rien
     * n'est lu (la session ne voit pas tout le périmètre).
     *
     * @param array<string, mixed> $metric
     * @return list<array{month: string, complete: bool, cost: float|null, quantity: float|null,
     *     origin: string, value: float|null, reason: string, change: float|null}>
     */
    public static function series(array $metric, string $today, bool $restricted = false): array
    {
        $values = $restricted ? [] : UnitCostValues::all((int) $metric['id']);
        $rows = [];
        $previous = null;
        foreach (UnitCostMath::months($today) as $month) {
            $cost = null;
            if (!$restricted) {
                $bounds = UnitCostMath::bounds($month);
                // Mêmes portées que les budgets ; sans ligne de coût, pas de zéro.
                $usage = BudgetMonitor::consumption($metric, $bounds['start'], $bounds['end']);
                $cost = $usage['last_date'] === null ? null : $usage['consumed'];
            }
            $quantity = $values[$month]['value'] ?? null;
            $unit = $restricted
                ? ['value' => null, 'reason' => UnitCostMath::RESTRICTED]
                : UnitCostMath::unitCost($cost, $quantity);
            $rows[] = [
                'month'    => $month,
                'complete' => $month < substr($today, 0, 7),
                'cost'     => $cost,
                'quantity' => $quantity,
                'origin'   => $values[$month]['origin'] ?? '',
                'value'    => $unit['value'],
                'reason'   => $unit['reason'],
                'change'   => UnitCostMath::change($unit['value'], $previous),
            ];
            $previous = $unit['value'];
        }

        return $rows;
    }

    /**
     * Vérifie les métriques actives ($where en plus) : comptage GLPI, puis alertes nouvelles.
     *
     * @param array<mixed> $where
     * @return array{checked: int, alerts: int}
     */
    public static function check(array $where = [], ?string $today = null, bool $notify = true): array
    {
        global $DB;

        $today ??= date('Y-m-d');
        $now = $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s');
        $checked = 0;
        $alerts = 0;
        $iterator = $DB->request(['FROM' => UnitCostTables::METRICS, 'WHERE' => ['is_active' => 1] + $where]);
        foreach ($iterator as $metric) {
            $checked++;
            UnitCostValues::compute($metric, $today);
            $series = self::series($metric, $today);
            $latest = $series[count($series) - 2];
            $levels = UnitCostMath::levels(
                $latest['value'],
                $latest['change'],
                (float) $metric['threshold'],
                (int) $metric['increase_threshold']
            );
            foreach ($levels as $level) {
                $key = [
                    'plugin_finops_businessmetrics_id' => (int) $metric['id'],
                    'month'                            => $latest['month'],
                    'level'                            => $level,
                ];
                if (countElementsInTable(UnitCostTables::ALERTS, $key) > 0) {
                    continue;
                }
                $DB->insert(UnitCostTables::ALERTS, $key + [
                    'entities_id'   => (int) $metric['entities_id'],
                    'unit_cost'     => $latest['value'],
                    'cost'          => $latest['cost'],
                    'quantity'      => $latest['quantity'],
                    'change_pct'    => $latest['change'],
                    'currency'      => (string) $metric['currency'],
                    'date_creation' => $now,
                ]);
                $alerts++;
                $item = new BusinessMetric();
                if ($notify && $item->getFromDB((int) $metric['id'])) {
                    NotificationEvent::raiseEvent(
                        $level === UnitCostMath::LEVEL_INCREASE ? self::EVENT_INCREASE : self::EVENT_THRESHOLD,
                        $item,
                        ['entities_id' => (int) $metric['entities_id'], 'month' => $latest]
                    );
                }
            }
            $DB->update(UnitCostTables::METRICS, ['last_check' => $now], ['id' => (int) $metric['id']]);
        }

        return ['checked' => $checked, 'alerts' => $alerts];
    }

    /**
     * Alertes d'une métrique, les plus récentes d'abord.
     *
     * @return list<array<string, mixed>>
     */
    public static function history(int $metric): array
    {
        global $DB;

        return array_values(iterator_to_array($DB->request([
            'FROM'  => UnitCostTables::ALERTS,
            'WHERE' => ['plugin_finops_businessmetrics_id' => $metric],
            'ORDER' => ['date_creation DESC', 'id DESC'],
            'LIMIT' => 50,
        ])));
    }
}
