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
use Change_Group;
use Change_Item;
use Change_User;
use ChangeCost;
use ChangeTask;
use CommonITILActor;
use CommonITILObject;
use CommonITILTask;
use DbUtils;
use Glpi\DBAL\QuerySubQuery;
use Group_Problem;
use Group_Ticket;
use Item_Problem;
use Item_Ticket;
use Problem;
use Problem_User;
use ProblemCost;
use ProblemTask;
use Session;
use Ticket;
use Ticket_User;
use TicketCost;
use TicketTask;
use TicketValidation;

/**
 * Droits de GLPI sur les tickets, les problèmes et les changements, leurs coûts et leurs tâches, sous
 * forme de critères de requête (issue #166) : les coûts du support s'agrègent en base, sans lire
 * chaque élément. Chaque critère reprend la règle du cœur pour un élément (droit de lecture du ticket,
 * du coût, de la tâche, tâches privées comprises) ; SupportAccessTest compare les deux, élément par
 * élément. Seul écart, plus strict : l'auteur d'une tâche privée ne la lit ici que s'il lit aussi le
 * ticket. En plus : entités actives de la session seulement, éléments à la corbeille ignorés,
 * interface centrale seulement.
 */
final class SupportAccess
{
    /** @var array<class-string<CommonITILObject>, array<string, class-string>> */
    public const TYPES = [
        Ticket::class  => [
            'cost'  => TicketCost::class,
            'task'  => TicketTask::class,
            'user'  => Ticket_User::class,
            'group' => Group_Ticket::class,
            'asset' => Item_Ticket::class,
        ],
        Problem::class => [
            'cost'  => ProblemCost::class,
            'task'  => ProblemTask::class,
            'user'  => Problem_User::class,
            'group' => Group_Problem::class,
            'asset' => Item_Problem::class,
        ],
        Change::class  => [
            'cost'  => ChangeCost::class,
            'task'  => ChangeTask::class,
            'user'  => Change_User::class,
            'group' => Change_Group::class,
            'asset' => Change_Item::class,
        ],
    ];

    public const NONE = 'none';
    public const PARTIAL = 'partial';
    public const FULL = 'full';

    /**
     * Table d'une classe liée (coût, tâche, acteurs, éléments associés).
     *
     * @param class-string<CommonITILObject> $itemtype
     */
    public static function table(string $itemtype, string $kind): string
    {
        return (string) getTableForItemType(self::TYPES[$itemtype][$kind]);
    }

    /**
     * Éléments dont l'utilisateur est acteur (lui-même ou un de ses groupes), par leur identifiant.
     *
     * @param class-string<CommonITILObject> $itemtype
     * @param list<int> $values Utilisateurs ou groupes.
     * @param list<int> $roles  Rôles de CommonITILActor.
     * @return array<string, QuerySubQuery>
     */
    public static function actorIn(string $itemtype, string $kind, array $values, array $roles): array
    {
        $table = self::table($itemtype, $kind);

        return [$itemtype::getTable() . '.id' => new QuerySubQuery([
            'SELECT' => $table . '.' . $itemtype::getForeignKeyField(),
            'FROM'   => $table,
            'WHERE'  => [
                $table . '.' . ($kind === 'group' ? 'groups_id' : 'users_id') => $values,
                $table . '.type' => $roles,
            ],
        ])];
    }

    /**
     * Éléments lisibles : critères sur la table de l'élément, null si aucun ne l'est.
     *
     * @param class-string<CommonITILObject> $itemtype
     * @return array<mixed>|null
     */
    public static function items(string $itemtype): ?array
    {
        if (Session::getCurrentInterface() !== 'central' || !$itemtype::canView()) {
            return null;
        }
        $table = $itemtype::getTable();
        $where = [
            [$table . '.is_deleted' => 0],
            (new DbUtils())->getEntitiesRestrictCriteria($table, '', '', false),
        ];
        if (Session::haveRight($itemtype::$rightname, $itemtype::READALL)) {
            return array_filter($where);
        }
        $visible = $itemtype === Ticket::class ? self::ownTickets() : self::ownItems($itemtype);
        if ($visible === []) {
            return null;
        }
        $where[] = ['OR' => $visible];

        return array_filter($where);
    }

    /**
     * Éléments lisibles parmi ces identifiants, en une seule requête, quelle que soit la longueur de
     * la liste.
     *
     * @param class-string<CommonITILObject> $itemtype
     * @param list<int> $ids
     * @return array<int, true> Identifiants lisibles, en clés.
     */
    public static function readable(string $itemtype, array $ids): array
    {
        global $DB;

        $where = $ids === [] ? null : self::items($itemtype);
        if ($where === null) {
            return [];
        }
        $table = $itemtype::getTable();
        $where[] = [$table . '.id' => array_values(array_unique($ids))];
        $readable = [];
        foreach ($DB->request(['SELECT' => $table . '.id', 'FROM' => $table, 'WHERE' => $where]) as $row) {
            $readable[(int) $row['id']] = true;
        }

        return $readable;
    }

    /**
     * Tickets lisibles sans le droit « Voir tous les tickets » (Ticket::canViewItem()).
     *
     * @return list<array<mixed>>
     */
    private static function ownTickets(): array
    {
        $right = Ticket::$rightname;
        $user = [(int) Session::getLoginUserID()];
        $groups = self::groups();
        $watchers = [CommonITILActor::REQUESTER, CommonITILActor::OBSERVER];
        $visible = [];
        if (Session::haveRight($right, Ticket::READMY)) {
            $visible[] = [Ticket::getTable() . '.users_id_recipient' => $user];
            $visible[] = self::actorIn(Ticket::class, 'user', $user, $watchers);
        }
        if ($groups !== [] && Session::haveRight($right, Ticket::READGROUP)) {
            $visible[] = self::actorIn(Ticket::class, 'group', $groups, $watchers);
        }
        if (Session::haveRight($right, Ticket::READNEWTICKET)) {
            $visible[] = [Ticket::getTable() . '.status' => CommonITILObject::INCOMING];
        }
        if (Session::haveRight($right, Ticket::READASSIGN)) {
            $visible[] = self::actorIn(Ticket::class, 'user', $user, [CommonITILActor::ASSIGN]);
            if ($groups !== []) {
                $visible[] = self::actorIn(Ticket::class, 'group', $groups, [CommonITILActor::ASSIGN]);
            }
        }
        if (Session::haveRightsOr(TicketValidation::$rightname, TicketValidation::getValidateRights())) {
            $visible[] = [Ticket::getTable() . '.id' => new QuerySubQuery([
                'SELECT' => TicketValidation::getTable() . '.tickets_id',
                'FROM'   => TicketValidation::getTable(),
                'WHERE'  => TicketValidation::getTargetCriteriaForUser($user[0]),
            ])];
        }

        return $visible;
    }

    /**
     * Problèmes ou changements lisibles avec le seul droit « Voir les miens » : utilisateur ou un de
     * ses groupes, dans n'importe quel rôle. GLPI 11 montre aussi un changement à ses valideurs :
     * non repris ici (GLPI 12 ne le fait plus), le relevé montre alors moins, jamais plus.
     *
     * @param class-string<CommonITILObject> $itemtype
     * @return list<array<mixed>>
     */
    private static function ownItems(string $itemtype): array
    {
        if (!Session::haveRight($itemtype::$rightname, $itemtype::READMY)) {
            return [];
        }
        $roles = [CommonITILActor::REQUESTER, CommonITILActor::OBSERVER, CommonITILActor::ASSIGN];
        $visible = [self::actorIn($itemtype, 'user', [(int) Session::getLoginUserID()], $roles)];
        if (self::groups() !== []) {
            $visible[] = self::actorIn($itemtype, 'group', self::groups(), $roles);
        }

        return $visible;
    }

    /**
     * Éléments dont les coûts sont lisibles (droit sur les coûts et sur l'élément), ou null.
     *
     * @param class-string<CommonITILObject> $itemtype
     * @return array<mixed>|null
     */
    public static function costs(string $itemtype): ?array
    {
        $class = self::TYPES[$itemtype]['cost'];

        return $class::canView() ? self::items($itemtype) : null;
    }

    /**
     * Tâches lisibles : critères sur les tables de l'élément et de ses tâches (CommonITILTask::
     * canViewItem() : une tâche privée se lit avec le droit de voir les tâches privées, ou si
     * l'utilisateur l'a écrite, en est chargé, ou si un de ses groupes en est chargé), ou null.
     *
     * @param class-string<CommonITILObject> $itemtype
     * @return array<mixed>|null
     */
    public static function tasks(string $itemtype): ?array
    {
        $class = self::TYPES[$itemtype]['task'];
        $where = $class::canView() ? self::items($itemtype) : null;
        if ($where === null || Session::haveRight($class::$rightname, CommonITILTask::SEEPRIVATE)) {
            return $where;
        }
        $table = self::table($itemtype, 'task');
        $user = (int) Session::getLoginUserID();
        $visible = [[$table . '.users_id' => $user], [$table . '.users_id_tech' => $user]];
        if (Session::haveRight($class::$rightname, CommonITILTask::SEEPUBLIC)) {
            $visible[] = [$table . '.is_private' => 0];
        }
        if (self::groups() !== []) {
            $visible[] = [$table . '.groups_id_tech' => self::groups()];
        }
        $where[] = ['OR' => $visible];

        return $where;
    }

    /**
     * Ce que l'utilisateur lit des coûts ('cost') ou des tâches ('task') d'un type : rien, une partie
     * (ses tickets, les tâches publiques...) ou tout. L'écran dit quand un total est partiel.
     *
     * @param class-string<CommonITILObject> $itemtype
     */
    public static function level(string $itemtype, string $kind): string
    {
        if (($kind === 'cost' ? self::costs($itemtype) : self::tasks($itemtype)) === null) {
            return self::NONE;
        }
        $full = Session::haveRight($itemtype::$rightname, $itemtype::READALL)
            && ($kind === 'cost' || Session::haveRight(CommonITILTask::$rightname, CommonITILTask::SEEPRIVATE));

        return $full ? self::FULL : self::PARTIAL;
    }

    /**
     * Entités à lire pour un client : l'entité et, si demandé, ses sous-entités, parmi les entités
     * actives de la session ; null si l'entité n'est pas accessible.
     *
     * @return list<int>|null
     */
    public static function scope(int $entity, bool $recursive): ?array
    {
        if (!Session::haveAccessToEntity($entity)) {
            return null;
        }
        if (!$recursive) {
            return [$entity];
        }
        $active = array_map('intval', $_SESSION['glpiactiveentities'] ?? []);

        return array_values(array_unique(array_intersect(
            array_map('intval', getSonsOf('glpi_entities', $entity)),
            $active
        )));
    }

    /**
     * @return list<int>
     */
    private static function groups(): array
    {
        return array_values(array_map('intval', $_SESSION['glpigroups'] ?? []));
    }
}
