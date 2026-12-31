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
use InvalidArgumentException;

/**
 * Tâches automatiques du plugin, déclarées une seule fois (#46).
 *
 * register() les enregistre à chaque installation ou mise à jour : CronTask::register() du cœur
 * ignore une tâche déjà présente, les réglages de l'administrateur sont donc gardés.
 *
 * restoreAfterRefusedUninstall() : le cœur retire les tâches automatiques du plugin AVANT
 * d'appeler plugin_<clé>_uninstall(). Quand la sauvegarde échoue et que la désinstallation est
 * refusée, le plugin reste installé : ses tâches sont réenregistrées (réglages par défaut), sans
 * que ce réenregistrement puisse masquer le refus (aucune exception).
 *
 * FinOps : les tâches de ses fonctionnalités (AWS, Azure, OpenCost, budgets, anomalies, forfaits de
 * temps). Valeurs littérales (fréquences en secondes, états et modes de CronTask) : les tests
 * unitaires lisent TASKS sans GLPI ; BackupTest vérifie les noms (CRON_NAME des classes) et les
 * constantes du cœur.
 */
final class CronTasks
{
    /**
     * @var list<array{itemtype: string, name: string, frequency: int, options?: array<string, mixed>}>
     */
    public const TASKS = [
        // Lecture planifiée des coûts AWS, facultative et désactivée (appels payants) :
        // l'administrateur l'active dans Configuration > Actions automatiques et coche les comptes.
        [
            'itemtype'  => \GlpiPlugin\Finops\AwsAccount::class,
            'name'      => 'awscostexplorer',
            'frequency' => 604800, // WEEK_TIMESTAMP
            'options'   => [
                'comment' => 'Reads the AWS costs of the accounts marked for the scheduled read (paid calls)',
                'mode'    => 1, // CronTask::MODE_INTERNAL
                'state'   => 0, // CronTask::STATE_DISABLE
            ],
        ],
        // Lecture planifiée des coûts Azure, désactivée : elle n'appelle Azure que pour un mois
        // terminé pas encore lu ou un rapport en préparation.
        [
            'itemtype'  => \GlpiPlugin\Finops\AzureSubscription::class,
            'name'      => 'azurecostdetails',
            'frequency' => 3600, // HOUR_TIMESTAMP
            'options'   => [
                'comment' => 'Reads the Azure costs of the subscriptions marked for the scheduled read',
                'mode'    => 1, // CronTask::MODE_INTERNAL
                'state'   => 0, // CronTask::STATE_DISABLE
            ],
        ],
        // Alertes des budgets, une fois par jour.
        [
            'itemtype'  => \GlpiPlugin\Finops\CostBudget::class,
            'name'      => 'budgetalerts',
            'frequency' => 86400, // DAY_TIMESTAMP
            'options'   => [
                'comment' => 'Compares each FinOps budget with the imported costs and sends the alerts',
                'mode'    => 1, // CronTask::MODE_INTERNAL
            ],
        ],
        // Anomalies de coût, une fois par jour.
        [
            'itemtype'  => \GlpiPlugin\Finops\CostAnomaly::class,
            'name'      => 'costanomalies',
            'frequency' => 86400, // DAY_TIMESTAMP
            'options'   => [
                'comment' => 'Detects the sudden cost increases in the imported daily costs',
                'mode'    => 1, // CronTask::MODE_INTERNAL
            ],
        ],
        // Fichiers de coûts déposés dans un dossier ou un stockage objet (issue #24), chaque heure, désactivée :
        // l'administrateur l'active et coche les sources.
        [
            'itemtype'  => \GlpiPlugin\Finops\ImportSource::class,
            'name'      => 'costfiles',
            'frequency' => 3600, // HOUR_TIMESTAMP
            'options'   => [
                'comment' => 'Reads the new cost files of the folders and storages marked for the scheduled read',
                'mode'    => 1, // CronTask::MODE_INTERNAL
                'state'   => 0, // CronTask::STATE_DISABLE
            ],
        ],
        // Envoi des vues de coûts enregistrées (issue #169), une fois par jour, désactivé : une vue
        // part au plus une fois par période et par destinataire.
        [
            'itemtype'  => \GlpiPlugin\Finops\CostView::class,
            'name'      => 'costviewreports',
            'frequency' => 86400, // DAY_TIMESTAMP
            'options'   => [
                'comment' => 'Sends the saved FinOps cost views to their recipients, each with their own rights',
                'mode'    => 1, // CronTask::MODE_INTERNAL
                'state'   => 0, // CronTask::STATE_DISABLE
            ],
        ],
        // Licences Microsoft 365 (issue #172), une fois par jour, désactivée : l'administrateur l'active et
        // coche les locataires.
        [
            'itemtype'  => \GlpiPlugin\Finops\M365Tenant::class,
            'name'      => 'm365licenses',
            'frequency' => 86400, // DAY_TIMESTAMP
            'options'   => [
                'comment' => 'Reads the Microsoft 365 licenses of the tenants marked for the scheduled read',
                'mode'    => 1, // CronTask::MODE_INTERNAL
                'state'   => 0, // CronTask::STATE_DISABLE
            ],
        ],
        // Coûts Kubernetes lus par OpenCost (issue #131), une fois par jour, désactivée : l'administrateur
        // l'active et coche les clusters.
        [
            'itemtype'  => \GlpiPlugin\Finops\OpenCostCluster::class,
            'name'      => 'opencostallocation',
            'frequency' => 86400, // DAY_TIMESTAMP
            'options'   => [
                'comment' => 'Reads the Kubernetes costs of the OpenCost clusters marked for the scheduled read',
                'mode'    => 1, // CronTask::MODE_INTERNAL
                'state'   => 0, // CronTask::STATE_DISABLE
            ],
        ],
        // Recommandations d'économies d'AWS Cost Optimization Hub et d'Azure Advisor (issue #132),
        // une fois par jour, désactivée : l'administrateur l'active et coche les comptes.
        [
            'itemtype'  => \GlpiPlugin\Finops\ProviderRecommendation::class,
            'name'      => 'providerrecommendations',
            'frequency' => 86400, // DAY_TIMESTAMP
            'options'   => [
                'comment' => 'Reads the savings recommendations of the AWS accounts and Azure subscriptions marked '
                    . 'for it',
                'mode'    => 1, // CronTask::MODE_INTERNAL
                'state'   => 0, // CronTask::STATE_DISABLE
            ],
        ],
        // Alertes des forfaits de temps, une fois par jour.
        [
            'itemtype'  => \GlpiPlugin\Finops\TimeCredit::class,
            'name'      => 'timecreditalerts',
            'frequency' => 86400, // DAY_TIMESTAMP
            'options'   => [
                'comment' => 'Compares each FinOps time credit with the duration of the tasks and sends the alerts',
                'mode'    => 1, // CronTask::MODE_INTERNAL
            ],
        ],
        // Alerte sur les ressources sous-utilisées (issue #262), une fois par jour : sans effet tant que la
        // case de la configuration du plugin n'est pas cochée.
        [
            'itemtype'  => \GlpiPlugin\Finops\UnderusedAlert::class,
            'name'      => 'underusedalerts',
            'frequency' => 86400, // DAY_TIMESTAMP
            'options'   => [
                'comment' => 'Sends the new under-used resources of each entity, when the FinOps alert is turned on',
                'mode'    => 1, // CronTask::MODE_INTERNAL
            ],
        ],
        // Coûts unitaires : comptage des métriques et alertes, une fois par jour.
        [
            'itemtype'  => \GlpiPlugin\Finops\BusinessMetric::class,
            'name'      => 'unitcostalerts',
            'frequency' => 86400, // DAY_TIMESTAMP
            'options'   => [
                'comment' => 'Counts the FinOps business metrics taken from GLPI and sends the unit cost alerts',
                'mode'    => 1, // CronTask::MODE_INTERNAL
            ],
        ],
        // Plateformes de virtualisation sur site (issue #10), une fois par jour, désactivée : un coût par
        // jour demande une lecture par jour ; l'administrateur l'active et coche les plateformes.
        [
            'itemtype'  => \GlpiPlugin\Finops\VirtPlatform::class,
            'name'      => 'virtplatforms',
            'frequency' => 86400, // DAY_TIMESTAMP
            'options'   => [
                'comment' => 'Reads the virtual machines of the platforms marked for the scheduled read',
                'mode'    => 1, // CronTask::MODE_INTERNAL
                'state'   => 0, // CronTask::STATE_DISABLE
            ],
        ],
    ];

    /**
     * Enregistre les tâches ; renvoie le nombre de tâches créées (une tâche présente n'est pas
     * recréée).
     *
     * @param list<array{itemtype: string, name: string, frequency: int, options?: array<string, mixed>}> $tasks
     * @param (callable(string, string, int, array<string, mixed>): mixed)|null $registrar tests :
     *        CronTask::register() par défaut
     */
    public static function register(array $tasks = self::TASKS, ?callable $registrar = null): int
    {
        $registrar ??= static fn (string $itemtype, string $name, int $frequency, array $options): mixed
            => CronTask::register($itemtype, $name, $frequency, $options);
        $created = 0;
        foreach ($tasks as $task) {
            self::check($task);
            if ($registrar($task['itemtype'], $task['name'], $task['frequency'], $task['options'] ?? []) !== false) {
                $created++;
            }
        }

        return $created;
    }

    /**
     * Après une désinstallation refusée : tâches réenregistrées, jamais d'exception (le refus reste
     * l'erreur affichée ; à défaut, les tâches reviennent à la prochaine mise à jour).
     *
     * @param list<array{itemtype: string, name: string, frequency: int, options?: array<string, mixed>}> $tasks
     * @param (callable(string, string, int, array<string, mixed>): mixed)|null $registrar
     */
    public static function restoreAfterRefusedUninstall(array $tasks = self::TASKS, ?callable $registrar = null): int
    {
        try {
            return self::register($tasks, $registrar);
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * Déclaration valide : classe du plugin, nom de tâche simple, fréquence positive.
     *
     * @param array<string, mixed> $task
     */
    public static function check(array $task): void
    {
        $itemtype = $task['itemtype'] ?? null;
        $name = $task['name'] ?? null;
        $frequency = $task['frequency'] ?? null;
        if (
            !is_string($itemtype) || !str_starts_with($itemtype, 'GlpiPlugin\\Finops\\')
            || !is_string($name) || preg_match('/^[A-Za-z0-9_]+$/', $name) !== 1
            || !is_int($frequency) || $frequency <= 0
            || !is_array($task['options'] ?? [])
        ) {
            throw new InvalidArgumentException('Invalid automatic action declaration.');
        }
    }
}
