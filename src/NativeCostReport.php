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

use Contract;
use GlpiPlugin\Finops\Graph\SkuNames;
use GlpiPlugin\Finops\Install\M365Tables;
use SoftwareLicense;

/**
 * Liste des contrats et des licences de GLPI (issue #15) : montant du mois, règle de répartition,
 * échéance, contrôles de cohérence et décision. La page et son export CSV ont les mêmes lignes.
 *
 * @phpstan-import-type Item from NativeCost
 */
final class NativeCostReport
{
    public const DEFAULT_DAYS = 60;
    public const MAX_DAYS = 730;
    public const MAX_ROWS = 500;

    /** Périodes montrées par objet dans la page, les plus récentes d'abord. */
    private const MAX_PARTS = 3;

    /**
     * @return array<string, string>
     */
    public static function views(): array
    {
        return [
            'all'       => __('All', 'finops'),
            'undecided' => __('To decide', 'finops'),
            'counted'   => __('Counted in the totals', 'finops'),
            'due'       => __('Due soon', 'finops'),
            'expired'   => __('Expired', 'finops'),
            'check'     => __('To check', 'finops'),
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function decisions(): array
    {
        return [
            NativeCost::UNDECIDED => __('To decide', 'finops'),
            NativeCost::COUNTED   => __('Count it', 'finops'),
            NativeCost::IMPORTED  => __('Already in the imported costs', 'finops'),
            NativeCost::M365      => __('Already on the Microsoft 365 licenses page', 'finops'),
            NativeCost::IGNORED   => __('Leave it out of the totals', 'finops'),
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function rules(): array
    {
        return [
            NativeCostMath::RULE_DATES        => __('dates entered in GLPI', 'finops'),
            NativeCostMath::RULE_PERIOD       => __('period of the contract', 'finops'),
            NativeCostMath::RULE_AMORTIZATION => __('amortization duration', 'finops'),
            NativeCostMath::RULE_ONCE         => __('no duration, counted at once', 'finops'),
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @return array{view: string, days: int}
     */
    public static function filters(array $input): array
    {
        $view = is_string($input['view'] ?? null) ? $input['view'] : '';
        $days = is_numeric($input['days'] ?? null) ? (int) $input['days'] : self::DEFAULT_DAYS;

        return [
            'view' => isset(self::views()[$view]) ? $view : 'all',
            'days' => max(1, min(self::MAX_DAYS, $days)),
        ];
    }

    /**
     * @param list<Item> $items
     * @param array{view: string, days: int} $filters
     * @return list<array<string, mixed>>
     */
    public static function rows(array $items, array $filters, string $today): array
    {
        $entityIds = array_values(array_unique(array_column($items, 'entities_id')));
        $entities = SupportNames::tree('glpi_entities', $entityIds);
        $users = SupportNames::users(array_values(array_filter(array_unique(array_column($items, 'decided_by')))));
        $products = self::m365Products();
        $rows = [];
        foreach ($items as $item) {
            $row = $item + [
                'key'         => $item['itemtype'] . ':' . $item['id'],
                'is_contract' => $item['itemtype'] === Contract::class,
                'entity'      => $entities[$item['entities_id']] ?? '',
                'user'        => $users[$item['decided_by']] ?? '',
                'month'       => NativeCostMonths::share($item, substr($today, 0, 7)),
                'state'       => NativeCostMath::state($item['end'], $today, $filters['days']),
                'counted'     => NativeCost::isCounted($item),
                'shown'       => array_slice($item['parts'], 0, self::MAX_PARTS),
                'checks'      => self::checks($item, $products, $today),
            ];
            $keep = match ($filters['view']) {
                'undecided' => $item['decision'] === NativeCost::UNDECIDED && !$item['covered'],
                'counted'   => $row['counted'],
                'check'     => $row['checks'] !== [],
                'all'       => true,
                default     => $row['state'] === $filters['view'],
            };
            if ($keep) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /**
     * Points à vérifier. Le lien entre contrat et licence n'est contrôlé que si la session lit les deux.
     *
     * @param Item $item
     * @param list<string> $products Produits de la page Microsoft 365, en minuscules.
     * @return list<string>
     */
    private static function checks(array $item, array $products, string $today): array
    {
        $contract = $item['itemtype'] === Contract::class;
        $active = $item['end'] === '' || $item['end'] >= $today;
        $current = array_filter(
            $item['parts'],
            static fn (array $part): bool => $part['to'] >= $today || $part['rule'] === NativeCostMath::RULE_ONCE
        );
        $name = mb_strtolower($item['name']);
        $m365 = array_filter($products, static fn (string $product): bool => str_contains($name, $product));
        $checks = [
            [$item['undated'] != 0.0, __('Amount without a date: not counted', 'finops')],
            [$contract && $active && $current === [], __('Active contract without a current cost line', 'finops')],
            [
                $contract && $active && !$item['linked'] && SoftwareLicense::canView(),
                __('Active contract without a linked license', 'finops'),
            ],
            [
                !$contract && $item['end'] >= $today && !$item['linked'] && Contract::canView(),
                __('Subscription without an active contract', 'finops'),
            ],
            [!$contract && $m365 !== [], __('Also on the Microsoft 365 licenses page', 'finops')],
        ];

        return array_column(array_filter($checks, static fn (array $check): bool => $check[0]), 1);
    }

    /**
     * @return list<string>
     */
    private static function m365Products(): array
    {
        global $DB;

        $names = [];
        $iterator = $DB->request([
            'SELECT' => ['sku_id', 'sku_part_number'],
            'FROM'   => M365Tables::LICENSES,
            'WHERE'  => ['is_active' => 1] + getEntitiesRestrictCriteria(M365Tables::LICENSES),
        ]);
        foreach ($iterator as $row) {
            $label = SkuNames::label((string) $row['sku_id'], (string) $row['sku_part_number']);
            $names[] = mb_strtolower(trim($label));
        }

        return array_values(array_filter(array_unique($names)));
    }

    /**
     * @param list<array<string, mixed>> $rows
     */
    public static function csv(array $rows, string $month): string
    {
        $currency = Config::nativeCurrency();
        $lines = [];
        foreach ($rows as $row) {
            $periods = array_map(static fn (array $part): string => sprintf(
                '%s %s > %s (%s)',
                number_format($part['cost'], 2, '.', ''),
                $part['from'],
                $part['to'],
                self::rules()[$part['rule']]
            ), $row['parts']);
            $lines[] = [
                $row['is_contract'] ? Contract::getTypeName(1) : SoftwareLicense::getTypeName(1),
                $row['id'], $row['name'], $row['entity'], $row['end'], $month, $row['month'], $currency,
                implode(' ; ', $periods),
                $row['covered']
                    ? __('Covered by its contract', 'finops')
                    : self::decisions()[$row['decision']] ?? $row['decision'],
                $row['counted'] ? __('Yes') : __('No'),
                implode(' ; ', $row['checks']),
            ];
        }

        return AccountingCsv::build([
            _n('Type', 'Types', 1), __('ID'), __('Name'), __('Entity'), __('End or renewal', 'finops'),
            __('Month', 'finops'), __('Cost of the month', 'finops'), __('Currency', 'finops'),
            __('Amounts and periods', 'finops'), __('Decision', 'finops'),
            __('Counted in the totals', 'finops'), __('To check', 'finops'),
        ], $lines, Config::csvSettings());
    }
}
