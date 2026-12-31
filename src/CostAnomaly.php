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

use CronTask;
use DateTimeImmutable;
use DbUtils;
use GlpiPlugin\Finops\Compat\Base\RecordBase;
use GlpiPlugin\Finops\Install\AnomalyTables;
use GlpiPlugin\Finops\Install\CostTables;
use GlpiPlugin\Finops\Outscale\OutscaleCostReader;
use GlpiPlugin\Finops\Scaleway\ScalewayCostReader;
use NotificationEvent;
use Session;

/**
 * Anomalie de coût (issue #18) : hausse brutale du coût d'un jour pour une série (entité,
 * fournisseur, service, devise), calculée par AnomalyMath sur les coûts importés. Les anomalies sont
 * recalculées par la tâche automatique quotidienne (toutes les entités) ou depuis la page
 * Gestion > FinOps > Anomalies (entités de la session seulement), sur les DETECT_DAYS derniers jours :
 * une anomalie qui ne tient plus (coûts réimportés ou supprimés, seuil modifié) disparaît, une
 * nouvelle est ajoutée et, si la notification est activée dans la configuration, signalée.
 */
class CostAnomaly extends RecordBase
{
    public const RIGHTNAME = Menu::RIGHTNAME;

    public const CRON_NAME = 'costanomalies';
    public const EVENT = 'cost_anomaly';

    /** Jours recalculés à chaque détection, jusqu'à aujourd'hui inclus. */
    public const DETECT_DAYS = 31;
    /** Jours affichés sur la page, et jours comptés par la carte du tableau de bord. */
    public const LIST_DAYS = 90;
    public const CARD_DAYS = 30;
    public const MAX_ROWS = 200;
    /** Notifications envoyées au plus par détection (import d'un long historique). */
    public const MAX_NOTIFICATIONS = 20;

    public static function getTypeName($nb = 0)
    {
        return _n('Cost anomaly', 'Cost anomalies', $nb, 'finops');
    }

    /**
     * @return string
     */
    public static function getIcon()
    {
        return 'ti ti-activity-heartbeat';
    }

    /**
     * @param bool $full
     *
     * @return string
     */
    public static function getFormURL($full = true)
    {
        return Menu::url(Menu::TAB_ANOMALIES, [], (bool) $full);
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canPurge(): bool
    {
        return false;
    }

    /**
     * Nom de l'événement, pour Configuration > Notifications.
     */
    public static function eventName(): string
    {
        return __('Sudden cost increase', 'finops');
    }

    /**
     * Réglages de la détection, lus dans la configuration du plugin.
     *
     * @return array{factor: float, window: int, min_amount: float, notify: bool}
     */
    public static function settings(): array
    {
        return AnomalyMath::settings(Config::load());
    }

    /**
     * Recalcule les anomalies des DETECT_DAYS derniers jours.
     *
     * @param string|null $today            Jour de référence (Y-m-d), aujourd'hui par défaut.
     * @param bool        $sessionEntities  true : entités de la session seulement (page) ; false :
     *                                      toutes les entités (tâche automatique).
     * @return array{series: int, found: int, added: int, removed: int, notified: int}
     */
    public static function detect(?string $today = null, bool $sessionEntities = true): array
    {
        global $DB;

        $settings = self::settings();
        $day = new DateTimeImmutable($today ?? date('Y-m-d'));
        $to = $day->format('Y-m-d');
        $from = $day->modify('-' . (self::DETECT_DAYS - 1) . ' days')->format('Y-m-d');
        $readFrom = $day->modify('-' . (self::DETECT_DAYS - 1 + $settings['window']) . ' days')->format('Y-m-d');

        $linesScope = $sessionEntities ? self::entityWhere(CostTables::LINES) : [];
        $series = [];
        $iterator = $DB->request([
            'SELECT'  => ['entities_id', 'provider', 'service', 'currency', 'usage_date', 'SUM' => 'cost AS total'],
            'FROM'    => CostTables::LINES,
            'WHERE'   => array_merge($linesScope, [
                ['usage_date' => ['>=', $readFrom]],
                ['usage_date' => ['<=', $to]],
                // Scaleway et OUTSCALE ne donnent que des cumuls mensuels : aucun jour à comparer aux précédents.
                ['NOT' => ['provider' => [ScalewayCostReader::PROVIDER, OutscaleCostReader::PROVIDER]]],
            ]),
            'GROUPBY' => ['entities_id', 'provider', 'service', 'currency', 'usage_date'],
        ]);
        foreach ($iterator as $row) {
            $key = self::seriesKey($row);
            $series[$key]['fields'] ??= [
                'entities_id' => (int) $row['entities_id'],
                'provider'    => (string) $row['provider'],
                'service'     => (string) $row['service'],
                'currency'    => (string) $row['currency'],
            ];
            $series[$key]['daily'][(string) $row['usage_date']] = (float) $row['total'];
        }

        $found = [];
        foreach ($series as $key => $data) {
            foreach (AnomalyMath::detect($data['daily'], $settings, $from, $to) as $anomaly) {
                $found[$key . '|' . $anomaly['date']] = $data['fields'] + [
                    'usage_date' => $anomaly['date'],
                    'amount'     => $anomaly['amount'],
                    'baseline'   => $anomaly['baseline'],
                    'scale'      => $anomaly['scale'],
                    'score'      => $anomaly['score'],
                ];
            }
        }

        // Anomalies déjà enregistrées sur la même période et les mêmes entités.
        $existing = [];
        $iterator = $DB->request([
            'FROM'  => AnomalyTables::ANOMALIES,
            'WHERE' => array_merge($sessionEntities ? self::entityWhere(AnomalyTables::ANOMALIES) : [], [
                ['usage_date' => ['>=', $from]],
                ['usage_date' => ['<=', $to]],
            ]),
        ]);
        foreach ($iterator as $row) {
            $existing[self::seriesKey($row) . '|' . $row['usage_date']] = (int) $row['id'];
        }

        $removed = array_values(array_diff_key($existing, $found));
        if ($removed !== []) {
            $DB->delete(AnomalyTables::ANOMALIES, ['id' => $removed]);
        }
        $added = 0;
        $notified = 0;
        foreach ($found as $key => $values) {
            if (isset($existing[$key])) {
                $DB->update(AnomalyTables::ANOMALIES, array_intersect_key(
                    $values,
                    array_flip(['amount', 'baseline', 'scale', 'score'])
                ), ['id' => $existing[$key]]);
                continue;
            }
            $DB->insert(AnomalyTables::ANOMALIES, $values + ['date_creation' => $_SESSION['glpi_currenttime']
                ?? date('Y-m-d H:i:s')]);
            $added++;
            if ($settings['notify'] && $notified < self::MAX_NOTIFICATIONS) {
                $item = new self();
                if ($item->getFromDB((int) $DB->insertId())) {
                    NotificationEvent::raiseEvent(self::EVENT, $item, ['entities_id' => $values['entities_id']]);
                    $notified++;
                }
            }
        }

        return [
            'series'   => count($series),
            'found'    => count($found),
            'added'    => $added,
            'removed'  => count($removed),
            'notified' => $notified,
        ];
    }

    /**
     * Anomalies des LIST_DAYS derniers jours, dans les entités de la session, les plus récentes et
     * les plus fortes d'abord.
     *
     * @return array{rows: list<array<string, mixed>>, total: int}
     */
    public static function listing(?string $today = null, string $severity = ''): array
    {
        global $DB;

        $factor = self::settings()['factor'];
        $day = new DateTimeImmutable($today ?? date('Y-m-d'));
        $where = array_merge(self::entityWhere(AnomalyTables::ANOMALIES), [
            ['usage_date' => ['>=', $day->modify('-' . (self::LIST_DAYS - 1) . ' days')->format('Y-m-d')]],
            ['usage_date' => ['<=', $day->format('Y-m-d')]],
        ]);
        if ($severity === AnomalyMath::SEVERITY_STRONG) {
            $where[] = ['score' => ['>=', 2 * $factor]];
        } elseif ($severity === AnomalyMath::SEVERITY_MODERATE) {
            $where[] = ['score' => ['<', 2 * $factor]];
        }
        $total = countElementsInTable(AnomalyTables::ANOMALIES, $where);
        $rows = [];
        $iterator = $DB->request([
            'FROM'  => AnomalyTables::ANOMALIES,
            'WHERE' => $where,
            'ORDER' => ['usage_date DESC', 'score DESC', 'id DESC'],
            'LIMIT' => self::MAX_ROWS,
        ]);
        foreach ($iterator as $row) {
            $amount = (float) $row['amount'];
            $baseline = (float) $row['baseline'];
            $rows[] = [
                'id'          => (int) $row['id'],
                'entity'      => \Dropdown::getDropdownName('glpi_entities', (int) $row['entities_id']),
                'provider'    => (string) $row['provider'],
                'service'     => (string) $row['service'],
                'currency'    => (string) $row['currency'],
                'usage_date'  => (string) $row['usage_date'],
                'amount'      => $amount,
                'baseline'    => $baseline,
                'increase'    => $amount - $baseline,
                // Multiple de la référence, sans objet si la référence est nulle.
                'multiple'    => $baseline > 0 ? round($amount / $baseline, 1) : null,
                'score'       => (float) $row['score'],
                'severity'    => AnomalyMath::severity((float) $row['score'], $factor),
            ];
        }

        return ['rows' => $rows, 'total' => $total];
    }

    /**
     * Nombre d'anomalies des CARD_DAYS derniers jours dans les entités de la session (carte du
     * tableau de bord) : un nombre, jamais une somme de montants.
     */
    public static function recentCount(?string $today = null): int
    {
        $day = new DateTimeImmutable($today ?? date('Y-m-d'));

        return countElementsInTable(AnomalyTables::ANOMALIES, array_merge(self::entityWhere(AnomalyTables::ANOMALIES), [
            ['usage_date' => ['>=', $day->modify('-' . (self::CARD_DAYS - 1) . ' days')->format('Y-m-d')]],
            ['usage_date' => ['<=', $day->format('Y-m-d')]],
        ]));
    }

    /**
     * @return array<string, string>
     */
    public static function cronInfo(string $name): array
    {
        return $name === self::CRON_NAME
            ? ['description' => __('Detects the sudden cost increases in the imported costs', 'finops')]
            : [];
    }

    public static function cronCostanomalies(CronTask $task): int
    {
        $result = self::detect(null, false);
        $task->addVolume($result['added']);
        if ($result['series'] === 0) {
            return 0;
        }
        $task->log(sprintf(
            __('%1$d cost series checked, %2$d new anomalies', 'finops'),
            $result['series'],
            $result['added']
        ));

        return 1;
    }

    /**
     * @return array<int|string, mixed>
     */
    private static function entityWhere(string $table): array
    {
        return (new DbUtils())->getEntitiesRestrictCriteria($table, '', '', false);
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function seriesKey(array $row): string
    {
        return implode('|', [
            (int) $row['entities_id'],
            (string) $row['provider'],
            (string) $row['service'],
            (string) $row['currency'],
        ]);
    }
}
