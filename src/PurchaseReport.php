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
use Dropdown;
use GlpiPlugin\Finops\Import\CsvCostParser;
use GlpiPlugin\Finops\Install\PurchaseTables;
use Supplier;

/**
 * Commandes avec leurs montants (issue #140) : calcul commun à la liste, à la fiche, aux budgets et aux exports.
 *
 * Les montants « amount », « committed », « invoiced », « received_amount » et ceux des factures sont hors taxe ou
 * taxe comprise selon le réglage, comme les budgets auxquels ils sont comparés.
 *
 * @phpstan-import-type Amounts from PurchaseMath
 * @phpstan-type Summary array{id: int, entities_id: int, name: string, number: string, state: string, status: string,
 *     suppliers_id: int, budgets_id: int, plugin_finops_costbudgets_id: int, currency: string, is_imported: bool,
 *     order_date: string, expected_date: string, lines: int, ordered: int, received: int, totals: Amounts,
 *     amount: float, received_amount: float, invoiced: float, committed: float, billing: string, gap: float,
 *     touched: bool, invoices: list<array{date: string, amount: float}>}
 */
final class PurchaseReport
{
    /** Commandes affichées au plus dans la liste ; l'export les donne toutes. */
    public const MAX_ROWS = 200;

    public const EXPORT_ORDERS = 'orders';
    public const EXPORT_LINES = 'lines';
    public const EXPORT_INVOICES = 'invoices';
    public const EXPORTS = [self::EXPORT_ORDERS, self::EXPORT_LINES, self::EXPORT_INVOICES];

    public static function basis(): string
    {
        return Config::load()['purchase_basis'] === PurchaseMath::BASIS_GROSS
            ? PurchaseMath::BASIS_GROSS : PurchaseMath::BASIS_NET;
    }

    /**
     * Commandes et leurs montants, sans contrôle des droits ni des entités.
     *
     * @param array<mixed> $where
     * @return list<Summary>
     */
    public static function summaries(array $where): array
    {
        global $DB;

        $orders = [];
        $iterator = $DB->request([
            'FROM'  => PurchaseTables::ORDERS,
            'WHERE' => $where,
            'ORDER' => ['order_date DESC', 'id DESC'],
        ]);
        foreach ($iterator as $row) {
            $orders[(int) $row['id']] = $row;
        }
        $ids = array_keys($orders);
        $lines = self::children(PurchaseTables::LINES, $ids);
        $receipts = self::children(PurchaseTables::RECEIPTS, $ids);
        $invoices = self::children(PurchaseTables::INVOICES, $ids, ['invoice_date', 'id']);
        $basis = self::basis();

        return array_map(
            static fn (array $order): array => self::compute(
                $order,
                $lines[(int) $order['id']] ?? [],
                $receipts[(int) $order['id']] ?? [],
                $invoices[(int) $order['id']] ?? [],
                $basis
            ),
            array_values($orders)
        );
    }

    /**
     * @param array<string, mixed> $order Ligne de la table des commandes.
     * @return Summary
     */
    public static function summary(array $order): array
    {
        $id = (int) $order['id'];

        return self::compute(
            $order,
            self::children(PurchaseTables::LINES, [$id])[$id] ?? [],
            self::children(PurchaseTables::RECEIPTS, [$id])[$id] ?? [],
            self::children(PurchaseTables::INVOICES, [$id], ['invoice_date', 'id'])[$id] ?? [],
            self::basis()
        );
    }

    /**
     * Lignes d'une table, par commande.
     *
     * @param list<int> $orders
     * @param list<string> $sort
     * @return array<int, list<array<string, mixed>>>
     */
    public static function children(string $table, array $orders, array $sort = ['id']): array
    {
        global $DB;

        $rows = [];
        $key = 'plugin_finops_purchaseorders_id';
        foreach (
            $orders === [] ? [] : $DB->request([
                'FROM' => $table, 'WHERE' => [$key => $orders], 'ORDER' => $sort,
            ]) as $row
        ) {
            $rows[(int) $row[$key]][] = $row;
        }

        return $rows;
    }

    /**
     * Lignes d'une commande avec quantité reçue, reste à recevoir et montants.
     *
     * @param list<array<string, mixed>> $lines
     * @param list<array<string, mixed>> $receipts
     * @return list<array{id: int, name: string, reference: string, itemtype: string, quantity: int, unit_price: float,
     *     tax_rate: float, received: int, remaining: int, totals: Amounts, received_totals: Amounts}>
     */
    public static function lines(array $lines, array $receipts): array
    {
        $received = [];
        foreach ($receipts as $receipt) {
            $line = (int) $receipt['plugin_finops_purchaselines_id'];
            $received[$line] = ($received[$line] ?? 0) + (int) $receipt['quantity'];
        }

        return array_map(static function (array $line) use ($received): array {
            $quantity = (int) $line['quantity'];
            $done = $received[(int) $line['id']] ?? 0;
            $price = (float) $line['unit_price'];
            $rate = (float) $line['tax_rate'];

            return [
                'id'              => (int) $line['id'],
                'name'            => (string) $line['name'],
                'reference'       => (string) $line['reference'],
                'itemtype'        => (string) $line['itemtype'],
                'quantity'        => $quantity,
                'unit_price'      => $price,
                'tax_rate'        => $rate,
                'received'        => $done,
                'remaining'       => max(0, $quantity - $done),
                'totals'          => PurchaseMath::line($quantity, $price, $rate),
                'received_totals' => PurchaseMath::line($done, $price, $rate),
            ];
        }, $lines);
    }

    /**
     * @param array<string, mixed> $order
     * @param list<array<string, mixed>> $lines
     * @param list<array<string, mixed>> $receipts
     * @param list<array<string, mixed>> $invoices
     * @return Summary
     */
    private static function compute(array $order, array $lines, array $receipts, array $invoices, string $basis): array
    {
        $lines = self::lines($lines, $receipts);
        $totals = PurchaseMath::sum(array_column($lines, 'totals'));
        $amounts = array_map(static fn (array $invoice): array => [
            'date'   => (string) $invoice['invoice_date'],
            'amount' => round((float) $invoice['net'] + ($basis === PurchaseMath::BASIS_GROSS
                ? (float) $invoice['tax'] : 0.0), 2),
        ], $invoices);
        $invoiced = round(array_sum(array_column($amounts, 'amount')), 2);
        $ordered = (int) array_sum(array_column($lines, 'quantity'));
        $received = (int) array_sum(array_column($lines, 'received'));
        $state = (string) $order['state'];

        return [
            'id'              => (int) $order['id'],
            'entities_id'     => (int) $order['entities_id'],
            'name'            => (string) $order['name'],
            'number'          => (string) $order['number'],
            'state'           => $state,
            'status'          => PurchaseMath::status($state, $ordered, $received),
            'suppliers_id'    => (int) $order['suppliers_id'],
            'budgets_id'      => (int) $order['budgets_id'],
            'plugin_finops_costbudgets_id' => (int) $order['plugin_finops_costbudgets_id'],
            'currency'        => (string) $order['currency'],
            'is_imported'     => (int) $order['is_imported'] === 1,
            'order_date'      => (string) ($order['order_date'] ?? ''),
            'expected_date'   => (string) ($order['expected_date'] ?? ''),
            'lines'           => count($lines),
            'ordered'         => $ordered,
            'received'        => $received,
            'totals'          => $totals,
            'amount'          => $totals[$basis],
            'received_amount' => PurchaseMath::sum(array_column($lines, 'received_totals'))[$basis],
            'invoiced'        => $invoiced,
            'committed'       => PurchaseMath::committed($state, $totals[$basis], $invoiced),
            'billing'         => PurchaseMath::billing($totals[$basis], $invoiced, count($invoices)),
            'gap'             => round($invoiced - $totals[$basis], 2),
            'touched'         => $receipts !== [] || $invoices !== [],
            'invoices'        => $amounts,
        ];
    }

    /**
     * Filtres connus seulement.
     *
     * @param array<string, mixed> $input
     * @return array{status: string, supplier: int, target: string, search: string}
     */
    public static function filters(array $input): array
    {
        $text = static fn (string $key): string => is_scalar($input[$key] ?? '') ? (string) ($input[$key] ?? '') : '';
        $status = $text('status');
        $target = $text('target');

        return [
            'status'   => isset(PurchaseOrder::statuses()[$status]) || in_array($status, ['open', 'late'], true)
                ? $status : '',
            'supplier' => max(0, (int) $text('supplier')),
            'target'   => preg_match('/^(core|finops)_\d+$/', $target) === 1 ? $target : '',
            'search'   => CsvCostParser::clean($text('search'), 100),
        ];
    }

    /**
     * Commandes des entités de la session, filtrées, avec le nom du fournisseur s'il est lisible.
     *
     * @param array<string, mixed> $filters
     * @return list<array<string, mixed>>
     */
    public static function rows(array $filters = [], ?string $today = null): array
    {
        if (!PurchaseOrder::canView()) {
            return [];
        }
        $filters = self::filters($filters);
        $today ??= date('Y-m-d');
        $where = [(new DbUtils())->getEntitiesRestrictCriteria(PurchaseTables::ORDERS)];
        if ($filters['supplier'] > 0) {
            $where['suppliers_id'] = $filters['supplier'];
        }
        if ($filters['target'] !== '') {
            $field = str_starts_with($filters['target'], PurchaseBudget::KEY_CORE)
                ? 'budgets_id' : 'plugin_finops_costbudgets_id';
            $where[$field] = (int) preg_replace('/^\D+/', '', $filters['target']);
        }
        $orders = self::summaries($where);
        $suppliers = ItemLoader::load(Supplier::class, array_column($orders, 'suppliers_id'), true);
        $rows = [];
        foreach ($orders as $order) {
            $supplier = $suppliers[$order['suppliers_id']] ?? null;
            $row = $order + [
                'supplier' => $supplier === null ? null : LinkedItem::present($supplier),
                'entity'   => Dropdown::getDropdownName('glpi_entities', $order['entities_id']),
                'url'      => PurchaseOrder::getFormURLWithID($order['id']),
                'late'     => $order['expected_date'] !== '' && $order['expected_date'] < $today
                    && in_array($order['state'], PurchaseMath::OPEN, true) && $order['received'] < $order['ordered'],
            ];
            if (self::keeps($row, $filters)) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /**
     * @param array<string, mixed> $row
     * @param array{status: string, supplier: int, target: string, search: string} $filters
     */
    private static function keeps(array $row, array $filters): bool
    {
        $status = match ($filters['status']) {
            ''      => true,
            'open'  => in_array($row['state'], PurchaseMath::OPEN, true),
            'late'  => $row['late'],
            default => $row['status'] === $filters['status'],
        };
        $text = $row['name'] . ' ' . $row['number'] . ' ' . ($row['supplier']['name'] ?? '');

        return $status && ($filters['search'] === '' || mb_stripos($text, $filters['search']) !== false);
    }

    /**
     * @param array<string, int|string> $filters
     */
    public static function exportUrl(string $kind, array $filters): string
    {
        return Menu::url('purchaseorder.export', ['kind' => $kind] + $filters);
    }

    /**
     * Export CSV au format de l'export comptable : une ligne par commande, par ligne commandée ou par facture.
     *
     * @param list<array<string, mixed>> $rows
     */
    public static function csv(array $rows, string $kind): string
    {
        [$header, $lines] = match ($kind) {
            self::EXPORT_LINES    => self::lineExport($rows),
            self::EXPORT_INVOICES => self::invoiceExport($rows),
            default               => self::orderExport($rows),
        };

        return AccountingCsv::build([
            PurchaseOrder::getTypeName(1), __('Order number'), __('Entity'), Supplier::getTypeName(1), ...$header,
        ], $lines, Config::csvSettings());
    }

    /**
     * @param array<string, mixed> $row
     * @return list<string>
     */
    private static function identity(array $row): array
    {
        return [$row['name'], $row['number'], $row['entity'], $row['supplier']['name'] ?? ''];
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array{0: list<string>, 1: list<list<string|int|float>>}
     */
    private static function orderExport(array $rows): array
    {
        $statuses = PurchaseOrder::statuses();
        $billings = PurchaseOrder::billings();
        $budgets = [];

        return [[
            __('Budget', 'finops'), __('Status', 'finops'), __('Order date'), __('Expected delivery', 'finops'),
            __('Currency', 'finops'), __('Total excluding tax', 'finops'), __('Tax', 'finops'),
            __('Total including tax', 'finops'), __('Compared with the budget', 'finops'), __('Invoiced', 'finops'),
            __('Committed amount', 'finops'), __('Difference invoiced - ordered', 'finops'),
            __('Invoicing', 'finops'),
        ], array_map(static function (array $row) use ($statuses, $billings, &$budgets): array {
            $key = $row['budgets_id'] . '|' . $row['plugin_finops_costbudgets_id'];
            $budgets[$key] ??= PurchaseBudget::ofOrder($row)['name'] ?? '';

            return [
                ...self::identity($row), $budgets[$key], $statuses[$row['status']]['label'], $row['order_date'],
                $row['expected_date'], $row['currency'], $row['totals']['net'], $row['totals']['tax'],
                $row['totals']['gross'], $row['is_imported'] ? 0.0 : $row['amount'], $row['invoiced'],
                $row['committed'], $row['invoices'] === [] ? '' : $row['gap'], $billings[$row['billing']]['label'],
            ];
        }, $rows)];
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array{0: list<string>, 1: list<list<string|int|float>>}
     */
    private static function lineExport(array $rows): array
    {
        $ids = array_column($rows, 'id');
        $lines = self::children(PurchaseTables::LINES, $ids);
        $receipts = self::children(PurchaseTables::RECEIPTS, $ids);
        $export = [];
        foreach ($rows as $row) {
            foreach (self::lines($lines[$row['id']] ?? [], $receipts[$row['id']] ?? []) as $line) {
                $export[] = [
                    ...self::identity($row), $line['name'], $line['reference'], $line['quantity'], $line['received'],
                    $line['remaining'], $row['currency'], $line['unit_price'], $line['tax_rate'],
                    $line['totals']['net'], $line['totals']['tax'], $line['totals']['gross'],
                ];
            }
        }

        return [[
            __('Description'), __('Reference'), __('Quantity ordered', 'finops'),
            __('Quantity received', 'finops'), __('Left to receive', 'finops'), __('Currency', 'finops'),
            __('Unit price', 'finops'), __('Tax rate (%)', 'finops'), __('Total excluding tax', 'finops'),
            __('Tax', 'finops'), __('Total including tax', 'finops'),
        ], $export];
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array{0: list<string>, 1: list<list<string|int|float>>}
     */
    private static function invoiceExport(array $rows): array
    {
        $invoices = self::children(PurchaseTables::INVOICES, array_column($rows, 'id'), ['invoice_date', 'id']);
        $export = [];
        foreach ($rows as $row) {
            foreach ($invoices[$row['id']] ?? [] as $invoice) {
                $net = (float) $invoice['net'];
                $tax = (float) $invoice['tax'];
                $export[] = [
                    ...self::identity($row), (string) $invoice['number'], (string) $invoice['invoice_date'],
                    $row['currency'], $net, $tax, round($net + $tax, 2),
                ];
            }
        }

        return [[
            __('Invoice number'), __('Invoice date', 'finops'), __('Currency', 'finops'),
            __('Total excluding tax', 'finops'), __('Tax', 'finops'), __('Total including tax', 'finops'),
        ], $export];
    }
}
