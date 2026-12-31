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

use CommonDBTM;
use Computer;
use GlpiPlugin\Finops\Import\CsvCostParser;
use GlpiPlugin\Finops\Install\PurchaseTables;
use Infocom;
use Monitor;
use NetworkEquipment;
use Peripheral;
use Phone;
use Printer;
use Session;

/**
 * Matériels proposés à la réception d'une commande (issue #140) : créés seulement quand une personne le confirme,
 * avec son droit GLPI de créer ce type dans l'entité de la commande, et reliés à leur réception. Les informations
 * financières sont remplies si elle a aussi le droit de les écrire.
 */
final class PurchaseAssets
{
    public const TYPES = [
        Computer::class, Monitor::class, NetworkEquipment::class, Peripheral::class, Phone::class, Printer::class,
    ];
    /** Fiches créées au plus en une fois. */
    public const MAX_AT_ONCE = 100;

    /**
     * @return array<string, string>
     */
    public static function labels(): array
    {
        $labels = [];
        foreach (self::TYPES as $itemtype) {
            $labels[$itemtype] = $itemtype::getTypeName(1);
        }

        return $labels;
    }

    /**
     * Réceptions de matériels dont toutes les fiches n'existent pas encore, et droit de les créer.
     *
     * @return list<array{id: int, name: string, itemtype: string, label: string, date: string, missing: int,
     *     created: int, can_create: bool}>
     */
    public static function pending(PurchaseOrder $order): array
    {
        $id = $order->getID();
        $lines = array_column(PurchaseReport::children(PurchaseTables::LINES, [$id])[$id] ?? [], null, 'id');
        $created = array_count_values(array_map('intval', array_column(
            PurchaseReport::children(PurchaseTables::ITEMS, [$id])[$id] ?? [],
            'plugin_finops_purchasereceipts_id'
        )));
        $pending = [];
        foreach (PurchaseReport::children(PurchaseTables::RECEIPTS, [$id])[$id] ?? [] as $receipt) {
            $line = $lines[$receipt['plugin_finops_purchaselines_id']] ?? null;
            $done = $created[(int) $receipt['id']] ?? 0;
            $missing = (int) $receipt['quantity'] - $done;
            $itemtype = (string) ($line['itemtype'] ?? '');
            if ($line === null || $missing <= 0 || !in_array($itemtype, self::TYPES, true)) {
                continue;
            }
            $pending[] = [
                'id'         => (int) $receipt['id'],
                'name'       => (string) $line['name'],
                'itemtype'   => $itemtype,
                'label'      => $itemtype::getTypeName($missing),
                'date'       => (string) $receipt['receipt_date'],
                'missing'    => $missing,
                'created'    => $done,
                'can_create' => self::canCreate($itemtype, (int) $order->fields['entities_id']),
            ];
        }

        return $pending;
    }

    /**
     * @param class-string<CommonDBTM> $itemtype
     */
    private static function canCreate(string $itemtype, int $entity): bool
    {
        $input = ['entities_id' => $entity];

        return (new $itemtype())->can(-1, CREATE, $input);
    }

    /**
     * Matériels créés depuis cette commande, nommés seulement s'ils sont lisibles.
     *
     * @return list<array{name: string, url: string, label: string}>
     */
    public static function created(PurchaseOrder $order): array
    {
        $id = $order->getID();
        $byType = [];
        foreach (PurchaseReport::children(PurchaseTables::ITEMS, [$id])[$id] ?? [] as $row) {
            $byType[(string) $row['itemtype']][] = (int) $row['items_id'];
        }
        $items = [];
        foreach ($byType as $itemtype => $ids) {
            foreach (ItemLoader::load($itemtype, $ids, true) as $item) {
                $items[] = LinkedItem::present($item) + ['label' => $item::getTypeName(1)];
            }
        }

        return $items;
    }

    /**
     * Crée les fiches d'une réception. Un numéro de série par ligne de texte ; s'il en manque, les fiches suivantes
     * n'en ont pas.
     *
     * @param array<string, mixed> $input receipt, count, name, serials
     * @return array{created: int, financial: bool} financial : informations financières remplies.
     * @throws PurchaseException
     */
    public static function create(PurchaseOrder $order, array $input): array
    {
        return $order->exclusively(static function () use ($order, $input): array {
            $order->requireState(PurchaseMath::CLOSED, ...PurchaseMath::OPEN);
            $receipts = array_column(self::pending($order), null, 'id');
            $receipt = $receipts[(int) ($input['receipt'] ?? 0)] ?? null;
            if ($receipt === null) {
                throw new PurchaseException(__('Every asset of this receipt already exists.', 'finops'));
            }
            if (!$receipt['can_create']) {
                throw new PurchaseException(__('Your profile cannot create this type of asset in GLPI.', 'finops'));
            }
            $count = (int) ($input['count'] ?? 0);
            if ($count < 1 || $count > min(self::MAX_AT_ONCE, $receipt['missing'])) {
                throw new PurchaseException(sprintf(
                    __('Give a number of assets from 1 to %d.', 'finops'),
                    min(self::MAX_AT_ONCE, $receipt['missing'])
                ));
            }
            $serials = self::serials($input['serials'] ?? '', $count);
            $name = CsvCostParser::clean(is_string($input['name'] ?? null) ? $input['name'] : '', 240);

            return self::createAll($order, $receipt, $count, $name !== '' ? $name : $receipt['name'], $serials);
        });
    }

    /**
     * @return list<string>
     */
    private static function serials(mixed $value, int $count): array
    {
        $lines = preg_split('/\r\n|\r|\n/', is_string($value) ? $value : '') ?: [];
        $serials = array_values(array_filter(
            array_map(CsvCostParser::clean(...), $lines),
            static fn (string $serial): bool => $serial !== ''
        ));
        if (count($serials) > $count) {
            throw new PurchaseException(__('There are more serial numbers than assets to create.', 'finops'));
        }
        if (count(array_unique($serials)) < count($serials)) {
            throw new PurchaseException(__('The same serial number is given twice.', 'finops'));
        }

        return $serials;
    }

    /**
     * @param array{id: int, itemtype: string, missing: int, created: int} $receipt
     * @param list<string> $serials
     * @return array{created: int, financial: bool}
     */
    private static function createAll(
        PurchaseOrder $order,
        array $receipt,
        int $count,
        string $name,
        array $serials
    ): array {
        global $DB;

        $total = $receipt['missing'] + $receipt['created'];
        $financial = Session::haveRight(Infocom::$rightname, CREATE) && Session::haveRight(Infocom::$rightname, UPDATE);
        $infocom = $financial ? self::financial($order, $receipt['id']) : [];
        $created = 0;
        for ($index = 0; $index < $count; $index++) {
            $item = new $receipt['itemtype']();
            $input = [
                'entities_id' => (int) $order->fields['entities_id'],
                'name'        => $total > 1 ? $name . ' ' . ($receipt['created'] + $index + 1) : $name,
                'serial'      => $serials[$index] ?? '',
            ];
            $id = $item->can(-1, CREATE, $input) ? (int) $item->add($input) : 0;
            if ($id <= 0) {
                // Refus de GLPI (unicité des numéros de série...) : son message est déjà affiché.
                break;
            }
            $DB->insert(PurchaseTables::ITEMS, [
                'plugin_finops_purchaseorders_id'   => $order->getID(),
                'plugin_finops_purchasereceipts_id' => $receipt['id'],
                'itemtype'                          => $receipt['itemtype'],
                'items_id'                          => $id,
            ]);
            if ($financial) {
                self::saveFinancial($receipt['itemtype'], $id, $infocom);
            }
            $created++;
        }
        if ($created > 0) {
            $order->note(sprintf(
                __('Assets created: %1$d (%2$s)', 'finops'),
                $created,
                $receipt['itemtype']::getTypeName($created)
            ));
        }

        return ['created' => $created, 'financial' => $financial];
    }

    /**
     * Informations financières communes aux matériels d'une réception.
     *
     * @return array<string, mixed>
     */
    private static function financial(PurchaseOrder $order, int $receiptId): array
    {
        $id = $order->getID();
        $receipts = array_column(PurchaseReport::children(PurchaseTables::RECEIPTS, [$id])[$id] ?? [], null, 'id');
        $lines = array_column(PurchaseReport::children(PurchaseTables::LINES, [$id])[$id] ?? [], null, 'id');
        $receipt = $receipts[$receiptId];
        $line = $lines[$receipt['plugin_finops_purchaselines_id']];
        $values = [
            'suppliers_id'    => (int) $order->fields['suppliers_id'],
            'budgets_id'      => (int) $order->fields['budgets_id'],
            'order_number'    => (string) $order->fields['number'],
            'delivery_number' => (string) $receipt['delivery_number'],
            'order_date'      => (string) $order->fields['order_date'],
            'buy_date'        => (string) $order->fields['order_date'],
            'delivery_date'   => (string) $receipt['receipt_date'],
        ];
        // GLPI n'a qu'une monnaie, celle des réglages : un prix dans une autre n'y est pas recopié.
        if ($order->fields['currency'] === Config::nativeCurrency()) {
            $values['value'] = PurchaseMath::line(1, (float) $line['unit_price'], (float) $line['tax_rate'])[
                PurchaseReport::basis()
            ];
        }

        return $values;
    }

    /**
     * @param array<string, mixed> $values
     */
    private static function saveFinancial(string $itemtype, int $id, array $values): void
    {
        $infocom = new Infocom();
        // GLPI peut les avoir déjà créées avec le matériel.
        if ($infocom->getFromDBforDevice($itemtype, $id)) {
            $infocom->update(['id' => $infocom->getID()] + $values);
        } else {
            $infocom->add(['itemtype' => $itemtype, 'items_id' => $id] + $values);
        }
    }
}
