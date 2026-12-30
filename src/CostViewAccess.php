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

use Profile_User;
use Session;
use User;

/**
 * Périmètre de lecture d'une vue de coûts (issue #169) : les entités de la vue, réduites à celles que
 * la personne peut lire. À l'écran, celles de la session. Pour un envoi planifié, celles où un profil
 * du destinataire a le droit de lecture du plugin : dans une tâche automatique, Session::haveRight()
 * répond toujours oui, rien ici ne s'appuie donc sur la session.
 */
final class CostViewAccess
{
    /**
     * Entités de la vue, sous-entités comprises si elle les demande.
     *
     * @param array<string, mixed> $view
     * @return list<int>
     */
    public static function scope(array $view): array
    {
        $entity = (int) $view['entities_id'];
        if ((int) $view['is_recursive'] !== 1) {
            return [$entity];
        }

        return array_values(array_map('intval', getSonsOf('glpi_entities', $entity)));
    }

    /**
     * @param array<string, mixed> $view
     * @return list<int>
     */
    public static function forSession(array $view): array
    {
        if (!Session::haveRight(Menu::RIGHTNAME, READ)) {
            return [];
        }

        return self::common(self::scope($view), $_SESSION['glpiactiveentities'] ?? []);
    }

    /**
     * Entités de la vue dont cet utilisateur lit les coûts, d'après ses habilitations en base ; aucune
     * si son compte est désactivé, supprimé ou hors de ses dates de validité.
     *
     * @param array<string, mixed> $view
     * @return list<int>
     */
    public static function forUser(array $view, int $userId): array
    {
        if (!self::isActive($userId)) {
            return [];
        }

        return self::common(
            self::scope($view),
            Profile_User::getUserEntitiesForRight($userId, Menu::RIGHTNAME, READ)
        );
    }

    /**
     * L'auteur de la vue répond de ses envois : il lit toujours les coûts de l'entité de la vue et,
     * pour écrire à d'autres que lui, il a toujours le droit de modifier du plugin.
     *
     * @param array<string, mixed> $view
     */
    public static function ownerMaySend(array $view, int $userId): bool
    {
        $owner = (int) $view['users_id'];
        $right = $owner === $userId ? READ : UPDATE;

        return self::isActive($owner) && self::common(
            [(int) $view['entities_id']],
            Profile_User::getUserEntitiesForRight($owner, Menu::RIGHTNAME, $right)
        ) !== [];
    }

    public static function isActive(int $userId): bool
    {
        $user = new User();
        if ($userId <= 0 || !$user->getFromDB($userId)) {
            return false;
        }
        $now = $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s');
        $begin = (string) ($user->fields['begin_date'] ?? '');
        $end = (string) ($user->fields['end_date'] ?? '');

        return (int) $user->fields['is_active'] === 1
            && (int) $user->fields['is_deleted'] === 0
            && ($begin === '' || $begin <= $now)
            && ($end === '' || $end >= $now);
    }

    /**
     * @param list<int>    $scope
     * @param array<mixed> $readable
     * @return list<int>
     */
    private static function common(array $scope, array $readable): array
    {
        return array_values(array_intersect($scope, array_map('intval', $readable)));
    }
}
