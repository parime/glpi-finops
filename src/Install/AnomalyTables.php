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

use CronTask;
use GlpiPlugin\Finops\CostAnomaly;
use Migration;
use Notification;
use Notification_NotificationTemplate;
use NotificationTarget;
use NotificationTemplate;
use NotificationTemplateTranslation;

/**
 * Anomalies de coût (issue #18) : hausses brutales détectées par série quotidienne (entité,
 * fournisseur, service, devise), tâche automatique quotidienne et notification GLPI facultative
 * (désactivée tant que la case de la page de configuration n'est pas cochée). Découvertes par
 * FeatureTablesRegistry.
 */
final class AnomalyTables implements FeatureTables
{
    public const ANOMALIES = 'glpi_plugin_finops_costanomalies';

    public static function install(string $keySign, string $charset, string $collation): void
    {
        global $DB;

        $options = "ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation} ROW_FORMAT=DYNAMIC";
        if (!$DB->tableExists(self::ANOMALIES)) {
            $DB->doQuery("CREATE TABLE `" . self::ANOMALIES . "` (
                `id` int {$keySign} NOT NULL AUTO_INCREMENT,
                `entities_id` int {$keySign} NOT NULL DEFAULT '0',
                `provider` varchar(64) NOT NULL DEFAULT '',
                `service` varchar(255) NOT NULL DEFAULT '',
                `currency` char(3) NOT NULL DEFAULT 'EUR',
                `usage_date` date NOT NULL,
                `amount` decimal(20,6) NOT NULL DEFAULT '0.000000',
                `baseline` decimal(20,6) NOT NULL DEFAULT '0.000000',
                `scale` decimal(20,6) NOT NULL DEFAULT '0.000000',
                `score` decimal(10,1) NOT NULL DEFAULT '0.0',
                `date_creation` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `unicity` (`entities_id`, `provider`, `service`, `currency`, `usage_date`),
                KEY `usage_date` (`usage_date`)
            ) {$options}");
        }

        // Tâche automatique quotidienne, et notification créée une seule fois : l'administrateur règle
        // ensuite le modèle et les destinataires dans Configuration > Notifications.
        CronTask::register(CostAnomaly::class, CostAnomaly::CRON_NAME, DAY_TIMESTAMP, [
            'comment' => 'Detects the sudden cost increases in the imported daily costs',
            'mode'    => CronTask::MODE_INTERNAL,
        ]);
        self::seedNotification();
    }

    /**
     * Modèle et notification « Anomalie de coût » ; destinataire par défaut : l'administrateur de
     * GLPI. Rien n'est recréé si la notification existe déjà.
     */
    private static function seedNotification(): void
    {
        if (countElementsInTable(Notification::getTable(), ['itemtype' => CostAnomaly::class]) > 0) {
            return;
        }
        $templateId = (int) (new NotificationTemplate())->add([
            'name'     => 'FinOps - Cost anomaly',
            'itemtype' => CostAnomaly::class,
            'comment'  => 'Sent by the FinOps anomaly detection task for each new sudden cost increase,'
                . ' when the notification is turned on in the plugin configuration.',
        ]);
        if ($templateId <= 0) {
            return;
        }
        $content = "##anomaly.action##\n\n"
            . "Provider: ##anomaly.provider##\n"
            . "Service: ##anomaly.service##\n"
            . "Entity: ##anomaly.entity##\n"
            . "Day: ##anomaly.date##\n"
            . "Cost of the day: ##anomaly.amount## ##anomaly.currency##\n"
            . "Usual daily cost (median): ##anomaly.baseline## ##anomaly.currency##\n"
            . "Score: ##anomaly.score##\n\n"
            . "Open the anomalies: ##anomaly.url##";
        (new NotificationTemplateTranslation())->add([
            'notificationtemplates_id' => $templateId,
            'language'                 => '',
            'subject'                  => '##anomaly.action## : ##anomaly.provider## ##anomaly.service##',
            'content_text'             => $content,
            'content_html'             => '',
        ]);
        $notificationId = (int) (new Notification())->add([
            'name'         => 'FinOps - Cost anomaly',
            'entities_id'  => 0,
            'is_recursive' => 1,
            'itemtype'     => CostAnomaly::class,
            'event'        => CostAnomaly::EVENT,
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
        (new NotificationTarget())->add([
            'items_id'         => Notification::GLOBAL_ADMINISTRATOR,
            'type'             => Notification::USER_TYPE,
            'notifications_id' => $notificationId,
        ]);
    }

    public static function migrate(Migration $migration): void
    {
    }

    public static function uninstall(Migration $migration): void
    {
        global $DB;

        CronTask::unregister('finops');
        $templates = array_map(
            'intval',
            array_column(iterator_to_array($DB->request([
                'SELECT' => ['id'],
                'FROM'   => NotificationTemplate::getTable(),
                'WHERE'  => ['itemtype' => CostAnomaly::class],
            ])), 'id')
        );
        if ($templates !== []) {
            $DB->delete(NotificationTemplateTranslation::getTable(), ['notificationtemplates_id' => $templates]);
            $DB->delete(Notification_NotificationTemplate::getTable(), ['notificationtemplates_id' => $templates]);
            $DB->delete(NotificationTemplate::getTable(), ['id' => $templates]);
        }
        $notifications = array_map(
            'intval',
            array_column(iterator_to_array($DB->request([
                'SELECT' => ['id'],
                'FROM'   => Notification::getTable(),
                'WHERE'  => ['itemtype' => CostAnomaly::class],
            ])), 'id')
        );
        if ($notifications !== []) {
            $DB->delete(NotificationTarget::getTable(), ['notifications_id' => $notifications]);
            $DB->delete(Notification_NotificationTemplate::getTable(), ['notifications_id' => $notifications]);
            $DB->delete(Notification::getTable(), ['id' => $notifications]);
        }
        $migration->dropTable(self::ANOMALIES);
    }

    public static function pluginClasses(): array
    {
        return [CostAnomaly::class];
    }
}
