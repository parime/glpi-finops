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
use GlpiPlugin\Finops\Compat\Base\RecordBase;
use GlpiPlugin\Finops\Install\RecommendationTables;
use GlpiPlugin\Finops\Install\UnderusedTables;
use NotificationEvent;

/**
 * Alerte sur les ressources sous-utilisées (issue #262) : chaque jour, si la case est cochée dans la
 * configuration du plugin, les nouveaux constats de chaque entité partent dans une seule notification GLPI.
 *
 * Constats : ceux de la page Optimisation, sauf les « justifiés » avant leur date de revue, et les
 * recommandations à étudier d'AWS, d'Azure et de Google Cloud sur une ressource existante.
 * La table garde ce qui a été signalé ; un constat disparu en sort, il sera donc signalé s'il revient.
 *
 * @phpstan-type Finding array{entities_id: int, resources_id: int, recommendations_id: int,
 *     detection: string, resource: string, provider: string, saving: float|null, currency: string}
 */
class UnderusedAlert extends RecordBase
{
    public const RIGHTNAME = Menu::RIGHTNAME;

    public const CRON_NAME = 'underusedalerts';
    public const EVENT = 'underused_resources';
    public const RECOMMENDATION = 'recommendation';

    /**
     * Actions d'AWS sur une ressource existante, sans achat ni changement d'architecture
     * (https://docs.aws.amazon.com/cost-management/latest/APIReference/API_CostOptimizationHub_Recommendation.html).
     */
    private const AWS_ACTIONS = ['Stop', 'Delete', 'Rightsize', 'ScaleIn'];
    /** Google Cloud : ni prise en charge, ni terminée, ni écartée chez Google (RecommendationStateInfo.State). */
    private const GCP_NEW = 'ACTIVE';

    public static function getTypeName($nb = 0)
    {
        return _n('Under-used resources alert', 'Under-used resources alerts', $nb, 'finops');
    }

    /**
     * @return string
     */
    public static function getIcon()
    {
        return 'ti ti-zzz';
    }

    /**
     * @param bool $full
     *
     * @return string
     */
    public static function getFormURL($full = true)
    {
        return Menu::url(Menu::TAB_OPTIMIZATION, [], (bool) $full);
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canPurge(): bool
    {
        return false;
    }

    /** Nom de l'événement, pour Configuration > Notifications. */
    public static function eventName(): string
    {
        return __('New under-used resources', 'finops');
    }

    /** Alerte cochée dans la configuration du plugin, et notifications activées dans GLPI. */
    public static function isOn(): bool
    {
        global $CFG_GLPI;

        return Config::load()['underused_notify'] === '1' && !empty($CFG_GLPI['use_notifications']);
    }

    /**
     * Signale les nouveaux constats de toutes les entités : une notification par entité.
     *
     * @phpstan-impure
     * @return array{found: int, added: int, notified: int}
     */
    public static function send(?string $today = null): array
    {
        global $DB;

        if (!self::isOn()) {
            return ['found' => 0, 'added' => 0, 'notified' => 0];
        }
        $current = [];
        foreach ([...self::findings($today), ...self::recommendations()] as $finding) {
            $current[self::key($finding['resources_id'], $finding['recommendations_id'], $finding['detection'])]
                = $finding;
        }
        $gone = [];
        $known = [];
        foreach ($DB->request(['FROM' => UnderusedTables::ALERTS]) as $row) {
            $key = self::key(
                (int) $row['plugin_finops_resources_id'],
                (int) $row['plugin_finops_providerrecommendations_id'],
                (string) $row['detection']
            );
            if (!isset($current[$key])) {
                $gone[] = (int) $row['id'];
            }
            $known[$key] = true;
        }
        foreach (array_chunk($gone, 500) as $ids) {
            $DB->delete(UnderusedTables::ALERTS, ['id' => $ids]);
        }

        $byEntity = [];
        foreach (array_diff_key($current, $known) as $finding) {
            $byEntity[$finding['entities_id']][] = $finding;
        }
        $added = 0;
        foreach ($byEntity as $entity => $findings) {
            $first = 0;
            foreach ($findings as $finding) {
                $DB->insert(UnderusedTables::ALERTS, [
                    'entities_id'                              => $entity,
                    'plugin_finops_resources_id'               => $finding['resources_id'],
                    'plugin_finops_providerrecommendations_id' => $finding['recommendations_id'],
                    'detection'                                => $finding['detection'],
                    'date_creation' => $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s'),
                ]);
                $first = $first ?: (int) $DB->insertId();
                $added++;
            }
            $alert = new self();
            if ($alert->getFromDB($first)) {
                usort($findings, static fn (array $a, array $b): int => (float) $b['saving'] <=> (float) $a['saving']);
                NotificationEvent::raiseEvent(self::EVENT, $alert, ['entities_id' => $entity, 'findings' => $findings]);
            }
        }

        return ['found' => count($current), 'added' => $added, 'notified' => count($byEntity)];
    }

    /**
     * @return array<string, string>
     */
    public static function cronInfo(string $name): array
    {
        return $name === self::CRON_NAME
            ? ['description' => __('Sends the new under-used resources, if the alert is turned on', 'finops')]
            : [];
    }

    public static function cronUnderusedalerts(CronTask $task): int
    {
        $result = self::send();
        $task->addVolume($result['added']);

        return $result['added'] > 0 ? 1 : 0;
    }

    /**
     * @return list<Finding>
     */
    private static function findings(?string $today): array
    {
        $findings = [];
        foreach (Underused::scan($today, [], false)['findings'] as $finding) {
            if ($finding['status'] === Underused::STATUS_JUSTIFIED) {
                continue;
            }
            $findings[] = [
                'entities_id'        => (int) $finding['entities_id'],
                'resources_id'       => (int) $finding['id'],
                'recommendations_id' => 0,
                'detection'          => (string) $finding['detection'],
                'resource'           => (string) $finding['resource'],
                'provider'           => (string) $finding['provider'],
                'saving'             => (float) $finding['saving'],
                'currency'           => (string) $finding['currency'],
            ];
        }

        return $findings;
    }

    /**
     * Recommandations à étudier sur une ressource existante. Azure : identifiant complet d'une ressource
     * (« /providers/ ») ; un achat de réservation porte sur l'abonnement.
     *
     * @return list<Finding>
     */
    private static function recommendations(): array
    {
        global $DB;

        $findings = [];
        $iterator = $DB->request([
            'FROM'  => RecommendationTables::RECOMMENDATIONS,
            'WHERE' => [
                'is_active' => 1,
                'status'    => RecommendationMath::STATUS_REVIEW,
                ['OR' => [
                    ['source' => ProviderRecommendation::SOURCE_AWS, 'action' => self::AWS_ACTIONS],
                    [
                        'source'   => ProviderRecommendation::SOURCE_AZURE,
                        'resource' => ['LIKE', '/subscriptions/%/providers/%'],
                    ],
                    ['source' => ProviderRecommendation::SOURCE_GCP, 'provider_status' => self::GCP_NEW],
                ]],
            ],
        ]);
        foreach ($iterator as $row) {
            $findings[] = [
                'entities_id'        => (int) $row['entities_id'],
                'resources_id'       => 0,
                'recommendations_id' => (int) $row['id'],
                'detection'          => self::RECOMMENDATION,
                'resource'           => (string) $row['resource'],
                'provider'           => (string) $row['provider'],
                'saving'             => $row['monthly_savings'] === null ? null : (float) $row['monthly_savings'],
                'currency'           => (string) $row['currency'],
            ];
        }

        return $findings;
    }

    private static function key(int $resource, int $recommendation, string $detection): string
    {
        return $resource . '|' . $recommendation . '|' . $detection;
    }
}
