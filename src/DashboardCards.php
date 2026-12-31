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
use GlpiPlugin\Finops\Install\AiTables;
use GlpiPlugin\Finops\Install\AwsTables;
use GlpiPlugin\Finops\Install\AzureTables;
use GlpiPlugin\Finops\Install\CostTables;
use GlpiPlugin\Finops\Install\GcpTables;
use GlpiPlugin\Finops\Install\ImportSourceTables;
use GlpiPlugin\Finops\Install\M365Tables;
use GlpiPlugin\Finops\Install\OpenCostTables;
use GlpiPlugin\Finops\Install\OutscaleTables;
use GlpiPlugin\Finops\Install\OvhTables;
use GlpiPlugin\Finops\Install\SangforTables;
use GlpiPlugin\Finops\Install\ScalewayTables;
use GlpiPlugin\Finops\Install\VirtualTables;
use Session;

/**
 * Cartes FinOps du tableau de bord natif de GLPI (issue #23, hook « dashboard_cards ») : coût du
 * dernier mois importé, évolution sur le mois précédent, principaux fournisseurs et services,
 * ressources non rattachées à un actif, budgets dépassés ou menacés, sources de coûts en erreur,
 * anomalies de coût récentes (issue #18), projection de fin de mois et prévision des mois suivants
 * (issue #17).
 *
 * Un tableau de bord GLPI est partagé : une carte ajoutée par un administrateur s'affiche à tous ceux
 * qui voient ce tableau de bord. Les cartes ne sont donc proposées qu'avec le droit de lecture du
 * plugin (sans lui, GLPI ne trouve pas la carte et n'affiche rien), et chaque fournisseur de données
 * vérifie de nouveau ce droit et ne renvoie rien sans lui. Toutes les sommes sont limitées aux
 * entités de la session, et jamais additionnées entre devises : chaque carte de montant porte sur la
 * devise principale du mois (DashboardMath::mainCurrency()).
 */
final class DashboardCards
{
    public const PREFIX = 'plugin_finops_';
    /** Mois connus affichés par la carte de prévision, avant les mois prévus. */
    public const CHART_MONTHS = 6;

    /**
     * Catalogue des cartes, ajouté à celui de GLPI (Plugin::doHookFunction passe les cartes des
     * plugins appelés avant).
     *
     * @param array<string, mixed>|null $cards
     * @return array<string, mixed>
     */
    public static function cards(?array $cards = null): array
    {
        $cards ??= [];
        if (!self::canView()) {
            return $cards;
        }
        $group = __('FinOps', 'finops');
        $charts = ['multipleNumber', 'summaryNumbers', 'hbar', 'bar', 'pie', 'donut'];
        $own = [
            'month_cost'         => [['bigNumber'], __('FinOps: cost of the last imported month', 'finops')],
            'month_trend'        => [['bigNumber'], __('FinOps: change from the previous month (%)', 'finops')],
            'top_providers'      => [$charts, __('FinOps: main providers of the month', 'finops')],
            'top_services'       => [$charts, __('FinOps: main services of the month', 'finops')],
            'unlinked_resources' => [['bigNumber'], __('FinOps: resources not linked to an asset', 'finops')],
            'budget_status'      => [$charts, __('FinOps: budgets compared with costs', 'finops')],
            'unit_costs'         => [$charts, __('FinOps: unit costs of the last complete month', 'finops')],
            'sources_in_error'   => [['bigNumber'], __('FinOps: cost sources in error', 'finops')],
            'cost_anomalies'     => [['bigNumber'], sprintf(
                __('FinOps: cost anomalies of the last %d days', 'finops'),
                CostAnomaly::CARD_DAYS
            )],
            'month_end_forecast' => [['bigNumber'], __('FinOps: projected cost at the end of the month', 'finops')],
            // Barres seulement : une série sans valeur un mois donné vaut 0, ce qu'une ligne
            // montrerait comme une chute.
            'cost_forecast'      => [['bars'], __('FinOps: costs of the last months and forecast', 'finops')],
            // Recommandations des fournisseurs (issue #132), dans la devise principale.
            'provider_savings'   => [
                ['multipleNumber', 'summaryNumbers'],
                __('FinOps: identified and achieved savings (provider recommendations)', 'finops'),
            ],
        ];
        $providers = [
            'month_cost'         => 'monthCost',
            'month_trend'        => 'monthTrend',
            'top_providers'      => 'topProviders',
            'top_services'       => 'topServices',
            'unlinked_resources' => 'unlinkedResources',
            'budget_status'      => 'budgetStatus',
            'unit_costs'         => 'unitCosts',
            'sources_in_error'   => 'sourcesInError',
            'cost_anomalies'     => 'costAnomalies',
            'month_end_forecast' => 'monthEndForecast',
            'cost_forecast'      => 'costForecast',
            'provider_savings'   => 'providerSavings',
        ];
        foreach ($own as $key => [$types, $label]) {
            $cards[self::PREFIX . $key] = [
                'widgettype' => $types,
                'group'      => $group,
                'label'      => $label,
                'provider'   => self::class . '::' . $providers[$key],
                // Montants de la session : pas de cache partagé entre utilisateurs.
                'cache'      => false,
            ];
        }

        return $cards;
    }

    /** Droit de lecture du plugin, condition de toutes les cartes. */
    public static function canView(): bool
    {
        return (bool) Session::haveRight(Menu::RIGHTNAME, READ);
    }

    /**
     * Coût total du dernier mois importé, dans sa devise principale.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public static function monthCost(array $params = []): array
    {
        if (!self::canView()) {
            return [];
        }
        $month = self::month();
        if ($month['month'] === '') {
            return self::big(0, __('No cost imported yet', 'finops'), 'ti ti-report-money');
        }

        return self::big(
            round($month['current'], 2),
            sprintf(__('Cost of %1$s (%2$s)', 'finops'), Display::month($month['month']), $month['currency']),
            'ti ti-report-money'
        );
    }

    /**
     * Évolution, en pourcentage, du coût du dernier mois importé sur le mois précédent.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public static function monthTrend(array $params = []): array
    {
        if (!self::canView()) {
            return [];
        }
        $month = self::month();
        $trend = DashboardMath::trend($month['current'], $month['previous']);
        if ($trend === null) {
            return self::big(0, __('No previous month to compare with', 'finops'), 'ti ti-trending-up');
        }

        return self::big(
            $trend,
            sprintf(
                __('Change from %1$s to %2$s, in %% (%3$s)', 'finops'),
                Display::month(DashboardMath::previousMonth($month['month'])),
                Display::month($month['month']),
                $month['currency']
            ),
            $trend > 0 ? 'ti ti-trending-up' : 'ti ti-trending-down'
        );
    }

    /**
     * Principaux fournisseurs du dernier mois importé, dans sa devise principale.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public static function topProviders(array $params = []): array
    {
        return self::top('provider', $params);
    }

    /**
     * Principaux services du dernier mois importé, dans sa devise principale.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public static function topServices(array $params = []): array
    {
        return self::top('service', $params);
    }

    /**
     * Ressources des entités de la session qui ne sont rattachées à aucun actif de GLPI.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public static function unlinkedResources(array $params = []): array
    {
        if (!self::canView()) {
            return [];
        }
        $count = countElementsInTable(
            CostTables::RESOURCES,
            self::entityWhere(CostTables::RESOURCES) + ['items_id' => 0]
        );

        return self::big(
            $count,
            __('Resources not linked to an asset', 'finops'),
            'ti ti-link-off',
            Menu::url(Menu::TAB_RESOURCES, ['unlinked' => 1])
        );
    }

    /**
     * Anomalies de coût (issue #18) des CostAnomaly::CARD_DAYS derniers jours : un nombre, jamais une
     * somme de montants (devises différentes).
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public static function costAnomalies(array $params = []): array
    {
        if (!self::canView()) {
            return [];
        }

        return self::big(
            CostAnomaly::recentCount(),
            sprintf(__('Sudden cost increases in the last %d days', 'finops'), CostAnomaly::CARD_DAYS),
            CostAnomaly::getIcon(),
            Menu::url(Menu::TAB_ANOMALIES)
        );
    }

    /**
     * Projection de fin du dernier mois connu (issue #17), dans la devise principale (la plus
     * coûteuse du dernier mois), avec son intervalle.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public static function monthEndForecast(array $params = []): array
    {
        if (!self::canView()) {
            return [];
        }
        $report = CostForecast::report()[0] ?? null;
        if ($report === null) {
            return self::big(0, __('No cost imported yet', 'finops'), 'ti ti-calendar-stats');
        }
        $end = $report['month_end'];
        if ($end === null) {
            return self::big(
                $report['last_total'],
                sprintf(
                    __('Cost of %1$s (%2$s)', 'finops'),
                    Display::month($report['last_month']),
                    $report['currency']
                ),
                'ti ti-calendar-stats',
                Menu::url(Menu::TAB_FORECAST)
            );
        }

        return self::big(
            $end['projected'],
            sprintf(
                __('Projected end of %1$s (%2$s), range %3$s to %4$s', 'finops'),
                Display::month($report['last_month']),
                $report['currency'],
                Display::number($end['low']),
                Display::number($end['high'])
            ),
            'ti ti-calendar-stats',
            Menu::url(Menu::TAB_FORECAST)
        );
    }

    /**
     * Coûts des derniers mois et prévision des mois suivants (issue #17), dans la devise principale :
     * série des coûts connus, série de la prévision (projection du mois en cours comprise).
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public static function costForecast(array $params = []): array
    {
        if (!self::canView()) {
            return [];
        }
        $label = (string) ($params['label'] ?? '');
        $report = CostForecast::report()[0] ?? null;
        if ($report === null) {
            return ['data' => ['nodata' => true], 'label' => $label, 'icon' => 'ti ti-chart-line'];
        }
        $chart = DashboardMath::forecastChart($report, self::CHART_MONTHS);

        return [
            'data'  => [
                'labels' => $chart['labels'],
                'series' => [
                    ['name' => __('Cost', 'finops'), 'data' => $chart['actual']],
                    ['name' => __('Forecast', 'finops'), 'data' => $chart['forecast']],
                ],
            ],
            'label' => sprintf('%1$s (%2$s)', $label, $report['currency']),
            'icon'  => 'ti ti-chart-line',
        ];
    }

    /**
     * Coût unitaire du dernier mois terminé de chaque métrique active (issue #167), avec devise,
     * numérateur et dénominateur dans le libellé. Une métrique non calculable n'est jamais montrée
     * à 0 : elle est comptée dans le titre.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public static function unitCosts(array $params = []): array
    {
        if (!self::canView()) {
            return [];
        }
        $data = [];
        $missing = 0;
        foreach (BusinessMetric::listing() as $metric) {
            if (!$metric['is_active']) {
                continue;
            }
            $month = $metric['latest'];
            if ($month['value'] === null) {
                $missing++;
                continue;
            }
            $data[] = [
                'number' => round($month['value'], 2),
                'label'  => sprintf(
                    __('%1$s: %2$s per %3$s, %4$s (%5$s / %6$s)', 'finops'),
                    $metric['name'],
                    $metric['currency'],
                    $metric['unit'],
                    Display::month($month['month']),
                    Display::number($month['cost']),
                    Display::short($month['quantity'])
                ),
                'url'    => $metric['url'],
            ];
        }
        $label = (string) ($params['label'] ?? '');
        if ($missing > 0) {
            $label = sprintf(__('%1$s (%2$d not computable)', 'finops'), $label, $missing);
        }

        return ['data' => $data === [] ? ['nodata' => true] : $data, 'label' => $label,
            'icon' => BusinessMetric::getIcon()];
    }

    /**
     * Budgets actifs des entités de la session : dépassés, menacés (seuil atteint ou projection
     * au-dessus du budget) et dans le budget.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public static function budgetStatus(array $params = []): array
    {
        if (!self::canView()) {
            return [];
        }
        $summary = BudgetMonitor::summary();
        if ($summary['total'] === 0) {
            return ['data' => ['nodata' => true], 'label' => (string) ($params['label'] ?? ''),
                'icon' => CostBudget::getIcon()];
        }
        $statuses = CostBudget::statuses();

        return [
            'data'  => [
                [
                    'number' => $summary['exceeded'],
                    'label'  => $statuses[BudgetMath::STATUS_EXCEEDED]['label'],
                    'url'    => Menu::url(Menu::TAB_BUDGETS, ['status' => BudgetMath::STATUS_EXCEEDED]),
                ],
                [
                    'number' => $summary['at_risk'],
                    'label'  => __('Threshold reached or projection above budget', 'finops'),
                    'url'    => Menu::url(Menu::TAB_BUDGETS, ['status' => 'risk']),
                ],
                [
                    'number' => max(0, $summary['total'] - $summary['exceeded'] - $summary['at_risk']),
                    'label'  => $statuses[BudgetMath::STATUS_OK]['label'],
                    'url'    => Menu::url(Menu::TAB_BUDGETS),
                ],
            ],
            'label' => (string) ($params['label'] ?? ''),
            'icon'  => CostBudget::getIcon(),
        ];
    }

    /**
     * Économies mensuelles identifiées (à étudier ou retenues) et réalisées des recommandations des
     * fournisseurs (issue #132), dans la devise principale : jamais additionnées entre devises, la
     * devise figure dans chaque libellé.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public static function providerSavings(array $params = []): array
    {
        if (!self::canView()) {
            return [];
        }
        $summary = ProviderRecommendation::summary();
        $currency = RecommendationMath::mainCurrency($summary);
        $label = (string) ($params['label'] ?? '');
        if ($currency === '') {
            return ['data' => ['nodata' => true], 'label' => $label, 'icon' => ProviderRecommendation::getIcon()];
        }

        return [
            'data'  => [
                [
                    'number' => round($summary['identified'][$currency] ?? 0.0, 2),
                    'label'  => sprintf(__('Identified per month (%s)', 'finops'), $currency),
                    'url'    => Menu::url(Menu::TAB_RECOMMENDATIONS),
                ],
                [
                    'number' => round($summary['achieved'][$currency] ?? 0.0, 2),
                    'label'  => sprintf(__('Achieved per month (%s)', 'finops'), $currency),
                    'url'    => Menu::url(Menu::TAB_RECOMMENDATIONS, ['view' => RecommendationMath::STATE_ACHIEVED]),
                ],
            ],
            'label' => $label,
            'icon'  => ProviderRecommendation::getIcon(),
        ];
    }

    /**
     * Comptes AWS, abonnements Azure, connexions Google Cloud, locataires Microsoft 365, comptes
     * OVHcloud et Sangfor, clusters OpenCost, plateformes de virtualisation des entités de la session dont
     * la dernière lecture a échoué. Le lien vers leur réglage n'est donné qu'à qui peut les modifier.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public static function sourcesInError(array $params = []): array
    {
        if (!self::canView()) {
            return [];
        }
        $count = 0;
        $tables = [
            AiTables::ACCOUNTS,
            AwsTables::ACCOUNTS,
            AzureTables::SUBSCRIPTIONS,
            GcpTables::ACCOUNTS,
            ImportSourceTables::SOURCES,
            M365Tables::TENANTS,
            OutscaleTables::ACCOUNTS,
            OvhTables::ACCOUNTS,
            SangforTables::ACCOUNTS,
            ScalewayTables::ACCOUNTS,
            OpenCostTables::CLUSTERS,
            VirtualTables::PLATFORMS,
        ];
        foreach ($tables as $table) {
            $count += countElementsInTable(
                $table,
                self::entityWhere($table) + ['last_status' => OvhAccount::STATUS_ERROR]
            );
        }

        return self::big(
            $count,
            __('Cost sources whose last reading failed', 'finops'),
            'ti ti-plug-connected-x',
            OvhAccount::canUpdate() ? ConfigPage::url(ConfigPage::TAB_SOURCES) : ''
        );
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private static function top(string $field, array $params): array
    {
        global $DB;

        if (!self::canView()) {
            return [];
        }
        $label = (string) ($params['label'] ?? '');
        $month = self::month();
        if ($month['month'] === '') {
            return ['data' => ['nodata' => true], 'label' => $label, 'icon' => 'ti ti-report-money'];
        }
        $amounts = [];
        $iterator = $DB->request([
            'SELECT'  => [$field, 'SUM' => 'cost AS total'],
            'FROM'    => CostTables::LINES,
            'WHERE'   => self::entityWhere() + [
                'usage_month' => $month['month'],
                'currency'    => $month['currency'],
            ],
            'GROUPBY' => [$field],
        ]);
        foreach ($iterator as $row) {
            $amounts[(string) $row[$field]] = (float) $row['total'];
        }
        $data = [];
        foreach (DashboardMath::top($amounts) as $row) {
            $data[] = [
                'number' => $row['amount'],
                'label'  => $row['name'] !== '' ? $row['name'] : __('Not specified', 'finops'),
                'url'    => Menu::url(Menu::TAB_OVERVIEW),
            ];
        }

        return [
            'data'  => $data === [] ? ['nodata' => true] : $data,
            'label' => sprintf('%1$s (%2$s, %3$s)', $label, Display::month($month['month']), $month['currency']),
            'icon'  => 'ti ti-report-money',
        ];
    }

    /**
     * Dernier mois importé dans les entités de la session, sa devise principale, son coût et celui
     * du mois précédent dans cette devise (null sans coût ce mois-là).
     *
     * @return array{month: string, currency: string, current: float, previous: ?float}
     */
    private static function month(): array
    {
        global $DB;

        $where = self::entityWhere();
        $last = $DB->request([
            'SELECT' => ['MAX' => 'usage_month AS last'],
            'FROM'   => CostTables::LINES,
            'WHERE'  => $where,
        ])->current();
        $month = (string) ($last['last'] ?? '');
        if ($month === '') {
            return ['month' => '', 'currency' => '', 'current' => 0.0, 'previous' => null];
        }
        $previous = DashboardMath::previousMonth($month);
        $totals = [];
        $iterator = $DB->request([
            'SELECT'  => ['usage_month', 'currency', 'SUM' => 'cost AS total'],
            'FROM'    => CostTables::LINES,
            'WHERE'   => $where + ['usage_month' => [$month, $previous]],
            'GROUPBY' => ['usage_month', 'currency'],
        ]);
        foreach ($iterator as $row) {
            $totals[(string) $row['usage_month']][(string) $row['currency']] = (float) $row['total'];
        }
        $currency = DashboardMath::mainCurrency($totals[$month] ?? []);

        return [
            'month'    => $month,
            'currency' => $currency,
            'current'  => $totals[$month][$currency] ?? 0.0,
            'previous' => $totals[$previous][$currency] ?? null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function big(float|int $number, string $label, string $icon, string $url = ''): array
    {
        return ['number' => $number, 'label' => $label, 'icon' => $icon, 'url' => $url];
    }

    /**
     * @return array<mixed>
     */
    private static function entityWhere(string $table = CostTables::LINES): array
    {
        return (new DbUtils())->getEntitiesRestrictCriteria($table, '', '', false);
    }
}
