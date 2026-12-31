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

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Finops\Install\PurchaseTables;
use Session;
use Supplier;

/** Fiche d'une commande (issue #140) : onglets Commande, Réceptions et Factures. Droits vérifiés par l'appelant. */
final class PurchasePage
{
    /**
     * @param array<string, mixed> $options
     */
    public static function order(PurchaseOrder $order, int $id, array $options): void
    {
        $creating = $id <= 0;
        if ($creating) {
            $order->getEmpty();
            $order->fields['state'] = PurchaseMath::DRAFT;
            $requested = (int) ($options['entities_id'] ?? Session::getActiveEntity());
            $order->fields['entities_id'] = Session::haveAccessToEntity($requested)
                ? $requested : (int) Session::getActiveEntity();
            $order->fields['currency'] = Config::nativeCurrency();
            $order->fields['users_id'] = (int) Session::getLoginUserID();
            $order->fields['suppliers_id'] = max(0, (int) ($options['suppliers_id'] ?? 0));
        }
        $context = self::context($order);
        $summary = $context['summary'];
        $request = PurchaseRequest::of($order->fields);
        $budget = $creating ? null : PurchaseBudget::ofOrder($order->fields);
        TemplateRenderer::getInstance()->display('@finops/purchase_order.html.twig', $context + [
            'creating'   => $creating,
            'target'     => self::target($order->fields),
            'budget'     => $budget,
            'after'      => self::after($summary, $budget),
            'choices'    => $context['can_edit'] && $summary['state'] === PurchaseMath::DRAFT
                ? self::choices($order->fields, $budget) : [],
            'itemtypes'  => PurchaseAssets::labels(),
            'request'    => $request,
            'request_states' => PurchaseRequest::states(),
            'can_ask'    => $context['can_edit'] && !$creating && $summary['state'] === PurchaseMath::DRAFT
                && $summary['lines'] > 0 && PurchaseRequest::canCreate()
                && PurchaseRequest::canAsk($request, $summary['amount']),
            'actions'    => $context['can_edit'] && !$creating
                ? PurchaseMath::actions($summary['state'], $summary['touched']) : [],
            'can_purge'  => !$creating && $order->can($id, PURGE),
            'imported'   => $creating || $summary['is_imported']
                ? [] : ProviderSupplier::providersOf($summary['suppliers_id']),
            'supplier'   => self::supplier($summary['suppliers_id']),
        ]);
    }

    public static function receipts(PurchaseOrder $order): void
    {
        $id = $order->getID();
        $context = self::context($order);
        $names = array_column($context['lines'], 'name', 'id');
        TemplateRenderer::getInstance()->display('@finops/purchase_receipts.html.twig', $context + [
            'receipts' => array_map(static fn (array $row): array => [
                'line' => $names[$row['plugin_finops_purchaselines_id']] ?? '',
                'user' => getUserName((int) $row['users_id']),
            ] + $row, PurchaseReport::children(PurchaseTables::RECEIPTS, [$id], ['receipt_date DESC', 'id DESC'])[$id]
                ?? []),
            'pending'  => PurchaseAssets::pending($order),
            'created'  => PurchaseAssets::created($order),
            'max'      => PurchaseAssets::MAX_AT_ONCE,
            'today'    => date('Y-m-d'),
        ]);
    }

    public static function invoices(PurchaseOrder $order): void
    {
        $id = $order->getID();
        $context = self::context($order);
        $rows = PurchaseReport::children(PurchaseTables::INVOICES, [$id], ['invoice_date DESC', 'id DESC'])[$id] ?? [];
        $net = array_sum(array_map(static fn (array $row): float => (float) $row['net'], $rows));
        $tax = array_sum(array_map(static fn (array $row): float => (float) $row['tax'], $rows));
        $closed = ClosedMonth::months((int) $order->fields['entities_id']);
        TemplateRenderer::getInstance()->display('@finops/purchase_invoices.html.twig', $context + [
            'invoices' => array_map(static fn (array $row): array => [
                'gross'  => round((float) $row['net'] + (float) $row['tax'], 2),
                'user'   => getUserName((int) $row['users_id']),
                'closed' => isset($closed[substr((string) $row['invoice_date'], 0, 7)]),
            ] + $row, $rows),
            // Montants proposés : ce qui reste à facturer.
            'left'     => [
                'net' => max(0.0, round($context['summary']['totals']['net'] - $net, 2)),
                'tax' => max(0.0, round($context['summary']['totals']['tax'] - $tax, 2)),
            ],
            'today'    => date('Y-m-d'),
        ]);
    }

    /**
     * Variables communes aux trois onglets.
     *
     * @return array<string, mixed>
     */
    private static function context(PurchaseOrder $order): array
    {
        $id = (int) ($order->fields['id'] ?? 0);
        $summary = PurchaseReport::summary(['id' => $id] + $order->fields);

        return [
            'order'     => ['id' => $id] + $order->fields,
            'summary'   => $summary,
            'lines'     => PurchaseReport::lines(
                PurchaseReport::children(PurchaseTables::LINES, [$id])[$id] ?? [],
                PurchaseReport::children(PurchaseTables::RECEIPTS, [$id])[$id] ?? []
            ),
            'statuses'  => PurchaseOrder::statuses(),
            'billings'  => PurchaseOrder::billings(),
            'is_open'   => in_array($summary['state'], PurchaseMath::OPEN, true),
            'gross'     => PurchaseReport::basis() === PurchaseMath::BASIS_GROSS,
            'form_url'  => Menu::url('purchaseorder.form'),
            'list_url'  => Menu::url(Menu::TAB_PURCHASES),
            'can_edit'  => $id > 0 ? $order->can($id, UPDATE) : PurchaseOrder::canCreate(),
            'can_undo'  => PurchaseOrder::canPurge(),
        ];
    }

    /**
     * @param array<string, mixed> $fields
     */
    private static function target(array $fields): string
    {
        if ((int) $fields['budgets_id'] > 0) {
            return PurchaseBudget::KEY_CORE . $fields['budgets_id'];
        }

        return (int) $fields['plugin_finops_costbudgets_id'] > 0
            ? PurchaseBudget::KEY_FINOPS . $fields['plugin_finops_costbudgets_id'] : '';
    }

    /**
     * Budgets proposés ; celui de la commande reste dans la liste même si la personne ne peut pas le lire.
     *
     * @param array<string, mixed> $fields
     * @param array{key: string, name: string}|null $budget
     * @return array<string, string|array<string, string>>
     */
    private static function choices(array $fields, ?array $budget): array
    {
        $choices = PurchaseBudget::choices((int) $fields['entities_id']);
        foreach ($choices as $group) {
            if ($budget === null || (is_array($group) && isset($group[$budget['key']]))) {
                return $choices;
            }
        }

        return $choices + [$budget['key'] => $budget['name']];
    }

    /**
     * Disponible du budget une fois cette commande au brouillon validée ; null si la question ne se pose pas.
     *
     * @param array<string, mixed> $summary
     * @param array{figures: array<string, mixed>|null}|null $budget
     */
    private static function after(array $summary, ?array $budget): ?float
    {
        $figures = $budget['figures'] ?? null;
        if (
            $figures === null || $summary['state'] !== PurchaseMath::DRAFT || $summary['is_imported']
            || $summary['currency'] !== $figures['currency']
        ) {
            return null;
        }

        return round($figures['available'] - $summary['amount'], 2);
    }

    /**
     * @return array{name: string, url: string}|null
     */
    private static function supplier(int $id): ?array
    {
        $supplier = new Supplier();

        return $id > 0 && $supplier->getFromDB($id) ? LinkedItem::present($supplier) : null;
    }
}
