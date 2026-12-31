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

use DbUtils;
use GlpiPlugin\Finops\Install\BudgetTables;
use GlpiPlugin\Finops\Install\CostTables;
use NotificationEvent;

/**
 * Surveillance des budgets (issue #9) : consommation d'un budget sur sa période en cours à partir
 * des lignes de coût importées (même devise seulement), projection de fin de période, niveaux
 * d'alerte atteints. La vérification (tâche automatique ou bouton de la page Budgets) enregistre
 * chaque niveau atteint une seule fois par période (BudgetAlert) et déclenche la notification GLPI
 * correspondante. Le plugin signale ; rien n'est modifié chez le fournisseur.
 */
final class BudgetMonitor
{
    public const CRON_NAME = 'budgetalerts';

    public const EVENT_WARNING = 'budget_warning';
    public const EVENT_EXCEEDED = 'budget_exceeded';
    public const EVENT_PROJECTION = 'budget_projection';
    /** Réalisé et commandes engagées au-dessus du budget (issue #140). */
    public const EVENT_COMMITTED = 'budget_committed';
    public const EVENTS = [
        self::EVENT_WARNING, self::EVENT_EXCEEDED, self::EVENT_PROJECTION, self::EVENT_COMMITTED,
    ];

    /**
     * Nom d'un événement, pour Configuration > Notifications.
     */
    public static function eventName(string $event): string
    {
        return match ($event) {
            self::EVENT_WARNING    => __('Budget warning threshold reached', 'finops'),
            self::EVENT_EXCEEDED   => __('Budget exceeded', 'finops'),
            self::EVENT_PROJECTION => __('Budget projection above the amount', 'finops'),
            self::EVENT_COMMITTED  => __('Budget exceeded by the purchase orders', 'finops'),
            default                => $event,
        };
    }

    public static function eventForLevel(string $level): string
    {
        return match ($level) {
            BudgetMath::LEVEL_EXCEEDED   => self::EVENT_EXCEEDED,
            BudgetMath::LEVEL_PROJECTION => self::EVENT_PROJECTION,
            BudgetMath::LEVEL_COMMITTED  => self::EVENT_COMMITTED,
            default                      => self::EVENT_WARNING,
        };
    }

    /**
     * Évaluation d'un budget sur la période qui contient $today (aujourd'hui par défaut). Le consommé réunit
     * les coûts importés et les factures des commandes imputées au budget ; le reste à facturer des commandes
     * est à part, dans « committed » (issue #140).
     *
     * @param array<string, mixed> $budget Ligne de la table des budgets.
     * @return array{period_key: string, period_start: string, period_end: string, consumed: float,
     *     projected: float|null, ratio: int, remaining: float, last_date: string, levels: list<string>,
     *     status: string, imported: float, invoiced: float, committed: float, engaged_ratio: int,
     *     uncounted: list<array{currency: string, amount: float}>}
     */
    public static function evaluate(array $budget, ?string $today = null): array
    {
        $today ??= date('Y-m-d');
        $period = BudgetMath::period((string) $budget['period'], $today);
        $usage = self::consumption($budget, $period['start'], $period['end']);
        $amount = (float) $budget['amount'];
        $orders = PurchaseBudget::forPeriod($budget, $period['start'], $period['end']);
        $consumed = round($usage['consumed'] + $orders['invoiced'], 4);
        $engaged = $consumed + $orders['committed'];
        $projected = BudgetMath::projection($usage['consumed'], $period, $usage['last_date'], $today);
        if ($orders['invoiced'] !== 0.0 || $orders['committed'] > 0) {
            // Les achats s'ajoutent à la projection des coûts importés sans être prolongés jour par jour.
            $projected = round(($projected ?? 0.0) + $orders['invoiced'] + $orders['committed'], 4);
        }
        $levels = BudgetMath::levels(
            $amount,
            $consumed,
            $projected,
            (int) $budget['warning_threshold'],
            (int) $budget['critical_threshold'],
            (int) $budget['alert_projection'] === 1,
            $orders['committed']
        );

        return [
            'period_key'   => $period['key'],
            'period_start' => $period['start'],
            'period_end'   => $period['end'],
            'consumed'     => $consumed,
            'projected'    => $projected,
            'ratio'        => BudgetMath::ratio($amount, $consumed),
            'remaining'    => round($amount - $engaged, 4),
            'last_date'    => (string) ($usage['last_date'] ?? ''),
            'levels'       => $levels,
            'status'       => BudgetMath::status($levels, $projected),
            'imported'     => $usage['consumed'],
            'invoiced'     => $orders['invoiced'],
            'committed'    => $orders['committed'],
            'engaged_ratio' => BudgetMath::ratio($amount, $engaged),
            'uncounted'    => $orders['uncounted'],
        ];
    }

    /**
     * Critères des lignes de coût d'un budget, toutes dates : entité (et ses filles si récursif), devise,
     * fournisseur ou compte. Une portée par étiquette se vérifie ensuite avec scopeTag() et hasTag().
     *
     * @param array<string, mixed> $budget
     * @return array<string, mixed>
     */
    public static function lineCriteria(array $budget): array
    {
        $entities = (int) $budget['is_recursive'] === 1
            ? getSonsOf('glpi_entities', (int) $budget['entities_id'])
            : [(int) $budget['entities_id']];
        $where = ['entities_id' => array_values($entities), 'currency' => (string) $budget['currency']];
        $scope = (string) $budget['scope_type'];
        if ($scope === CostBudget::SCOPE_PROVIDER || $scope === CostBudget::SCOPE_ACCOUNT) {
            $where[$scope] = (string) $budget['scope_value'];
        }

        return $where;
    }

    /**
     * Étiquette (clé, valeur attendue en minuscules) d'un budget par étiquette ou par centre de coût.
     *
     * @param array<string, mixed> $budget
     * @return array{0: string, 1: string}|null
     */
    public static function scopeTag(array $budget): ?array
    {
        $scope = (string) $budget['scope_type'];
        $value = (string) $budget['scope_value'];
        if ($scope === CostBudget::SCOPE_TAG) {
            [$key, $value] = array_pad(explode('=', $value, 2), 2, '');
        } elseif ($scope === CostBudget::SCOPE_COST_CENTER) {
            $key = TagPolicy::parseList(Config::load()['cost_center_tag'])[0] ?? 'cost-center';
        } else {
            return null;
        }

        return [trim($key), mb_strtolower(trim($value))];
    }

    /**
     * @param array<string, mixed> $line Ligne ou groupe de lignes, avec la colonne tags.
     * @param array{0: string, 1: string} $tag
     */
    public static function hasTag(array $line, array $tag): bool
    {
        $tags = TagPolicy::decode(isset($line['tags']) ? (string) $line['tags'] : null);

        return mb_strtolower(TagPolicy::value($tags, $tag[0])) === $tag[1];
    }

    /**
     * Coût des lignes importées dans la portée du budget (entité et, si récursif, ses filles ;
     * fournisseur, compte, centre de coût ou étiquette), dans sa devise, entre deux dates, et
     * dernier jour de données.
     *
     * @param array<string, mixed> $budget
     * @return array{consumed: float, last_date: string|null}
     */
    public static function consumption(array $budget, string $start, string $end): array
    {
        global $DB;

        $where = self::lineCriteria($budget) + [
            ['usage_date' => ['>=', $start]],
            ['usage_date' => ['<=', $end]],
        ];
        $tag = self::scopeTag($budget);
        if ($tag !== null) {
            // Étiquettes en JSON : agrégées par jeu d'étiquettes, filtrées en PHP (clé sans la casse).
            $consumed = 0.0;
            $last = null;
            // Étiquettes virtuelles (issue #168) : appliquées à la lecture, montants inchangés.
            $virtual = VirtualTagResolver::forPeriod([$tag[0]], substr($start, 0, 7), substr($end, 0, 7));
            $columns = $virtual->columns(['tags']);
            $iterator = $virtual->apply($DB->request([
                'SELECT'  => [...$columns, 'SUM' => 'cost AS total', 'MAX' => 'usage_date AS last'],
                'FROM'    => CostTables::LINES,
                'WHERE'   => $where,
                'GROUPBY' => $columns,
            ]));
            foreach ($iterator as $row) {
                if (!self::hasTag($row, $tag)) {
                    continue;
                }
                $consumed += (float) $row['total'];
                $last = max($last ?? '', (string) $row['last']);
            }

            return ['consumed' => round($consumed, 4), 'last_date' => $last];
        }
        $row = $DB->request([
            'SELECT' => ['SUM' => 'cost AS total', 'MAX' => 'usage_date AS last'],
            'FROM'   => CostTables::LINES,
            'WHERE'  => $where,
        ])->current();

        return [
            'consumed'  => round((float) ($row['total'] ?? 0), 4),
            'last_date' => isset($row['last']) ? (string) $row['last'] : null,
        ];
    }

    /**
     * Vérifie les budgets actifs ($where en plus : par exemple ceux des entités de la session) :
     * un niveau atteint pour la première fois dans la période est enregistré (historique) et notifié.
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
        $iterator = $DB->request(['FROM' => BudgetTables::BUDGETS, 'WHERE' => ['is_active' => 1] + $where]);
        foreach ($iterator as $budget) {
            $checked++;
            $evaluation = self::evaluate($budget, $today);
            foreach ($evaluation['levels'] as $level) {
                $exists = countElementsInTable(BudgetTables::ALERTS, [
                    'plugin_finops_costbudgets_id' => (int) $budget['id'],
                    'period_key'                   => $evaluation['period_key'],
                    'level'                        => $level,
                ]) > 0;
                if ($exists) {
                    continue;
                }
                $DB->insert(BudgetTables::ALERTS, [
                    'plugin_finops_costbudgets_id' => (int) $budget['id'],
                    'entities_id'                  => (int) $budget['entities_id'],
                    'period_key'                   => $evaluation['period_key'],
                    'level'                        => $level,
                    'amount'                       => (float) $budget['amount'],
                    'consumed'                     => $evaluation['consumed'],
                    'projected'                    => $evaluation['projected'] ?? 0.0,
                    'ratio'                        => $evaluation['ratio'],
                    'currency'                     => (string) $budget['currency'],
                    'date_creation'                => $now,
                ]);
                $alerts++;
                if ($notify) {
                    $item = new CostBudget();
                    if ($item->getFromDB((int) $budget['id'])) {
                        NotificationEvent::raiseEvent(self::eventForLevel($level), $item, [
                            'entities_id' => (int) $budget['entities_id'],
                            'evaluation'  => $evaluation,
                            'level'       => $level,
                        ]);
                    }
                }
            }
            $DB->update(BudgetTables::BUDGETS, [
                'last_status' => $evaluation['status'],
                'last_check'  => $now,
            ], ['id' => (int) $budget['id']]);
        }

        return ['checked' => $checked, 'alerts' => $alerts];
    }

    /**
     * Chiffres de la page d'accueil, sur les budgets actifs des entités de la session.
     *
     * @return array{total: int, exceeded: int, at_risk: int}
     */
    public static function summary(?string $today = null): array
    {
        $summary = ['total' => 0, 'exceeded' => 0, 'at_risk' => 0];
        foreach (CostBudget::listing('', $today) as $row) {
            if (!$row['is_active']) {
                continue;
            }
            $summary['total']++;
            if ($row['status'] === BudgetMath::STATUS_EXCEEDED) {
                $summary['exceeded']++;
            } elseif (in_array($row['status'], CostBudget::AT_RISK, true)) {
                $summary['at_risk']++;
            }
        }

        return $summary;
    }

    /**
     * Restriction aux budgets des entités de la session, pour le bouton « Vérifier maintenant ».
     *
     * @return array<mixed>
     */
    public static function sessionWhere(): array
    {
        return (new DbUtils())->getEntitiesRestrictCriteria(BudgetTables::BUDGETS, '', '', true);
    }
}
