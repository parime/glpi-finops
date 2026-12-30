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
use GlpiPlugin\Finops\Install\CostTables;
use GlpiPlugin\Finops\Install\ProviderSupplierTables;
use Session;
use Supplier;

/**
 * Fournisseurs de GLPI reliés à un fournisseur de coûts importés (issue #14), choisis à la main.
 *
 * Droits : lire le lien demande de lire le fournisseur de GLPI. L'ajouter ou le retirer demande en plus
 * le droit de modifier de FinOps et l'accès à l'entité du fournisseur, car le lien vaut pour tous ceux
 * qui le voient.
 */
final class ProviderSupplier
{
    /**
     * Fournisseurs de GLPI lisibles, par fournisseur de coûts.
     *
     * @return array<string, list<array{id: int, name: string, url: string, can_edit: bool}>>
     */
    public static function readable(): array
    {
        global $DB;

        $links = [];
        $supplier = new Supplier();
        $iterator = $DB->request([
            'FROM'  => ProviderSupplierTables::LINKS,
            'ORDER' => ['provider', 'id'],
        ]);
        foreach ($iterator as $row) {
            $id = (int) $row['suppliers_id'];
            if ($id > 0 && $supplier->can($id, READ)) {
                $links[(string) $row['provider']][] = ['id' => $id] + LinkedItem::present($supplier) + [
                    'can_edit' => self::canWrite($supplier),
                ];
            }
        }

        return $links;
    }

    /**
     * Fournisseurs de coûts reliés à un fournisseur de GLPI, sans contrôle des droits (voir CostApi).
     *
     * @return list<string>
     */
    public static function providersOf(int $suppliersId): array
    {
        global $DB;

        return array_map('strval', array_column(iterator_to_array($DB->request([
            'SELECT' => 'provider',
            'FROM'   => ProviderSupplierTables::LINKS,
            'WHERE'  => ['suppliers_id' => $suppliersId],
            'ORDER'  => 'provider',
        ]), false), 'provider'));
    }

    /** Relie un fournisseur de coûts vu dans les entités de la session. */
    public static function add(string $provider, int $suppliersId): bool
    {
        global $DB;

        $where = [['provider' => $provider], getEntitiesRestrictCriteria(CostTables::LINES)];
        if (
            $provider === '' || !self::canWriteTo($suppliersId)
            || countElementsInTable(CostTables::LINES, $where) === 0
        ) {
            return false;
        }

        return (bool) $DB->updateOrInsert(ProviderSupplierTables::LINKS, [
            'users_id'      => (int) Session::getLoginUserID(),
            'date_creation' => $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s'),
        ], ['provider' => $provider, 'suppliers_id' => $suppliersId]);
    }

    public static function remove(string $provider, int $suppliersId): bool
    {
        global $DB;

        return self::canWriteTo($suppliersId) && (bool) $DB->delete(
            ProviderSupplierTables::LINKS,
            ['provider' => $provider, 'suppliers_id' => $suppliersId]
        );
    }

    /** Fournisseur supprimé définitivement de GLPI (Hooks::ITEM_PURGE). */
    public static function forget(CommonDBTM $supplier): void
    {
        global $DB;

        $DB->delete(ProviderSupplierTables::LINKS, ['suppliers_id' => (int) $supplier->getID()]);
    }

    private static function canWriteTo(int $suppliersId): bool
    {
        $supplier = new Supplier();

        // Pour GLPI, l'identifiant 0 est un nouvel objet, que can() accepterait.
        return $suppliersId > 0 && $supplier->can($suppliersId, READ) && self::canWrite($supplier);
    }

    private static function canWrite(Supplier $supplier): bool
    {
        return (bool) Session::haveRight(Menu::RIGHTNAME, UPDATE)
            && Session::haveAccessToEntity((int) $supplier->fields['entities_id']);
    }
}
