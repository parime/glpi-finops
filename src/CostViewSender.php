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

use DateTimeImmutable;
use GlpiPlugin\Finops\Install\CostViewTables;
use Notification_NotificationTemplate;
use NotificationEvent;
use QueuedNotification;

/**
 * Envoi périodique des vues de coûts (issue #169), par la tâche automatique « costviewreports »,
 * désactivée à l'installation. Une notification GLPI par destinataire, calculée avec les droits de ce
 * destinataire au moment de l'envoi (CostViewAccess::forUser). Le journal retient chaque période : une
 * personne ne reçoit jamais deux fois la même, même si la tâche tourne plusieurs fois.
 */
final class CostViewSender
{
    public const CRON_NAME = 'costviewreports';
    public const EVENT = 'costview_report';

    public const NEVER = 'none';
    public const WEEKLY = 'weekly';
    public const MONTHLY = 'monthly';
    public const CLOSING = 'closing';
    public const FREQUENCIES = [self::NEVER, self::WEEKLY, self::MONTHLY, self::CLOSING];

    /** Envoi réservé puis confié à la file de GLPI : ces deux états ne sont jamais rejoués. */
    public const STATUS_PENDING = 'pending';
    public const STATUS_QUEUED = 'queued';
    /** Rien d'envoyé : réessayé au passage suivant, tant que la période dure. */
    public const STATUS_NO_RIGHT = 'no_right';
    public const STATUS_OWNER = 'owner';
    public const STATUS_EMPTY = 'empty';
    public const STATUS_NOT_QUEUED = 'not_queued';

    /** Durée de conservation du journal, en jours. */
    private const KEEP_DAYS = 400;

    /**
     * Période d'envoi en cours : semaine, mois, ou mois précédent pour l'envoi après clôture.
     */
    public static function periodKey(string $frequency, string $today): string
    {
        $date = new DateTimeImmutable($today);

        return match ($frequency) {
            self::WEEKLY  => $date->format('o-\WW'),
            self::MONTHLY => $date->format('Y-m'),
            self::CLOSING => 'closed-' . self::previousMonth($today),
            default       => '',
        };
    }

    private static function previousMonth(string $today): string
    {
        return CostViewReport::months(CostViewReport::PREVIOUS_MONTH, $today)[0];
    }

    /**
     * Les notifications par courriel sont-elles actives dans GLPI ?
     */
    public static function notificationsAreOn(): bool
    {
        global $CFG_GLPI;

        return !empty($CFG_GLPI['use_notifications']) && Notification_NotificationTemplate::hasActiveMode();
    }

    /**
     * Envoie les vues dont la période n'a pas encore été envoyée ($where en plus : tests).
     *
     * @param array<mixed> $where
     * @return array{views: int, queued: int, skipped: int}
     */
    public static function run(array $where = [], ?string $today = null): array
    {
        global $DB;

        $today ??= date('Y-m-d');
        $result = ['views' => 0, 'queued' => 0, 'skipped' => 0];
        $DB->delete(CostViewTables::SENDINGS, [
            ['date_creation' => ['<', date('Y-m-d H:i:s', time() - self::KEEP_DAYS * DAY_TIMESTAMP)]],
        ]);
        if (!self::notificationsAreOn()) {
            return $result;
        }
        $views = $DB->request([
            'FROM'  => CostViewTables::VIEWS,
            'WHERE' => ['frequency' => [self::WEEKLY, self::MONTHLY, self::CLOSING]] + $where,
            'ORDER' => 'id',
        ]);
        foreach ($views as $view) {
            if (
                $view['frequency'] === self::CLOSING
                && !ClosedMonth::isClosed((int) $view['entities_id'], self::previousMonth($today))
            ) {
                continue;
            }
            $result['views']++;
            $key = self::periodKey((string) $view['frequency'], $today);
            foreach (CostViewRecipients::userIds((int) $view['id']) as $userId) {
                $status = self::send($view, $userId, $key, $today);
                if ($status !== null) {
                    $result[$status === self::STATUS_QUEUED ? 'queued' : 'skipped']++;
                }
            }
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $view
     * @return string|null État de l'envoi, null si cette période est déjà partie.
     */
    private static function send(array $view, int $userId, string $key, string $today): ?string
    {
        global $DB;

        $where = [
            'plugin_finops_costviews_id' => (int) $view['id'],
            'users_id'                   => $userId,
            'period_key'                 => $key,
        ];
        $known = $DB->request(['FROM' => CostViewTables::SENDINGS, 'WHERE' => $where])->current();
        if ($known !== null && in_array($known['status'], [self::STATUS_PENDING, self::STATUS_QUEUED], true)) {
            return null;
        }
        $entities = CostViewAccess::forUser($view, $userId);
        $report = CostViewReport::build($view, $entities, $today);
        $status = match (true) {
            !CostViewAccess::ownerMaySend($view, $userId) => self::STATUS_OWNER,
            $entities === []                              => self::STATUS_NO_RIGHT,
            $report['rows'] === []                        => self::STATUS_EMPTY,
            default                                       => self::STATUS_PENDING,
        };
        // Réservé avant l'envoi : une interruption fait perdre un envoi, elle ne le double jamais.
        $DB->updateOrInsert(CostViewTables::SENDINGS, [
            'status'        => $status,
            'date_creation' => $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s'),
        ] + $where, $where);
        if ($status !== self::STATUS_PENDING) {
            return $status;
        }
        $status = self::notify((int) $view['id'], $userId, $report) ? self::STATUS_QUEUED : self::STATUS_NOT_QUEUED;
        $DB->update(CostViewTables::SENDINGS, ['status' => $status], $where);

        return $status;
    }

    /**
     * @param array<string, mixed> $report
     * @return bool Un message a-t-il été ajouté à la file d'attente des notifications ?
     */
    private static function notify(int $viewId, int $userId, array $report): bool
    {
        $view = new CostView();
        if (!$view->getFromDB($viewId)) {
            return false;
        }
        $queue = ['itemtype' => CostView::class, 'items_id' => $viewId, 'event' => self::EVENT];
        $before = countElementsInTable(QueuedNotification::getTable(), $queue);
        NotificationEvent::raiseEvent(self::EVENT, $view, [
            'entities_id'   => $view->getEntityID(),
            'recipients_id' => $userId,
            'report'        => $report,
        ]);

        return countElementsInTable(QueuedNotification::getTable(), $queue) > $before;
    }

    /**
     * Libellés des états du journal, avec la couleur du badge.
     *
     * @return array<string, array{label: string, kind: string}>
     */
    public static function statuses(): array
    {
        return [
            self::STATUS_QUEUED     => ['label' => __('Sent', 'finops'), 'kind' => 'ok'],
            self::STATUS_PENDING    => ['label' => __('Interrupted, not sent again', 'finops'), 'kind' => 'warning'],
            self::STATUS_NO_RIGHT   => [
                'label' => __('Not sent: account disabled or no right on these costs', 'finops'),
                'kind'  => 'warning',
            ],
            self::STATUS_OWNER      => [
                'label' => __('Not sent: the author of the view no longer has the right to send it', 'finops'),
                'kind'  => 'warning',
            ],
            self::STATUS_EMPTY      => [
                'label' => __('Not sent: no cost in the period', 'finops'),
                'kind'  => 'neutral',
            ],
            self::STATUS_NOT_QUEUED => [
                'label' => __('Not sent: no email address, or notification turned off', 'finops'),
                'kind'  => 'warning',
            ],
        ];
    }

    /**
     * Derniers envois d'une vue.
     *
     * @return list<array{date: string, user: string, period: string, status: string}>
     */
    public static function history(int $viewId, int $limit = 30): array
    {
        global $DB;

        $rows = [];
        $iterator = $DB->request([
            'FROM'  => CostViewTables::SENDINGS,
            'WHERE' => ['plugin_finops_costviews_id' => $viewId],
            'ORDER' => ['date_creation DESC', 'id DESC'],
            'LIMIT' => $limit,
        ]);
        foreach ($iterator as $row) {
            $rows[] = [
                'date'   => (string) $row['date_creation'],
                'user'   => getUserName((int) $row['users_id']),
                'period' => str_replace('closed-', '', (string) $row['period_key']),
                'status' => (string) $row['status'],
            ];
        }

        return $rows;
    }
}
