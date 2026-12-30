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
use DbUtils;
use GlpiPlugin\Finops\Compat\Base\RecordBase;
use GlpiPlugin\Finops\Graph\LicenseReader;
use GlpiPlugin\Finops\Graph\SkuNames;
use GlpiPlugin\Finops\Install\M365Tables;

/**
 * Licences d'un produit Microsoft 365 dans un locataire (issue #172) : nombres lus dans Microsoft
 * Graph, prix saisi ou repris d'un contrat de GLPI, coût des licences payées sans être utilisées.
 *
 * Droits : lire, droit READ du plugin et entités de la session ; donner le prix, droit UPDATE du
 * plugin et entité du locataire, et lecture du contrat choisi.
 *
 * @phpstan-import-type Sku from LicenseReader
 */
class M365License extends RecordBase
{
    public const RIGHTNAME = Menu::RIGHTNAME;

    /** Champs modifiables dans GLPI ; les autres viennent de Microsoft. */
    private const PRICE_FIELDS = ['id', 'price_mode', 'unit_price', 'price_period', 'currency', 'contracts_id'];

    public static function getTypeName($nb = 0)
    {
        return _n('Microsoft 365 license', 'Microsoft 365 licenses', $nb, 'finops');
    }

    /**
     * @return string
     */
    public static function getIcon()
    {
        return 'ti ti-license';
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canPurge(): bool
    {
        return false;
    }

    public function prepareInputForUpdate($input)
    {
        return array_intersect_key($input, array_flip(self::PRICE_FIELDS));
    }

    /**
     * Enregistre les nombres lus ; le prix donné dans GLPI est gardé.
     *
     * @param array<string, Sku> $skus
     * @param array<string, int>|null $disabled Licences de comptes désactivés par produit ; null, non lu.
     * @param bool $complete Lecture sans produit illisible : les produits absents ne sont plus actifs.
     */
    public static function store(M365Tenant $tenant, array $skus, ?array $disabled, bool $complete): void
    {
        global $DB;

        $table = M365Tables::LICENSES;
        $now = $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s');
        $where = ['plugin_finops_m365tenants_id' => (int) $tenant->getID()];
        $known = [];
        foreach ($DB->request(['SELECT' => ['id', 'sku_id'], 'FROM' => $table, 'WHERE' => $where]) as $row) {
            $known[(string) $row['sku_id']] = (int) $row['id'];
        }
        foreach ($skus as $skuId => $sku) {
            $values = $sku + [
                'entities_id'       => (int) $tenant->fields['entities_id'],
                'disabled_consumed' => $disabled === null ? null : ($disabled[$skuId] ?? 0),
                'is_active'         => 1,
                'last_seen'         => $now,
                'date_mod'          => $now,
            ];
            if (isset($known[$skuId])) {
                $DB->update($table, $values, ['id' => $known[$skuId]]);
            } else {
                $DB->insert($table, $values + $where + [
                    'currency' => Config::defaultCurrency(), 'date_creation' => $now,
                ]);
            }
        }
        $gone = array_values(array_diff_key($known, $skus));
        if ($gone !== []) {
            $values = $complete ? ['is_active' => 0] : ['disabled_consumed' => null];
            $DB->update($table, $values + ['date_mod' => $now], ['id' => $gone]);
        }
    }

    /**
     * Donne le prix d'une licence, ou le contrat dont le reprendre.
     *
     * @param array<string, mixed> $input
     * @return string message d'erreur, '' si enregistré
     */
    public static function savePrice(int $id, array $input): string
    {
        $item = new self();
        if (!$item->can($id, UPDATE)) {
            return __('You are not allowed to change this license.', 'finops');
        }
        $mode = (string) ($input['price_mode'] ?? '');
        $period = (string) ($input['price_period'] ?? '');
        $currency = RecommendationMath::currency($input['currency'] ?? '');
        $contract = max(0, (int) ($input['contracts_id'] ?? 0));
        // Saisie à la française acceptée : espaces dans les milliers et virgule décimale.
        $typed = preg_replace('/\s+/u', '', str_replace(',', '.', (string) ($input['unit_price'] ?? ''))) ?? '?';
        $price = RecommendationMath::amount($typed);
        $error = match (true) {
            !in_array($mode, M365Math::MODES, true) || !in_array($period, M365Math::PERIODS, true) => __(
                'Unknown price setting.',
                'finops'
            ),
            $currency === '' => __('Give the currency as a three-letter code (EUR, USD...).', 'finops'),
            $typed !== '' && $price === '' => __('The price is a number of zero or more.', 'finops'),
            default => $item->contractError($mode, $contract),
        };
        if ($error !== '') {
            return $error;
        }
        $saved = $item->update([
            'id'           => $id,
            'price_mode'   => $mode,
            'unit_price'   => $price === '' ? null : $price,
            'price_period' => $period,
            'currency'     => $currency,
            'contracts_id' => $contract,
        ]);
        $tenant = new M365Tenant();
        if ($saved && $tenant->getFromDB((int) $item->fields['plugin_finops_m365tenants_id'])) {
            M365Savings::sync($tenant);
        }

        return $saved ? '' : __('The price could not be saved.', 'finops');
    }

    /** Refus du contrat choisi, '' s'il convient. */
    private function contractError(string $mode, int $contractId): string
    {
        if ($contractId === 0) {
            return $mode === M365Math::MODE_CONTRACT
                ? __('Choose the contract that gives the price.', 'finops')
                : '';
        }
        if ($contractId !== (int) $this->fields['contracts_id'] && !$this->mayUseContract($contractId)) {
            return __('This contract cannot be used for this license.', 'finops');
        }
        // Un contrat donne le prix d'un seul produit : son coût serait sinon compté plusieurs fois.
        $others = $mode === M365Math::MODE_CONTRACT ? countElementsInTable(M365Tables::LICENSES, [
            'contracts_id' => $contractId,
            'price_mode'   => M365Math::MODE_CONTRACT,
            'is_active'    => 1,
            'NOT'          => ['id' => (int) $this->getID()],
        ]) : 0;

        return $others === 0 ? '' : __(
            'This contract already gives the price of another product: its cost would be counted twice. Enter '
            . 'the price instead.',
            'finops'
        );
    }

    /** Contrat lisible par l'utilisateur et visible depuis l'entité de la licence. */
    private function mayUseContract(int $contractId): bool
    {
        $contract = new Contract();
        if (!$contract->can($contractId, READ)) {
            return false;
        }
        $entity = (int) $this->fields['entities_id'];
        $owner = (int) $contract->fields['entities_id'];

        return $owner === $entity || (
            !empty($contract->fields['is_recursive'])
            && in_array($owner, array_map('intval', getAncestorsOf('glpi_entities', $entity)), true)
        );
    }

    /**
     * Prix mensuel d'une licence et raison s'il manque.
     *
     * @param array<string, mixed> $row
     * @return array{monthly: ?float, error: string}
     */
    public static function price(array $row, ?string $today = null): array
    {
        global $DB;

        if ((string) $row['price_mode'] !== M365Math::MODE_CONTRACT) {
            $price = $row['unit_price'] === null ? null : (float) $row['unit_price'];

            return ['monthly' => M365Math::monthlyPrice($price, (string) $row['price_period']), 'error' => ''];
        }
        $today ??= date('Y-m-d');
        $cost = M365Math::contractMonthlyCost($DB->request([
            'SELECT' => ['begin_date', 'end_date', 'cost'],
            'FROM'   => 'glpi_contractcosts',
            'WHERE'  => ['contracts_id' => (int) $row['contracts_id']],
        ]), $today);
        $units = (int) $row['enabled'];

        return match (true) {
            $cost === null => ['monthly' => null, 'error' => __(
                'The contract has no cost line in progress today with a start date and an end date.',
                'finops'
            )],
            $units === 0   => ['monthly' => null, 'error' => __(
                'No active license to share the contract cost.',
                'finops'
            )],
            default        => ['monthly' => $cost / $units, 'error' => ''],
        };
    }

    /**
     * Produits actifs des entités de la session, les plus grandes économies d'abord. Un nombre ou un
     * montant null n'est pas vérifié.
     *
     * @return list<array<string, mixed>>
     */
    public static function listing(): array
    {
        global $DB;

        $table = M365Tables::LICENSES;
        $rows = [];
        $iterator = $DB->request([
            'SELECT'     => [$table . '.*', M365Tables::TENANTS . '.name AS tenant'],
            'FROM'       => $table,
            'INNER JOIN' => [M365Tables::TENANTS => ['ON' => [
                $table => 'plugin_finops_m365tenants_id', M365Tables::TENANTS => 'id',
            ]]],
            'WHERE'      => [$table . '.is_active' => 1]
                + (new DbUtils())->getEntitiesRestrictCriteria($table, '', '', false),
            'ORDER'      => [$table . '.id'],
        ]);
        foreach ($iterator as $row) {
            $rows[] = self::present($row);
        }
        usort(
            $rows,
            static fn (array $a, array $b): int
                => [$b['saving'] ?? -1, $a['name']] <=> [$a['saving'] ?? -1, $b['name']]
        );

        return $rows;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function present(array $row): array
    {
        $number = static fn (string $field): ?int => $row[$field] === null ? null : (int) $row[$field];
        $enabled = $number('enabled');
        $consumed = $number('consumed');
        $price = self::price($row);
        $unassigned = M365Math::unassigned((string) $row['applies_to'], $enabled, $consumed);
        $reclaimable = M365Math::reclaimable($enabled, $consumed, $number('disabled_consumed'));
        $unassignedCost = M365Math::amount($unassigned, $price['monthly']);
        $disabledCost = M365Math::amount($reclaimable, $price['monthly']);
        $contract = null;
        $item = new Contract();
        if ((int) $row['contracts_id'] > 0 && $item->getFromDB((int) $row['contracts_id'])) {
            $contract = LinkedItem::present($item);
        }

        return [
            'id'              => (int) $row['id'],
            'tenants_id'      => (int) $row['plugin_finops_m365tenants_id'],
            'entities_id'     => (int) $row['entities_id'],
            'sku_id'          => (string) $row['sku_id'],
            'name'            => SkuNames::label((string) $row['sku_id'], (string) $row['sku_part_number']),
            'part_number'     => (string) $row['sku_part_number'],
            'tenant'          => (string) ($row['tenant'] ?? ''),
            'assignable'      => (string) $row['applies_to'] === M365Math::ASSIGNABLE,
            'enabled'         => $enabled,
            'warning'         => $number('warning'),
            'suspended'       => $number('suspended'),
            'locked_out'      => $number('locked_out'),
            'consumed'        => $consumed,
            'unassigned'      => $unassigned,
            'over_assigned'   => M365Math::overAssigned($enabled, $number('warning'), $consumed),
            'disabled'        => $number('disabled_consumed'),
            'reclaimable'     => $reclaimable,
            'price_mode'      => (string) $row['price_mode'],
            'unit_price'      => $row['unit_price'] === null ? '' : (string) (float) $row['unit_price'],
            'price_period'    => (string) $row['price_period'],
            'currency'        => (string) $row['currency'],
            'contracts_id'    => (int) $row['contracts_id'],
            'contract'        => $contract,
            'monthly_price'   => $price['monthly'],
            'price_error'     => $price['error'],
            'unassigned_cost' => $unassignedCost,
            'disabled_cost'   => $disabledCost,
            'saving'          => $unassignedCost === null && $disabledCost === null
                ? null
                : (float) $unassignedCost + (float) $disabledCost,
        ];
    }

    /**
     * Chiffres clés des produits affichés.
     *
     * @param list<array<string, mixed>> $rows
     * @return array{enabled: int, consumed: int, unassigned: int, disabled: ?int, partial: bool, no_price: int,
     *     savings: array<string, float>}
     */
    public static function summary(array $rows): array
    {
        $disabled = array_column($rows, 'disabled');
        $verified = array_filter($disabled, 'is_int');
        $noPrice = array_filter($rows, static fn (array $row): bool => $row['monthly_price'] === null
            && ((int) $row['unassigned'] > 0 || (int) $row['reclaimable'] > 0));

        return [
            'enabled'    => (int) array_sum(array_column($rows, 'enabled')),
            'consumed'   => (int) array_sum(array_column($rows, 'consumed')),
            'unassigned' => (int) array_sum(array_column($rows, 'unassigned')),
            'disabled'   => $verified === [] ? null : (int) array_sum($verified),
            'partial'    => count($verified) < count($disabled),
            'no_price'   => count($noPrice),
            'savings'    => M365Math::totals($rows),
        ];
    }
}
