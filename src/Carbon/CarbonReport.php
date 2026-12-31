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

namespace GlpiPlugin\Finops\Carbon;

use Appliance;
use CommonDBTM;
use GlpiPlugin\Finops\AccountingCsv;
use GlpiPlugin\Finops\Config;
use GlpiPlugin\Finops\DependencyMath;
use GlpiPlugin\Finops\ExchangeRate;
use GlpiPlugin\Finops\Install\CarbonTables;
use GlpiPlugin\Finops\Install\CostTables;
use GlpiPlugin\Finops\ItemLoader;
use GlpiPlugin\Finops\Resource;
use GlpiPlugin\Finops\ServiceCostMath;
use Plugin;

/**
 * Vue « Carbone » (issue #21), Gestion > FinOps > Coûts : coûts et émissions des entités de la session, sur des
 * mois terminés. L'appelant a vérifié le droit de lecture du plugin. Une application n'est nommée que si la
 * session peut la lire, elle et l'élément qui porte le coût ; sinon le coût reste dans « sans application ».
 *
 * @phpstan-import-type Cost from CarbonMath
 * @phpstan-import-type Emission from CarbonMath
 * @phpstan-import-type Result from CarbonMath
 */
final class CarbonReport
{
    /** Lignes montrées dans la page ; les totaux et l'export les comptent toutes. */
    public const MAX_ROWS = 200;
    public const DEFAULT_MONTHS = 3;

    /** Documentation de chaque fournisseur sur ses chiffres. */
    private const DOCUMENTATION = [
        Providers::AWS   => 'https://docs.aws.amazon.com/sustainability/latest/userguide/methodology.html',
        Providers::AZURE =>
            'https://learn.microsoft.com/en-us/power-bi/connect-data/azure-emissions-calculation-methodology',
        Providers::GCP   => 'https://docs.cloud.google.com/carbon-footprint/docs/methodology',
    ];

    /**
     * @param array<string, mixed> $input
     * @return array{months: int, group: string, method: string}
     */
    public static function filters(array $input): array
    {
        $group = is_string($input['group'] ?? null) ? $input['group'] : '';
        $method = is_string($input['method'] ?? null) ? $input['method'] : '';

        return [
            'months' => DependencyMath::period($input['months'] ?? self::DEFAULT_MONTHS),
            'group'  => in_array($group, CarbonMath::GROUPS, true) ? $group : 'month',
            'method' => in_array($method, CarbonMath::METHODS, true) ? $method : CarbonMath::MARKET,
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function groups(): array
    {
        return [
            'month'       => __('Month', 'finops'),
            'provider'    => __('Provider', 'finops'),
            'service'     => __('Service', 'finops'),
            'region'      => __('Region', 'finops'),
            'application' => __('Application', 'finops'),
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function methods(): array
    {
        return [
            CarbonMath::MARKET   => __('Market-based', 'finops'),
            CarbonMath::LOCATION => __('Location-based', 'finops'),
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function reasons(): array
    {
        return [
            CarbonMath::R_METHOD      => __(
                'The provider does not give this method: try the other one in the filter above.',
                'finops'
            ),
            CarbonMath::R_ACCOUNT     => __(
                'The provider file of the month does not contain this account or resource.',
                'finops'
            ),
            CarbonMath::R_SHARE       => __(
                'The total of the account cannot be shared: costs in several currencies, or credits above the costs.',
                'finops'
            ),
            CarbonMath::R_OFF         => __('No provider file, and no emission factor set chosen.', 'finops'),
            CarbonMath::R_ON_PREMISES => __(
                'On-premises machines: not estimated from their cost. The Carbon plugin of GLPI covers computers.',
                'finops'
            ),
            CarbonMath::R_FACTOR      => __('No provider file, and no factor for this provider in the set.', 'finops'),
            CarbonMath::R_RATE        => __(
                'No provider file, and the exchange rate towards the currency of the factor is missing.',
                'finops'
            ),
        ];
    }

    /**
     * Données de la page.
     *
     * @param array{months: int, group: string, method: string} $filters
     * @return array<string, mixed>
     */
    public static function page(array $filters, string $today): array
    {
        $bounds = DependencyMath::bounds($today, $filters['months']);
        $where = [['usage_month' => ['>=', $bounds['from']]], ['usage_month' => ['<=', $bounds['to']]]];
        $emissions = self::emissions($where, $filters['method']);
        $costs = self::costs($where, false);
        $months = array_values(array_unique(array_column($costs, 'month')));
        $frozen = FactorSets::frozen($months);
        $current = FactorSets::current();
        $factors = [];
        foreach (array_unique([$current, ...array_values($frozen)]) as $set) {
            $factors[$set] = $set === '' ? [] : FactorSets::factors($set);
        }
        $rates = self::rates($costs, $factors);
        $base = CarbonMath::compute($costs, $emissions, 'provider', $factors, $frozen, $current, $rates);
        $result = match ($filters['group']) {
            'provider'              => $base,
            CarbonMath::APPLICATION => CarbonMath::compute(
                self::costs($where, true),
                $emissions,
                CarbonMath::APPLICATION,
                $factors,
                $frozen,
                $current,
                $rates,
                self::weights()
            ),
            default                 => CarbonMath::compute(
                $costs,
                $emissions,
                $filters['group'],
                $factors,
                $frozen,
                $current,
                $rates
            ),
        };

        return $bounds + [
            'rows'      => self::present($result['rows'], $filters['group']),
            'totals'    => $result['totals'],
            'shared'    => $result['shared'],
            'summary'   => $base['totals'],
            'shares'    => CarbonMath::shares($base['covered'], $base['totals']['uncovered']),
            'gaps'      => $result['reasons'],
            'sets'      => array_values(array_intersect_key(FactorSets::all(), array_flip($base['sets']))),
            'perimeter' => self::perimeter($where),
            'carbon_plugin' => (new Plugin())->isActivated('carbon'),
        ];
    }

    /**
     * @param list<array<string, mixed>> $where
     * @return list<Cost>
     */
    private static function costs(array $where, bool $byResource): array
    {
        global $DB;

        $columns = ['entities_id', 'usage_month', 'provider', 'account', 'service', 'region', 'currency'];
        if ($byResource) {
            $columns[] = 'resource';
        }
        $costs = [];
        $iterator = $DB->request([
            'SELECT'  => [...$columns, 'SUM' => 'cost AS total'],
            'FROM'    => CostTables::LINES,
            'WHERE'   => array_merge($where, getEntitiesRestrictCriteria(CostTables::LINES)),
            'GROUPBY' => $columns,
        ]);
        foreach ($iterator as $row) {
            $provider = Providers::name((string) $row['provider']);
            $costs[] = [
                'entity'   => (int) $row['entities_id'],
                'month'    => (string) $row['usage_month'],
                'provider' => $provider,
                'account'  => (string) $row['account'],
                'service'  => (string) $row['service'],
                'region'   => Providers::region($provider, (string) $row['region']),
                'resource' => (string) ($row['resource'] ?? ''),
                'currency' => (string) $row['currency'],
                'cost'     => (float) $row['total'],
            ];
        }

        return $costs;
    }

    /**
     * @param list<array<string, mixed>> $where
     * @return list<Emission>
     */
    private static function emissions(array $where, string $method): array
    {
        global $DB;

        $emissions = [];
        $iterator = $DB->request([
            'FROM'  => CarbonTables::EMISSIONS,
            'WHERE' => array_merge($where, getEntitiesRestrictCriteria(CarbonTables::EMISSIONS)),
        ]);
        foreach ($iterator as $row) {
            $kilos = $row['kg_' . $method];
            $emissions[] = [
                'entity'   => (int) $row['entities_id'],
                'month'    => (string) $row['usage_month'],
                'provider' => (string) $row['provider'],
                'account'  => (string) $row['account'],
                'service'  => (string) $row['service'],
                'region'   => (string) $row['region'],
                'resource' => (string) $row['resource'],
                'kg'       => $kilos === null ? null : (float) $kilos,
            ];
        }

        return $emissions;
    }

    /**
     * Taux de chaque mois vers la devise de référence, par la conversion commune (issue #25).
     *
     * @param list<Cost> $costs
     * @param array<string, list<array{currency: string, ...}>> $factors
     * @return array<string, array<string, float>>
     */
    private static function rates(array $costs, array $factors): array
    {
        $units = [];
        $currencies = array_unique(array_merge(...array_map(
            static fn (array $set): array => array_column($set, 'currency'),
            array_values($factors)
        )));
        foreach ($costs as $line) {
            foreach ([$line['currency'], ...$currencies] as $currency) {
                $units[$currency][$line['month']] = 1.0;
            }
        }
        $rates = [];
        foreach (ExchangeRate::convertAll([$units], true)[0]['rows'] ?? [] as $row) {
            foreach ($row['amounts'] as $amount) {
                if ($amount['rate'] !== null) {
                    $rates[$row['month']][$amount['currency']] = $amount['rate'];
                }
            }
        }

        return $rates;
    }

    /**
     * Applications de chaque ressource facturée : celle à laquelle elle est rattachée, ou à parts égales celles
     * de son ordinateur ou de son équipement réseau (même règle que le coût des applications, issue #16).
     *
     * @return array<string, array<int, float>>
     */
    private static function weights(): array
    {
        global $DB;

        $links = [];
        $items = [];
        $iterator = $DB->request([
            'SELECT' => ['entities_id', 'provider', 'resource', 'itemtype', 'items_id'],
            'FROM'   => CostTables::RESOURCES,
            'WHERE'  => array_merge(
                ['itemtype' => Resource::ASSET_TYPES, ['items_id' => ['>', 0]]],
                getEntitiesRestrictCriteria(CostTables::RESOURCES)
            ),
        ]);
        foreach ($iterator as $row) {
            $item = $row['itemtype'] . ':' . $row['items_id'];
            $provider = Providers::name((string) $row['provider']);
            $links[$row['entities_id'] . '|' . $provider . '|' . $row['resource']] = $item;
            $items[(string) $row['itemtype']][] = (int) $row['items_id'];
        }
        $applications = [];
        foreach ($items as $itemtype => $ids) {
            $readable = array_keys(ItemLoader::readable($itemtype, $ids));
            foreach ($itemtype === Appliance::class ? $readable : [] as $id) {
                $applications[$itemtype . ':' . $id] = [$id];
            }
            if ($itemtype !== Appliance::class && $readable !== []) {
                $iterator = $DB->request([
                    'SELECT' => ['appliances_id', 'items_id'],
                    'FROM'   => 'glpi_appliances_items',
                    'WHERE'  => ['itemtype' => $itemtype, 'items_id' => $readable],
                ]);
                foreach ($iterator as $row) {
                    $applications[$itemtype . ':' . $row['items_id']][] = (int) $row['appliances_id'];
                }
            }
        }
        $ids = $applications === [] ? [] : array_merge(...array_values($applications));
        $existing = array_flip(ItemLoader::existing(Appliance::class, $ids));
        $applications = array_filter(array_map(
            static fn (array $ids): array => array_values(array_filter(
                $ids,
                static fn (int $id): bool => isset($existing[$id])
            )),
            $applications
        ));
        $readable = ItemLoader::readable(Appliance::class, array_keys($existing));
        $weights = [];
        foreach (ServiceCostMath::equal($applications) as $item => $shares) {
            foreach ($shares as $id => $share) {
                $id = isset($readable[$id]) ? $id : 0;
                $weights[$item][$id] = ($weights[$item][$id] ?? 0.0) + $share;
            }
        }

        return array_filter(array_map(static fn (string $item): ?array => $weights[$item] ?? null, $links));
    }

    /**
     * Lignes nommées et triées : mois récents d'abord, sinon les plus coûteuses.
     *
     * @param list<array{key: string, costs: array<string, float>, ...}> $rows
     * @return list<array<string, mixed>>
     */
    private static function present(array $rows, string $group): array
    {
        $appliances = $group === CarbonMath::APPLICATION
            ? ItemLoader::readable(Appliance::class, array_map(static fn (array $r): int => (int) $r['key'], $rows))
            : [];
        foreach ($rows as &$row) {
            $parts = explode('|', $row['key'], 2);
            $appliance = $appliances[(int) $row['key']] ?? null;
            $row['label'] = match (true) {
                $appliance instanceof CommonDBTM => (string) $appliance->fields['name'],
                $group === CarbonMath::APPLICATION => '',
                default => $parts[1] ?? $parts[0],
            };
            $row['provider'] = isset($parts[1]) ? $parts[0] : '';
            $row['url'] = $appliance instanceof CommonDBTM ? $appliance->getLinkURL() : '';
        }
        unset($row);
        usort($rows, static fn (array $a, array $b): int => $group === 'month'
            ? strcmp($b['key'], $a['key'])
            : [array_sum($b['costs']), $a['key']] <=> [array_sum($a['costs']), $b['key']]);

        return $rows;
    }

    /**
     * Ce que disent les fichiers importés de chaque fournisseur : méthodes données, version, mois.
     *
     * @param list<array<string, mixed>> $where
     * @return list<array<string, mixed>>
     */
    private static function perimeter(array $where): array
    {
        global $DB;

        $providers = [];
        $iterator = $DB->request([
            'SELECT'  => [
                'provider', 'usage_month', 'model_version',
                'COUNT' => ['kg_market AS market', 'kg_location AS location'],
            ],
            'FROM'    => CarbonTables::EMISSIONS,
            'WHERE'   => array_merge($where, getEntitiesRestrictCriteria(CarbonTables::EMISSIONS)),
            'GROUPBY' => ['provider', 'usage_month', 'model_version'],
            'ORDER'   => ['provider ASC', 'usage_month ASC'],
        ]);
        foreach ($iterator as $row) {
            $provider = (string) $row['provider'];
            $entry = $providers[$provider] ?? [
                'provider' => $provider, 'market' => false, 'location' => false, 'months' => [], 'versions' => [],
                'url'      => self::DOCUMENTATION[$provider] ?? '',
            ];
            $entry['market'] = $entry['market'] || (int) $row['market'] > 0;
            $entry['location'] = $entry['location'] || (int) $row['location'] > 0;
            $entry['months'][(string) $row['usage_month']] = (string) $row['usage_month'];
            if ((string) $row['model_version'] !== '') {
                $entry['versions'][(string) $row['model_version']] = (string) $row['model_version'];
            }
            $providers[$provider] = $entry;
        }

        return array_values($providers);
    }

    /**
     * Même tableau que la page, en CSV : fournisseur et estimation dans deux colonnes, chacune avec sa source,
     * coût sans donnée à part.
     *
     * @param array<string, mixed> $page Résultat de page().
     * @param array{months: int, group: string, method: string} $filters
     */
    public static function csv(array $page, array $filters): string
    {
        $settings = Config::csvSettings();
        $kilos = static fn (?float $value): string => $value === null
            ? ''
            : number_format($value, 3, AccountingCsv::DECIMALS[$settings['decimal']], '');
        $sets = implode(' ; ', array_map(
            static fn (array $set): string => $set['name'] . ' ' . $set['version'],
            $page['sets']
        ));
        if ($page['shared']) {
            $sets = implode(' ; ', array_filter([$sets, __('Total of the provider shared by cost', 'finops')]));
        }
        $currencies = array_keys($page['totals']['costs']);
        $byProvider = in_array($filters['group'], ['service', 'region'], true);
        $lines = [];
        foreach ($page['rows'] as $row) {
            $line = [
                $row['label'] !== '' ? $row['label'] : ($filters['group'] === CarbonMath::APPLICATION
                    ? __('Without a visible application', 'finops')
                    : __('Not specified', 'finops')),
            ];
            if ($byProvider) {
                array_unshift($line, $row['provider']);
            }
            foreach ($currencies as $currency) {
                $line[] = (float) ($row['costs'][$currency] ?? 0.0);
                $line[] = (float) ($row['uncovered'][$currency] ?? 0.0);
            }
            $lines[] = [
                ...$line,
                $kilos($row['provider_kg']), $row['provider_kg'] === null ? '' : self::methods()[$filters['method']],
                $kilos($row['estimate_kg']), $row['estimate_kg'] === null ? '' : $sets,
            ];
        }
        $header = $byProvider ? [__('Provider', 'finops')] : [];
        $header[] = self::groups()[$filters['group']];
        foreach ($currencies as $currency) {
            $header[] = sprintf(__('Cost (%s)', 'finops'), $currency);
            $header[] = sprintf(__('Cost without carbon data (%s)', 'finops'), $currency);
        }

        return AccountingCsv::build([
            ...$header,
            __('Provider figure (kg CO2e)', 'finops'), __('Method of the provider figure', 'finops'),
            __('Estimate, not measured (kg CO2e)', 'finops'), __('Source of the estimate', 'finops'),
        ], $lines, $settings);
    }
}
