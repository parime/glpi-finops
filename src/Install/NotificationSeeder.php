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

namespace GlpiPlugin\Finops\Install;

use Notification;
use Notification_NotificationTemplate;
use NotificationTarget;
use NotificationTemplate;
use NotificationTemplateTranslation;

/**
 * Notifications GLPI d'un objet du plugin (budgets, anomalies, forfaits de temps) : un modèle en
 * texte, une notification par événement avec ses destinataires par défaut, créés une seule fois
 * (l'administrateur les règle ensuite dans Configuration > Notifications), et retirés à la
 * désinstallation avec leurs traductions et cibles.
 */
final class NotificationSeeder
{
    /**
     * @param class-string           $itemtype
     * @param array{name: string, comment: string, subject: string, content: string} $template
     * @param array<string, string>  $events  Événement => nom de la notification.
     * @param list<int>              $targets Cibles « utilisateur » (Notification::USER_TYPE).
     */
    public static function seed(string $itemtype, array $template, array $events, array $targets): void
    {
        if (countElementsInTable(Notification::getTable(), ['itemtype' => $itemtype]) > 0) {
            return;
        }
        $templateId = (int) (new NotificationTemplate())->add([
            'name'     => $template['name'],
            'itemtype' => $itemtype,
            'comment'  => $template['comment'],
        ]);
        if ($templateId <= 0) {
            return;
        }
        (new NotificationTemplateTranslation())->add([
            'notificationtemplates_id' => $templateId,
            'language'                 => '',
            'subject'                  => $template['subject'],
            'content_text'             => $template['content'],
            'content_html'             => '',
        ]);
        foreach ($events as $event => $name) {
            self::add($itemtype, $templateId, $event, $name, $targets);
        }
    }

    /**
     * Ajoute un événement aux notifications déjà créées d'un objet, avec leur modèle ; rien s'il existe déjà.
     *
     * @param class-string $itemtype
     * @param list<int>    $targets
     */
    public static function addEvent(string $itemtype, string $event, string $name, array $targets): void
    {
        $templates = self::ids(NotificationTemplate::getTable(), $itemtype);
        $where = ['itemtype' => $itemtype, 'event' => $event];
        if ($templates !== [] && countElementsInTable(Notification::getTable(), $where) === 0) {
            self::add($itemtype, min($templates), $event, $name, $targets);
        }
    }

    /**
     * @param class-string $itemtype
     * @param list<int>    $targets
     */
    private static function add(string $itemtype, int $templateId, string $event, string $name, array $targets): void
    {
        $notificationId = (int) (new Notification())->add([
            'name'         => $name,
            'entities_id'  => 0,
            'is_recursive' => 1,
            'itemtype'     => $itemtype,
            'event'        => $event,
            'is_active'    => 1,
        ]);
        if ($notificationId <= 0) {
            return;
        }
        (new Notification_NotificationTemplate())->add([
            'notifications_id'         => $notificationId,
            'mode'                     => Notification_NotificationTemplate::MODE_MAIL,
            'notificationtemplates_id' => $templateId,
        ]);
        foreach ($targets as $target) {
            (new NotificationTarget())->add([
                'items_id'         => $target,
                'type'             => Notification::USER_TYPE,
                'notifications_id' => $notificationId,
            ]);
        }
    }

    /**
     * Retire les notifications, modèles, traductions et cibles d'un objet du plugin.
     *
     * @param class-string $itemtype
     */
    public static function remove(string $itemtype): void
    {
        global $DB;

        $templates = self::ids(NotificationTemplate::getTable(), $itemtype);
        if ($templates !== []) {
            $DB->delete(NotificationTemplateTranslation::getTable(), ['notificationtemplates_id' => $templates]);
            $DB->delete(Notification_NotificationTemplate::getTable(), ['notificationtemplates_id' => $templates]);
            $DB->delete(NotificationTemplate::getTable(), ['id' => $templates]);
        }
        $notifications = self::ids(Notification::getTable(), $itemtype);
        if ($notifications !== []) {
            $DB->delete(NotificationTarget::getTable(), ['notifications_id' => $notifications]);
            $DB->delete(Notification_NotificationTemplate::getTable(), ['notifications_id' => $notifications]);
            $DB->delete(Notification::getTable(), ['id' => $notifications]);
        }
    }

    /**
     * @return list<int>
     */
    private static function ids(string $table, string $itemtype): array
    {
        global $DB;

        $ids = [];
        foreach ($DB->request(['SELECT' => ['id'], 'FROM' => $table, 'WHERE' => ['itemtype' => $itemtype]]) as $row) {
            $ids[] = (int) $row['id'];
        }

        return $ids;
    }
}
