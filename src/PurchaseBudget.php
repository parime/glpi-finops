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

use Budget;
use CommonDBTM;
use DbUtils;
use GlpiPlugin\Finops\Install\BudgetTables;
use GlpiPlugin\Finops\Install\CostTables;
use GlpiPlugin\Finops\Install\PurchaseTables;

/**
 * Poids des commandes sur les budgets (issue #140) : engagé (commandé et pas encore facturé) et réalisé (factures).
 *
 * Aucun montant n'est compté deux fois :
 * - une facture retire son montant de l'engagé de sa commande ;
 * - une commande dont le coût arrive aussi par les imports (is_imported) n'est comptée nulle part ;
 * - la valeur d'un matériel dans GLPI (informations financières) n'est pas ajoutée à celle de sa commande ;
 * - une ligne de coût suivie par deux budgets FinOps d'un même budget de GLPI ne compte qu'une fois.
 *
 * Un montant dans une autre devise est converti avec les taux mensuels de FinOps (issue #25) si le budget est dans
 * la devise de référence ; sinon il est signalé dans « uncounted », jamais additionné.
 *
 * @phpstan-import-type Summary from PurchaseReport
 * @phpstan-type Uncounted list<array{currency: string, amount: float}>
 * @phpstan-type Weight array{committed: float, invoiced: float, uncounted: Uncounted}
 * @phpstan-type Figures array{initial: float, currency: string, committed: float, invoiced: float, imported: float,
 *     native: float, spent: float, available: float, uncounted: Uncounted, period: string}
 */
final class PurchaseBudget
{
    /** Clés des budgets dans les listes de choix et les filtres. */
    public const KEY_CORE = 'core_';
    public const KEY_FINOPS = 'finops_';

    private const NOTHING = ['committed' => 0.0, 'invoiced' => 0.0, 'uncounted' => []];

    /** Coûts de GLPI rattachés à un budget en dehors des informations financières. */
    private const COST_TABLES = [
        'Contract' => 'glpi_contractcosts',
        'Ticket'   => 'glpi_ticketcosts',
        'Problem'  => 'glpi_problemcosts',
        'Change'   => 'glpi_changecosts',
        'Project'  => 'glpi_projectcosts',
    ];

    /**
     * Commandes imputées à un budget FinOps, pour une période : factures datées de la période, et reste à
     * facturer des commandes passées jusqu'à sa fin (une commande ancienne non facturée le sera au plus tôt
     * maintenant).
     *
     * @param array<string, mixed> $budget Ligne de la table des budgets.
     * @return Weight
     */
    public static function forPeriod(array $budget, string $start, string $end): array
    {
        $id = (int) ($budget['id'] ?? 0);

        return $id > 0 && PurchaseOrder::enabled()
            ? self::weigh(['plugin_finops_costbudgets_id' => $id], (string) $budget['currency'], $start, $end)
            : self::NOTHING;
    }

    /**
     * Budget de GLPI : montant initial, engagé, réalisé (factures, coûts importés des budgets FinOps rattachés,
     * coûts déjà saisis dans GLPI) et disponible, sur toute la durée du budget. L'appelant a vérifié le droit de
     * lire le budget.
     *
     * @return Figures
     */
    public static function forCoreBudget(Budget $budget): array
    {
        global $DB;

        $id = (int) $budget->getID();
        $currency = Config::nativeCurrency();
        $attached = iterator_to_array(
            $DB->request(['FROM' => BudgetTables::BUDGETS, 'WHERE' => ['budgets_id' => $id]]),
            false
        );
        $target = ['OR' => [
            'budgets_id'                   => $id,
            'plugin_finops_costbudgets_id' => array_map('intval', array_column($attached, 'id')) ?: [-1],
        ]];
        $weight = self::weigh($target, $currency, null, null);
        $begin = (string) ($budget->fields['begin_date'] ?? '') ?: '1970-01-01';
        $end = (string) ($budget->fields['end_date'] ?? '') ?: '9999-12-31';
        $imported = self::converted(self::importedLines($attached, $begin, $end), $currency);

        return self::figures((float) $budget->fields['value'], $currency, [
            'committed' => $weight['committed'],
            'invoiced'  => $weight['invoiced'],
            'imported'  => $imported['total'],
            'native'    => self::native($id, $target),
            'uncounted' => self::merge($weight['uncounted'], $imported['uncounted']),
            'period'    => '',
        ]);
    }

    /**
     * Mêmes chiffres pour un budget FinOps, sur sa période en cours.
     *
     * @return Figures
     */
    public static function forCostBudget(CostBudget $budget, ?string $today = null): array
    {
        $values = BudgetMonitor::evaluate($budget->fields, $today);

        return self::figures((float) $budget->fields['amount'], (string) $budget->fields['currency'], [
            'committed' => $values['committed'],
            'invoiced'  => $values['invoiced'],
            'imported'  => $values['imported'],
            'native'    => 0.0,
            'uncounted' => $values['uncounted'],
            'period'    => $values['period_key'],
        ]);
    }

    /**
     * @param array{committed: float, invoiced: float, imported: float, native: float, uncounted: Uncounted,
     *     period: string} $parts
     * @return Figures
     */
    private static function figures(float $initial, string $currency, array $parts): array
    {
        $spent = round($parts['invoiced'] + $parts['imported'] + $parts['native'], 2);

        return $parts + [
            'initial'   => $initial,
            'currency'  => $currency,
            'spent'     => $spent,
            'available' => round($initial - $spent - $parts['committed'], 2),
        ];
    }

    /**
     * Budget d'une commande, présenté avec ses chiffres ; les chiffres seulement si le budget est lisible.
     *
     * @param array<string, mixed> $order
     * @return array{key: string, name: string, url: string, figures: Figures|null}|null Null sans budget.
     */
    public static function ofOrder(array $order): ?array
    {
        $core = (int) $order['budgets_id'];
        $finops = (int) $order['plugin_finops_costbudgets_id'];
        if ($core <= 0 && $finops <= 0) {
            return null;
        }
        $budget = $core > 0 ? new Budget() : new CostBudget();
        $id = $core > 0 ? $core : $finops;
        $key = ($core > 0 ? self::KEY_CORE : self::KEY_FINOPS) . $id;
        if (!$budget->getFromDB($id)) {
            return null;
        }
        $figures = null;
        if ($budget->can($id, READ)) {
            $figures = $budget instanceof Budget ? self::forCoreBudget($budget) : self::forCostBudget($budget);
        }
        $url = $budget instanceof CostBudget ? Menu::url(Menu::TAB_BUDGETS, ['id' => $id]) : null;
        $link = LinkedItem::present($budget);

        return [
            'key'     => $key,
            'name'    => $link['name'],
            'url'     => $figures === null ? '' : ($url ?? $link['url']),
            'figures' => $figures,
        ];
    }

    /**
     * Un élément d'une entité vaut-il pour une autre : la même, ou une fille s'il est récursif ?
     *
     * @param array<string, mixed> $fields
     */
    public static function covers(array $fields, int $entity): bool
    {
        $own = (int) ($fields['entities_id'] ?? 0);

        return $own === $entity || (!empty($fields['is_recursive'])
            && in_array($own, array_map('intval', getAncestorsOf('glpi_entities', $entity)), true));
    }

    /**
     * Budgets proposés pour une commande d'une entité, en deux groupes ; ceux que la personne peut lire.
     *
     * @return array<string, string|array<string, string>>
     */
    public static function choices(int $entity): array
    {
        $choices = ['' => __('No budget', 'finops')];
        $groups = [
            [new Budget(), self::KEY_CORE, __('GLPI budgets', 'finops')],
            [new CostBudget(), self::KEY_FINOPS, __('FinOps budgets', 'finops')],
        ];
        foreach ($groups as [$budget, $prefix, $label]) {
            foreach (self::readable($budget) as $row) {
                if (self::covers($row, $entity)) {
                    $suffix = $budget instanceof CostBudget
                        ? ' (' . (CostBudget::periods()[(string) $row['period']] ?? '') . ')' : '';
                    $choices[$label][$prefix . $row['id']] = $row['name'] . $suffix;
                }
            }
        }

        return $choices;
    }

    /**
     * @return iterable<array<string, mixed>>
     */
    private static function readable(Budget|CostBudget $budget): iterable
    {
        global $DB;

        if (!$budget::canView()) {
            return [];
        }
        $table = $budget::getTable();
        $where = (new DbUtils())->getEntitiesRestrictCriteria($table, '', '', true);
        if ($budget instanceof Budget) {
            $where += ['is_deleted' => 0, 'is_template' => 0];
        }

        return $DB->request(['FROM' => $table, 'WHERE' => $where, 'ORDER' => ['name', 'id']]);
    }

    /**
     * Commandes et leurs montants ; aucune tant que les commandes sont désactivées, même s'il en reste en base.
     *
     * @param array<mixed> $where
     * @return list<Summary>
     */
    private static function orders(array $where): array
    {
        return PurchaseOrder::enabled() ? PurchaseReport::summaries($where) : [];
    }

    /**
     * Engagé et réalisé des commandes d'un budget, dans sa devise.
     *
     * @param array<mixed> $where
     * @return Weight
     */
    private static function weigh(array $where, string $currency, ?string $start, ?string $end): array
    {
        $committed = [];
        $invoiced = [];
        foreach (self::orders($where + ['is_imported' => 0]) as $order) {
            $own = $order['currency'];
            if ($order['committed'] > 0 && ($end === null || $order['order_date'] <= $end)) {
                $month = substr($order['order_date'], 0, 7);
                $committed[$own][$month] = ($committed[$own][$month] ?? 0.0) + $order['committed'];
            }
            foreach ($order['invoices'] as $invoice) {
                if (($start === null || $invoice['date'] >= $start) && ($end === null || $invoice['date'] <= $end)) {
                    $month = substr($invoice['date'], 0, 7);
                    $invoiced[$own][$month] = ($invoiced[$own][$month] ?? 0.0) + $invoice['amount'];
                }
            }
        }
        $committed = self::converted($committed, $currency);
        $invoiced = self::converted($invoiced, $currency);

        return [
            'committed' => $committed['total'],
            'invoiced'  => $invoiced['total'],
            'uncounted' => self::merge($committed['uncounted'], $invoiced['uncounted']),
        ];
    }

    /**
     * Total dans la devise d'un budget, et montants qui n'ont pas pu y entrer.
     *
     * @param array<string, array<string, float>> $amounts Devise => mois => montant.
     * @return array{total: float, uncounted: Uncounted}
     */
    public static function converted(array $amounts, string $currency): array
    {
        $total = array_sum($amounts[$currency] ?? []);
        unset($amounts[$currency]);
        $converted = $amounts !== [] && ExchangeRate::reference() === $currency
            ? ExchangeRate::convert($amounts) : null;
        $uncounted = [];
        if ($converted !== null) {
            $total += (float) $converted['total'];
            foreach ($converted['missing'] as $missing) {
                $uncounted[] = ['currency' => $missing['currency'], 'amount' => round($missing['amount'], 2)];
            }
        } else {
            foreach ($amounts as $other => $months) {
                $uncounted[] = ['currency' => (string) $other, 'amount' => round(array_sum($months), 2)];
            }
        }

        return ['total' => round($total, 2), 'uncounted' => $uncounted];
    }

    /**
     * @param Uncounted $first
     * @param Uncounted $second
     * @return Uncounted
     */
    private static function merge(array $first, array $second): array
    {
        $totals = [];
        foreach ([...$first, ...$second] as $row) {
            $totals[$row['currency']] = ($totals[$row['currency']] ?? 0.0) + $row['amount'];
        }
        ksort($totals);

        return array_map(
            static fn (string $currency, float $amount): array => ['currency' => $currency, 'amount' => $amount],
            array_map('strval', array_keys($totals)),
            array_values($totals)
        );
    }

    /**
     * Coûts importés suivis par au moins un des budgets FinOps, chaque ligne comptée une seule fois.
     *
     * @param list<array<string, mixed>> $budgets
     * @return array<string, array<string, float>> Devise => mois => montant.
     */
    private static function importedLines(array $budgets, string $begin, string $end): array
    {
        global $DB;

        if ($budgets === []) {
            return [];
        }
        $criteria = array_map(BudgetMonitor::lineCriteria(...), $budgets);
        $tags = array_map(BudgetMonitor::scopeTag(...), $budgets);
        $names = array_values(array_map(static fn (array $tag): string => $tag[0], array_filter($tags)));
        $virtual = VirtualTagResolver::forPeriod($names, substr($begin, 0, 7), substr($end, 0, 7));
        $columns = ['entities_id', 'currency', 'provider', 'account', 'usage_month'];
        if ($names !== []) {
            $columns = array_values(array_unique($virtual->columns([...$columns, 'tags'])));
        }
        $lines = $DB->request([
            'SELECT'  => [...$columns, 'SUM' => 'cost AS total'],
            'FROM'    => CostTables::LINES,
            'WHERE'   => [
                ['OR' => array_map(static fn (array $where): array => ['AND' => $where], $criteria)],
                ['usage_date' => ['>=', $begin]],
                ['usage_date' => ['<=', $end]],
            ],
            'GROUPBY' => $columns,
        ]);
        $amounts = [];
        foreach ($names === [] ? $lines : $virtual->apply($lines) as $line) {
            foreach ($criteria as $index => $where) {
                $tag = $tags[$index];
                if (self::matches($line, $where) && ($tag === null || BudgetMonitor::hasTag($line, $tag))) {
                    $currency = (string) $line['currency'];
                    $month = (string) $line['usage_month'];
                    $amounts[$currency][$month] = ($amounts[$currency][$month] ?? 0.0) + (float) $line['total'];
                    break;
                }
            }
        }

        return $amounts;
    }

    /**
     * @param array<string, mixed> $line
     * @param array<string, mixed> $where
     */
    private static function matches(array $line, array $where): bool
    {
        foreach ($where as $column => $expected) {
            $value = $line[$column];
            // Comparaison de la base sans la casse, comme dans la requête.
            $same = is_array($expected)
                ? in_array((int) $value, $expected, true)
                : mb_strtolower((string) $value) === mb_strtolower((string) $expected);
            if (!$same) {
                return false;
            }
        }

        return true;
    }

    /**
     * Coûts rattachés au budget dans GLPI même (onglet Éléments du budget) : valeur des matériels, coûts des
     * contrats, tickets, problèmes, changements et projets. Sans les matériels d'une commande déjà comptée,
     * reconnus par le lien créé à la réception ou par le numéro de commande saisi dans GLPI.
     *
     * @param array<mixed> $target Critères des commandes de ce budget.
     */
    private static function native(int $budgetId, array $target): float
    {
        global $DB;

        $values = [];
        $infocoms = $DB->request([
            'SELECT' => ['itemtype', 'items_id', 'value', 'order_number', 'suppliers_id'],
            'FROM'   => 'glpi_infocoms',
            'WHERE'  => [
                'budgets_id' => $budgetId,
                ['value' => ['<>', 0]],
                // Écartés par GLPI aussi : leurs exemplaires ont leur propre valeur.
                ['NOT' => ['itemtype' => ['ConsumableItem', 'CartridgeItem', 'Software']]],
            ],
        ]);
        $numbers = self::countedNumbers($target);
        foreach ($infocoms as $row) {
            $suppliers = $numbers[mb_strtolower(trim((string) $row['order_number']))] ?? [];
            $supplier = (int) $row['suppliers_id'];
            $known = $suppliers !== []
                && ($supplier === 0 || in_array(0, $suppliers, true) || in_array($supplier, $suppliers, true));
            if (!$known) {
                $values[(string) $row['itemtype']][(int) $row['items_id']] = (float) $row['value'];
            }
        }
        foreach (self::countedItems($values) as $row) {
            unset($values[$row['itemtype']][(int) $row['items_id']]);
        }
        foreach (self::COST_TABLES as $itemtype => $table) {
            $key = getForeignKeyFieldForItemType($itemtype);
            foreach ($DB->request(['FROM' => $table, 'WHERE' => ['budgets_id' => $budgetId]]) as $row) {
                $cost = array_key_exists('cost_time', $row)
                    ? (int) $row['actiontime'] * (float) $row['cost_time'] / HOUR_TIMESTAMP
                        + (float) $row['cost_fixed'] + (float) $row['cost_material']
                    : (float) $row['cost'];
                $values[$itemtype][(int) $row[$key]] = ($values[$itemtype][(int) $row[$key]] ?? 0.0) + $cost;
            }
        }
        $total = 0.0;
        foreach ($values as $itemtype => $costs) {
            $total += array_sum(array_intersect_key($costs, self::existing($itemtype, array_keys($costs))));
        }

        return round($total, 2);
    }

    /**
     * Numéros des commandes comptées sur un budget, avec leurs fournisseurs.
     *
     * @param array<mixed> $target
     * @return array<string, list<int>>
     */
    private static function countedNumbers(array $target): array
    {
        $numbers = [];
        foreach (self::orders($target + ['NOT' => ['number' => '']]) as $order) {
            if (self::carries($order)) {
                $numbers[mb_strtolower($order['number'])][] = $order['suppliers_id'];
            }
        }

        return $numbers;
    }

    /**
     * Matériels créés à la réception d'une commande comptée.
     *
     * @param array<string, array<int, float>> $values Par type et par identifiant.
     * @return list<array<string, mixed>>
     */
    private static function countedItems(array $values): array
    {
        global $DB;

        $where = [];
        foreach ($values as $itemtype => $items) {
            $where[] = ['AND' => ['itemtype' => $itemtype, 'items_id' => array_keys($items) ?: [-1]]];
        }
        $links = $where === [] ? [] : iterator_to_array(
            $DB->request(['FROM' => PurchaseTables::ITEMS, 'WHERE' => ['OR' => $where]]),
            false
        );
        $orders = array_map('intval', array_column($links, 'plugin_finops_purchaseorders_id'));
        $counted = [];
        foreach ($orders === [] ? [] : self::orders(['id' => array_unique($orders)]) as $order) {
            $counted[$order['id']] = self::carries($order);
        }

        return array_values(array_filter(
            $links,
            static fn (array $link): bool => $counted[(int) $link['plugin_finops_purchaseorders_id']] ?? false
        ));
    }

    /**
     * La commande porte-t-elle elle-même le coût de ce qu'elle a fait livrer ? Oui tant qu'elle est ouverte ou
     * facturée ; une commande soldée sans facture laisse la place à la valeur saisie dans GLPI.
     *
     * @param Summary $order
     */
    private static function carries(array $order): bool
    {
        return $order['is_imported'] || $order['invoices'] !== []
            || in_array($order['state'], PurchaseMath::OPEN, true);
    }

    /**
     * Éléments présents, corbeille comprise et gabarits exclus, comme dans l'onglet du budget de GLPI.
     *
     * @param list<int> $ids
     * @return array<int, true>
     */
    private static function existing(string $itemtype, array $ids): array
    {
        global $DB;

        $item = $ids === [] ? false : getItemForItemtype($itemtype);
        if (!$item instanceof CommonDBTM) {
            return [];
        }
        $where = ['id' => $ids] + ($item->maybeTemplate() ? ['is_template' => 0] : []);
        $rows = $DB->request(['SELECT' => 'id', 'FROM' => $item::getTable(), 'WHERE' => $where]);

        return array_fill_keys(array_map('intval', array_column(iterator_to_array($rows, false), 'id')), true);
    }

    /**
     * Budgets qui portent au moins une commande visible, avec leurs chiffres.
     *
     * @param list<Summary> $orders
     * @return list<array{key: string, name: string, url: string, figures: Figures|null}>
     */
    public static function overview(array $orders, int $limit = 20): array
    {
        $budgets = [];
        foreach ($orders as $order) {
            $key = $order['budgets_id'] . '|' . $order['plugin_finops_costbudgets_id'];
            if (!array_key_exists($key, $budgets) && count($budgets) < $limit) {
                $budgets[$key] = self::ofOrder($order);
            }
        }

        return array_values(array_filter($budgets, static fn (?array $b): bool => ($b['figures'] ?? null) !== null));
    }
}
