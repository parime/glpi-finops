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

use Change;
use CommonDBTM;
use CommonGLPI;
use Glpi\Exception\Http\AccessDeniedHttpException;
use GlpiPlugin\Finops\Install\EstimateTables;
use Project;
use Session;
use Ticket;

/**
 * Estimation du coût d'une demande, d'un changement ou d'un projet avant déploiement (issue #170) : onglet
 * « Estimation FinOps » des tickets, des changements et des projets. Désactivée par défaut ; la lecture des prix
 * publics d'Azure s'active à part.
 *
 * Lire demande le droit de lecture de FinOps et celui de lire l'élément ; écrire, le droit UPDATE des deux. Un élément
 * à la corbeille se lit sans se modifier ; un modèle de projet n'a pas d'estimation. Pas d'accès depuis
 * l'interface simplifiée. Cette classe n'est pas un objet enregistré (CommonDBTM) : ses tables ne sont ainsi lisibles
 * que par cet onglet et son export, jamais par l'API ni par la recherche de GLPI.
 */
class Estimate extends CommonGLPI
{
    public const ITEMTYPES = [Ticket::class, Change::class, Project::class];

    public static function getTypeName($nb = 0)
    {
        return __('FinOps estimate', 'finops');
    }

    /**
     * @return string
     */
    public static function getIcon()
    {
        return 'ti ti-calculator';
    }

    public static function enabled(): bool
    {
        return Config::load()['estimates'] === '1';
    }

    public static function azureEnabled(): bool
    {
        return self::enabled() && Config::load()['estimates_azure'] === '1';
    }

    /** Droit d'ouvrir une estimation, avant celui de lire l'élément. */
    public static function canOpen(): bool
    {
        return self::enabled() && Menu::canView() && Session::getCurrentInterface() === 'central';
    }

    /** L'appelant a vérifié que l'élément est lisible. */
    public static function canEdit(CommonDBTM $item): bool
    {
        return self::canOpen() && !$item->isDeleted() && (bool) Session::haveRight(Menu::RIGHTNAME, UPDATE)
            && $item->can((int) $item->getID(), UPDATE);
    }

    /** Ticket, changement ou projet enregistré, qui n'est pas un modèle. */
    private static function supports(CommonGLPI $item): bool
    {
        return $item instanceof CommonDBTM && in_array($item::getType(), self::ITEMTYPES, true)
            && !$item->isNewItem() && !$item->isTemplate();
    }

    /**
     * Ticket, changement ou projet demandé, si la personne peut lire (READ) ou modifier (UPDATE) son estimation.
     *
     * @throws AccessDeniedHttpException
     */
    public static function item(mixed $itemtype, mixed $id, int $right): CommonDBTM
    {
        $class = in_array($itemtype, self::ITEMTYPES, true) ? $itemtype : null;
        $id = is_scalar($id) ? (int) $id : 0;
        if ($class !== null && $id > 0 && self::canOpen()) {
            $item = new $class();
            if ($item->can($id, READ) && self::supports($item) && ($right === READ || self::canEdit($item))) {
                return $item;
            }
        }
        throw new AccessDeniedHttpException();
    }

    /** Adresse de l'élément, ouverte sur l'onglet de l'estimation. */
    public static function tabUrl(CommonDBTM $item): string
    {
        return $item::getFormURLWithID((int) $item->getID()) . '&forcetab=' . rawurlencode(self::class . '$1');
    }

    public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0)
    {
        if (!$item instanceof CommonDBTM || !self::supports($item) || !self::canOpen()) {
            return '';
        }
        $count = 0;
        if ($_SESSION['glpishow_count_on_tabs'] ?? false) {
            $estimate = (int) (EstimateStore::find($item)['id'] ?? 0);
            $count = $estimate === 0 ? 0
                : countElementsInTable(EstimateTables::LINES, [EstimateTables::FOREIGN_KEY => $estimate]);
        }

        return self::createTabEntry(self::getTypeName(), $count, self::class, self::getIcon());
    }

    public static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0)
    {
        // ajax/common.tabs.php sert le contenu sans passer par getTabNameForItem() : droits vérifiés ici.
        if (
            !$item instanceof CommonDBTM || !self::supports($item) || !self::canOpen()
            || !$item->can((int) $item->getID(), READ)
        ) {
            return false;
        }
        EstimatePage::show($item);

        return true;
    }
}
