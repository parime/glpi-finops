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

use GlpiPlugin\Finops\Import\CsvCostParser;
use GlpiPlugin\Finops\Install\PurchaseTables;
use Session;

/**
 * Lignes, réceptions et factures d'une commande (issue #140). L'appelant a vérifié le droit UPDATE sur la commande
 * (PURGE pour retirer une réception ou une facture). Chaque écriture relit la commande et passe seule
 * (PurchaseOrder::exclusively()), et laisse une ligne dans l'historique de GLPI.
 */
final class PurchaseEntries
{
    public const MAX_QUANTITY = 1000000;
    public const MAX_TAX = 100;
    private const ORDER = 'plugin_finops_purchaseorders_id';

    /**
     * Ajoute une ligne à une commande au brouillon, ou modifie la ligne $id.
     *
     * @param array<string, mixed> $input
     * @throws PurchaseException
     */
    public static function saveLine(PurchaseOrder $order, array $input, int $id = 0): void
    {
        global $DB;

        $values = self::lineValues($input);
        $order->exclusively(static function () use ($DB, $order, $values, $id): void {
            $order->requireState(PurchaseMath::DRAFT);
            if ($id > 0) {
                self::entry(PurchaseTables::LINES, $order, $id);
                $DB->update(PurchaseTables::LINES, $values, ['id' => $id]);
            } else {
                $DB->insert(PurchaseTables::LINES, $values + [self::ORDER => $order->getID()]);
            }
            $order->note(sprintf(
                __('Line saved: %1$s, quantity %2$d', 'finops'),
                $values['name'],
                $values['quantity']
            ));
        });
    }

    /**
     * @param array<string, mixed> $input
     * @return array{name: string, reference: string, itemtype: string, quantity: int, unit_price: string,
     *     tax_rate: string}
     */
    private static function lineValues(array $input): array
    {
        $name = self::text($input, 'name', 255);
        $quantity = self::quantity($input['quantity'] ?? '');
        $price = self::amount($input['unit_price'] ?? '');
        $rate = self::amount(($input['tax_rate'] ?? '') === '' ? '0' : $input['tax_rate']);
        if ($name === '') {
            throw new PurchaseException(__('Describe what is ordered on this line.', 'finops'));
        }
        if ($quantity <= 0) {
            throw new PurchaseException(__('Give a whole quantity of one or more.', 'finops'));
        }
        if ($price === null || $price < 0 || $rate === null || $rate < 0 || $rate > self::MAX_TAX) {
            throw new PurchaseException(
                __('Give a unit price of zero or more and a tax rate from 0 to 100.', 'finops')
            );
        }
        if ($quantity * $price > CsvCostParser::MAX_AMOUNT) {
            throw new PurchaseException(__('This amount is too high.', 'finops'));
        }
        $itemtype = self::text($input, 'itemtype', 100);

        return [
            'name'       => $name,
            'reference'  => self::text($input, 'reference', 100),
            'itemtype'   => in_array($itemtype, PurchaseAssets::TYPES, true) ? $itemtype : '',
            'quantity'   => $quantity,
            'unit_price' => number_format($price, 4, '.', ''),
            'tax_rate'   => number_format($rate, 3, '.', ''),
        ];
    }

    /** @throws PurchaseException */
    public static function deleteLine(PurchaseOrder $order, int $id): void
    {
        global $DB;

        $order->exclusively(static function () use ($DB, $order, $id): void {
            $order->requireState(PurchaseMath::DRAFT);
            $line = self::entry(PurchaseTables::LINES, $order, $id);
            $DB->delete(PurchaseTables::LINES, ['id' => $id]);
            $order->note(sprintf(__('Line removed: %s', 'finops'), $line['name']));
        });
    }

    /**
     * Enregistre une livraison : quantité reçue par ligne, jamais au-delà du reste à recevoir. Tout ou rien.
     *
     * @param array<string, mixed> $input quantity : identifiant de ligne => quantité.
     * @return int Nombre d'unités reçues.
     * @throws PurchaseException
     */
    public static function receive(PurchaseOrder $order, array $input): int
    {
        global $DB;

        $date = self::day($input['receipt_date'] ?? '');
        $quantities = [];
        foreach (is_array($input['quantity'] ?? null) ? $input['quantity'] : [] as $line => $value) {
            if ($value === '' || $value === '0') {
                continue;
            }
            $quantities[(int) $line] = self::quantity($value);
        }
        if ($quantities === [] || min($quantities) <= 0) {
            throw new PurchaseException(__('Give the quantity received on at least one line.', 'finops'));
        }
        $number = self::text($input, 'delivery_number', 100);

        return $order->exclusively(static function () use ($DB, $order, $quantities, $date, $number): int {
            $order->requireState(...PurchaseMath::OPEN);
            $id = $order->getID();
            $lines = array_column(PurchaseReport::lines(
                PurchaseReport::children(PurchaseTables::LINES, [$id])[$id] ?? [],
                PurchaseReport::children(PurchaseTables::RECEIPTS, [$id])[$id] ?? []
            ), null, 'id');
            foreach ($quantities as $line => $quantity) {
                if ($quantity > ($lines[$line]['remaining'] ?? 0)) {
                    throw new PurchaseException(sprintf(
                        __('%1$s: only %2$d left to receive. Nothing was recorded.', 'finops'),
                        $lines[$line]['name'] ?? '#' . $line,
                        $lines[$line]['remaining'] ?? 0
                    ));
                }
            }
            foreach ($quantities as $line => $quantity) {
                $DB->insert(PurchaseTables::RECEIPTS, [
                    self::ORDER                      => $id,
                    'plugin_finops_purchaselines_id' => $line,
                    'quantity'                       => $quantity,
                    'receipt_date'                   => $date,
                    'delivery_number'                => $number,
                ] + self::author());
                $order->note(sprintf(__('Received: %1$s, quantity %2$d', 'finops'), $lines[$line]['name'], $quantity));
            }

            return (int) array_sum($quantities);
        });
    }

    /**
     * Retire une réception saisie par erreur, sauf si des matériels en viennent.
     *
     * @throws PurchaseException
     */
    public static function deleteReceipt(PurchaseOrder $order, int $id): void
    {
        global $DB;

        $order->exclusively(static function () use ($DB, $order, $id): void {
            $order->requireState(...PurchaseMath::OPEN);
            $receipt = self::entry(PurchaseTables::RECEIPTS, $order, $id);
            if (countElementsInTable(PurchaseTables::ITEMS, ['plugin_finops_purchasereceipts_id' => $id]) > 0) {
                throw new PurchaseException(
                    __('Assets were created from this receipt: it can no longer be removed.', 'finops')
                );
            }
            $DB->delete(PurchaseTables::RECEIPTS, ['id' => $id]);
            $order->note(sprintf(__('Receipt removed: quantity %d', 'finops'), $receipt['quantity']));
        });
    }

    /**
     * Enregistre une facture ou un avoir (montant négatif) de la commande.
     *
     * @param array<string, mixed> $input
     * @throws PurchaseException
     */
    public static function invoice(PurchaseOrder $order, array $input): void
    {
        global $DB;

        $number = self::text($input, 'number', 100);
        $date = self::day($input['invoice_date'] ?? '');
        $net = self::amount($input['net'] ?? '');
        $tax = self::amount(($input['tax'] ?? '') === '' ? '0' : $input['tax']);
        if ($number === '') {
            throw new PurchaseException(__('Give the number of the invoice.', 'finops'));
        }
        if ($net === null || $tax === null || round($net + $tax, 2) === 0.0) {
            throw new PurchaseException(__('Give the amount of the invoice.', 'finops'));
        }
        $order->exclusively(static function () use ($DB, $order, $number, $date, $net, $tax): void {
            $order->requireState(...PurchaseMath::OPEN);
            self::requireOpenMonth($order, $date);
            if (
                countElementsInTable(PurchaseTables::INVOICES, [
                    self::ORDER => $order->getID(), 'number' => $number,
                ]) > 0
            ) {
                throw new PurchaseException(sprintf(
                    __('Invoice %s is already recorded on this order.', 'finops'),
                    $number
                ));
            }
            $DB->insert(PurchaseTables::INVOICES, [
                self::ORDER    => $order->getID(),
                'number'       => $number,
                'invoice_date' => $date,
                'net'          => number_format($net, 2, '.', ''),
                'tax'          => number_format($tax, 2, '.', ''),
            ] + self::author());
            $order->note(sprintf(__('Invoice recorded: %s', 'finops'), $number));
        });
    }

    /** @throws PurchaseException */
    public static function deleteInvoice(PurchaseOrder $order, int $id): void
    {
        global $DB;

        $order->exclusively(static function () use ($DB, $order, $id): void {
            $order->requireState(...PurchaseMath::OPEN);
            $invoice = self::entry(PurchaseTables::INVOICES, $order, $id);
            self::requireOpenMonth($order, (string) $invoice['invoice_date']);
            $DB->delete(PurchaseTables::INVOICES, ['id' => $id]);
            $order->note(sprintf(__('Invoice removed: %s', 'finops'), $invoice['number']));
        });
    }

    /** Un mois clos (issue #22) garde son réalisé : aucune facture ne s'y ajoute ni ne s'en retire. */
    private static function requireOpenMonth(PurchaseOrder $order, string $date): void
    {
        $month = substr($date, 0, 7);
        if (ClosedMonth::isClosed((int) $order->fields['entities_id'], $month)) {
            throw new PurchaseException(sprintf(
                __('The month %s is closed: its invoices no longer change.', 'finops'),
                Display::month($month)
            ));
        }
    }

    /**
     * @return array<string, mixed>
     * @throws PurchaseException Si la ligne n'est pas celle de la commande.
     */
    private static function entry(string $table, PurchaseOrder $order, int $id): array
    {
        global $DB;

        $row = $DB->request(['FROM' => $table, 'WHERE' => ['id' => $id, self::ORDER => $order->getID()]])->current();
        if (!is_array($row)) {
            throw new PurchaseException(__('This action is no longer possible: the order has changed.', 'finops'));
        }

        return $row;
    }

    /**
     * @return array{users_id: int, date_creation: string}
     */
    private static function author(): array
    {
        return [
            'users_id'      => (int) Session::getLoginUserID(),
            'date_creation' => $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s'),
        ];
    }

    /**
     * @param array<string, mixed> $input
     */
    private static function text(array $input, string $key, int $max): string
    {
        return is_scalar($input[$key] ?? '') ? CsvCostParser::clean((string) ($input[$key] ?? ''), $max) : '';
    }

    private static function amount(mixed $value): ?float
    {
        $amount = is_scalar($value) ? CsvCostParser::parseAmount(trim((string) $value)) : null;

        return $amount === null ? null : (float) $amount;
    }

    /** Quantité entière, 0 si elle est illisible. */
    private static function quantity(mixed $value): int
    {
        $value = is_scalar($value) ? trim((string) $value) : '';

        return preg_match('/^\d{1,7}$/', $value) === 1 && (int) $value <= self::MAX_QUANTITY ? (int) $value : 0;
    }

    /** @throws PurchaseException */
    private static function day(mixed $value): string
    {
        $date = is_string($value) ? CsvCostParser::parseDate(trim($value)) : null;
        if ($date === null) {
            throw new PurchaseException(__('Give a valid date.', 'finops'));
        }

        return $date;
    }
}
