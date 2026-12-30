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

use GlpiPlugin\Finops\Install\CostViewTables;
use Group;
use Group_User;
use Session;
use User;

/**
 * Destinataires d'une vue de coûts (issue #169) : utilisateurs et groupes de GLPI seulement. Chacun
 * peut s'ajouter à une vue qu'il modifie ; écrire à d'autres demande le droit de modifier du plugin.
 */
final class CostViewRecipients
{
    /**
     * Ajoute un destinataire. Le droit de modifier la vue est vérifié par l'appelant.
     *
     * @return bool Faux si la personne ne lit aucun coût de la vue, ou si l'ajout n'est pas permis.
     */
    public static function add(CostView $view, string $itemtype, int $id): bool
    {
        global $DB;

        if ($view->isNewItem() || !self::allowed($view, $itemtype, $id)) {
            return false;
        }
        $row = [
            'plugin_finops_costviews_id' => (int) $view->getID(),
            'itemtype'                   => $itemtype,
            'items_id'                   => $id,
        ];
        if (countElementsInTable(CostViewTables::RECIPIENTS, $row) === 0) {
            $DB->insert(CostViewTables::RECIPIENTS, $row);
        }

        return true;
    }

    private static function allowed(CostView $view, string $itemtype, int $id): bool
    {
        if ($itemtype === User::class) {
            return ($id === (int) Session::getLoginUserID() || CostView::canShare())
                && CostViewAccess::forUser($view->fields, $id) !== [];
        }

        return $itemtype === Group::class && CostView::canShare() && self::groupIsVisible($id);
    }

    /**
     * Groupe d'une entité accessible à la session.
     */
    public static function groupIsVisible(int $id): bool
    {
        $group = new Group();

        return $id > 0 && $group->getFromDB($id)
            && Session::haveAccessToEntity($group->getEntityID(), $group->isRecursive());
    }

    public static function remove(int $viewId, int $recipientId): void
    {
        global $DB;

        $DB->delete(CostViewTables::RECIPIENTS, ['id' => $recipientId, 'plugin_finops_costviews_id' => $viewId]);
    }

    /**
     * Vues dont l'utilisateur de la session est destinataire, seul ou par un de ses groupes.
     *
     * @return list<int>
     */
    public static function viewsOfSession(): array
    {
        global $DB;

        $or = [['itemtype' => User::class, 'items_id' => (int) Session::getLoginUserID()]];
        $groups = self::sessionGroups();
        if ($groups !== []) {
            $or[] = ['itemtype' => Group::class, 'items_id' => $groups];
        }
        $ids = [];
        $iterator = $DB->request([
            'SELECT'   => 'plugin_finops_costviews_id',
            'DISTINCT' => true,
            'FROM'     => CostViewTables::RECIPIENTS,
            'WHERE'    => ['OR' => $or],
        ]);
        foreach ($iterator as $row) {
            $ids[] = (int) $row['plugin_finops_costviews_id'];
        }

        return $ids;
    }

    /**
     * @return list<int>
     */
    public static function sessionGroups(): array
    {
        return array_values(array_map('intval', $_SESSION['glpigroups'] ?? []));
    }

    /**
     * Utilisateurs destinataires, membres des groupes compris, chacun une seule fois.
     *
     * @return list<int>
     */
    public static function userIds(int $viewId): array
    {
        global $DB;

        $users = [];
        $groups = [];
        foreach (self::rows($viewId) as $row) {
            if ($row['itemtype'] === User::class) {
                $users[] = (int) $row['items_id'];
            } else {
                $groups[] = (int) $row['items_id'];
            }
        }
        if ($groups !== []) {
            $members = $DB->request([
                'SELECT' => 'users_id',
                'FROM'   => Group_User::getTable(),
                'WHERE'  => ['groups_id' => $groups],
            ]);
            foreach ($members as $member) {
                $users[] = (int) $member['users_id'];
            }
        }

        return array_values(array_unique($users));
    }

    /**
     * Destinataires présentés pour l'écran ; « reads » : l'utilisateur lit encore des coûts de la vue.
     *
     * @param array<string, mixed> $view
     * @return list<array{id: int, is_group: bool, name: string, reads: bool}>
     */
    public static function listing(array $view): array
    {
        $recipients = [];
        foreach (self::rows((int) $view['id']) as $row) {
            $id = (int) $row['items_id'];
            $isGroup = $row['itemtype'] === Group::class;
            $recipients[] = [
                'id'       => (int) $row['id'],
                'is_group' => $isGroup,
                'name'     => $isGroup ? CostView::groupName($id) : getUserName($id),
                'reads'    => $isGroup || CostViewAccess::forUser($view, $id) !== [],
            ];
        }

        return $recipients;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function rows(int $viewId): array
    {
        global $DB;

        return array_values(iterator_to_array($DB->request([
            'FROM'  => CostViewTables::RECIPIENTS,
            'WHERE' => ['plugin_finops_costviews_id' => $viewId],
            'ORDER' => ['itemtype', 'id'],
        ])));
    }
}
