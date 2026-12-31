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

use DbUtils;
use GlpiPlugin\Finops\Install\CostTables;

/**
 * Ressources sous-utilisées (issue #8), Gestion > FinOps > Optimisation : constats recalculés à
 * chaque affichage sur les ressources et les coûts des entités de la session (UnderusedMath), avec
 * leur marquage « justifiée » (UnderusedReview) et leurs tickets proposés (UnderusedTicket).
 *
 * Rien ne se fait de soi-même : le plugin propose une action (économie estimée, ticket prérempli,
 * marquage justifié), une personne décide. Aucune ressource n'est arrêtée ni supprimée.
 */
final class Underused
{
    /** Lignes affichées au plus (les plus fortes économies d'abord). */
    public const MAX_ROWS = 500;

    public const STATUS_OPEN = 'open';
    public const STATUS_JUSTIFIED = 'justified';
    public const STATUS_REVIEW_DUE = 'review_due';

    /**
     * Libellé, icône, action proposée et couleur de chaque constat.
     *
     * @return array<string, array{label: string, icon: string, action: string, kind: string}>
     */
    public static function detections(): array
    {
        return [
            UnderusedMath::STOPPED => [
                'label'  => __('Stopped but still billed', 'finops'),
                'icon'   => 'ti ti-player-stop',
                'action' => __(
                    'Delete the machine or its disks once a backup is kept, or restart it if it is still needed.',
                    'finops'
                ),
                'kind'   => 'danger',
            ],
            UnderusedMath::UNATTACHED => [
                'label'  => __('Unattached disk', 'finops'),
                'icon'   => 'ti ti-database-off',
                'action' => __(
                    'Delete the disk after a last snapshot, or attach it to the machine that needs it.',
                    'finops'
                ),
                'kind'   => 'danger',
            ],
            UnderusedMath::UNUSED_IP => [
                'label'  => __('Reserved IP address not in use', 'finops'),
                'icon'   => 'ti ti-world-off',
                'action' => __('Release the address if no service depends on it.', 'finops'),
                'kind'   => 'warning',
            ],
            UnderusedMath::NO_USAGE => [
                'label'  => __('Billed without usage', 'finops'),
                'icon'   => 'ti ti-zzz',
                'action' => __('Check with the owner whether the resource is still needed, then remove it.', 'finops'),
                'kind'   => 'warning',
            ],
            UnderusedMath::LOW_CPU => [
                'label'  => __('Low CPU usage', 'finops'),
                'icon'   => 'ti ti-cpu',
                'action' => __('Move to a smaller size, or group the workload with another machine.', 'finops'),
                'kind'   => 'info',
            ],
        ];
    }

    /**
     * Signaux mesurables : libellé et étiquettes attendues.
     *
     * @return array<string, array{label: string, tags: string, source: string}>
     */
    public static function signalLabels(): array
    {
        return [
            UnderusedMath::SIGNAL_POWER => [
                'label'  => __('Power state', 'finops'),
                'tags'   => implode(', ', UnderusedMath::POWER_TAGS),
                'source' => __(
                    'Read automatically from Sangfor SCP and the virtualization platforms; in a CSV file, a tag '
                        . 'such as power=off.',
                    'finops'
                ),
            ],
            UnderusedMath::SIGNAL_ATTACHMENT => [
                'label'  => __('Attachment of disks and IP addresses', 'finops'),
                'tags'   => 'attached, state',
                'source' => __('Only from a CSV file: a tag such as attached=no or state=unattached.', 'finops'),
            ],
            UnderusedMath::SIGNAL_USAGE => [
                'label'  => __('Consumed quantity', 'finops'),
                'tags'   => implode(', ', UnderusedMath::USAGE_TAGS),
                'source' => __('Only from a CSV file: a tag such as usage=0 on each daily line.', 'finops'),
            ],
            UnderusedMath::SIGNAL_CPU => [
                'label'  => __('Average CPU usage (%)', 'finops'),
                'tags'   => implode(', ', UnderusedMath::CPU_TAGS),
                'source' => __('Only from a CSV file: a tag such as cpu_avg=3.5 on each daily line.', 'finops'),
            ],
        ];
    }

    /**
     * Ce que le plugin ne peut pas mesurer, quelles que soient les données importées.
     *
     * @return list<string>
     */
    public static function notMeasurable(): array
    {
        return [
            __('Memory usage, network traffic and disk activity: no source of the plugin reads them.', 'finops'),
            __(
                'CPU usage of the Sangfor SCP machines: the plugin reads their inventory and power state, '
                . 'not their performance figures.',
                'finops'
            ),
            __('State and usage of OVHcloud resources: the plugin reads the bills only.', 'finops'),
            __(
                'Idle databases, empty storage buckets and unused licences: only as billed without usage, '
                . 'when a CSV file gives the consumed quantity.',
                'finops'
            ),
        ];
    }

    /**
     * Constats des entités de la session.
     *
     * @param list<int> $resourceIds     restreint à ces ressources (vide : toutes)
     * @param bool      $sessionEntities false : toutes les entités (tâche automatique des alertes)
     * @return array{findings: list<array<string, mixed>>, coverage: array<string, int>, evaluated: int,
     *     settings: array{cpu_threshold: int, days: int, rightsizing: int}}
     */
    public static function scan(?string $today = null, array $resourceIds = [], bool $sessionEntities = true): array
    {
        global $DB;

        $today ??= date('Y-m-d');
        $settings = UnderusedMath::settings(Config::load());
        $recent = (new \DateTimeImmutable($today))->modify('-' . UnderusedMath::RECENT_DAYS . ' days')->format('Y-m-d');
        $span = max($settings['days'], UnderusedMath::COST_DAYS);
        $firstLine = (new \DateTimeImmutable($recent))->modify('-' . $span . ' days')->format('Y-m-d');

        $resourceTable = CostTables::RESOURCES;
        $entities = static fn (string $table): array => $sessionEntities
            ? (new DbUtils())->getEntitiesRestrictCriteria($table, '', '', false)
            : [];
        $where = $entities($resourceTable)
            + ['last_seen' => ['>=', $recent]];
        if ($resourceIds !== []) {
            $where['id'] = $resourceIds;
        }
        $resources = [];
        foreach ($DB->request(['FROM' => $resourceTable, 'WHERE' => $where]) as $row) {
            $key = $row['entities_id'] . "\x1F" . $row['provider'] . "\x1F" . $row['resource'];
            $resources[$key] = $row;
        }
        $coverage = array_fill_keys(UnderusedMath::SIGNALS, 0);
        if ($resources === []) {
            return ['findings' => [], 'coverage' => $coverage, 'evaluated' => 0, 'settings' => $settings];
        }

        // Lignes de coût récentes des mêmes entités, regroupées par ressource.
        $lineWhere = $entities(CostTables::LINES)
            + ['usage_date' => ['>=', $firstLine]];
        if ($resourceIds !== []) {
            $lineWhere['resource'] = array_values(array_unique(array_map(
                static fn (array $r): string => (string) $r['resource'],
                $resources
            )));
        }
        $lines = [];
        $iterator = $DB->request([
            'SELECT' => ['entities_id', 'provider', 'resource', 'usage_date', 'cost', 'currency', 'tags'],
            'FROM'   => CostTables::LINES,
            'WHERE'  => $lineWhere,
        ]);
        foreach ($iterator as $line) {
            $key = $line['entities_id'] . "\x1F" . $line['provider'] . "\x1F" . $line['resource'];
            if (!isset($resources[$key])) {
                continue;
            }
            $lines[$key][] = [
                'usage_date' => (string) $line['usage_date'],
                'cost'       => (float) $line['cost'],
                'currency'   => (string) $line['currency'],
                'tags'       => TagPolicy::decode($line['tags'] === null ? null : (string) $line['tags']),
            ];
        }

        $findings = [];
        foreach ($resources as $key => $row) {
            $resource = [
                'last_seen' => (string) $row['last_seen'],
                'service'   => (string) $row['service'],
                'resource'  => (string) $row['resource'],
                'tags'      => TagPolicy::decode(isset($row['tags']) ? (string) $row['tags'] : null),
            ];
            foreach (UnderusedMath::signals($resource, $lines[$key] ?? [], $settings['days']) as $signal => $present) {
                $coverage[$signal] += $present ? 1 : 0;
            }
            $finding = UnderusedMath::evaluate($resource, $lines[$key] ?? [], $settings, $today);
            if ($finding === null) {
                continue;
            }
            $findings[] = $finding + [
                'id'          => (int) $row['id'],
                'entities_id' => (int) $row['entities_id'],
                'entity'      => \Dropdown::getDropdownName('glpi_entities', (int) $row['entities_id']),
                'provider'    => (string) $row['provider'],
                'resource'    => (string) $row['resource'],
                'account'     => (string) $row['account'],
                'service'     => (string) $row['service'],
                'last_seen'   => (string) $row['last_seen'],
                'tags'        => $resource['tags'],
                'url'         => Menu::url(Menu::TAB_RESOURCES, ['id' => (int) $row['id']]),
            ];
        }
        usort($findings, static fn (array $a, array $b): int => [$b['saving'], $a['id']] <=> [$a['saving'], $b['id']]);

        return [
            'findings'  => self::withDecisions($findings, $today),
            'coverage'  => $coverage,
            'evaluated' => count($resources),
            'settings'  => $settings,
        ];
    }

    /**
     * Constat d'une seule ressource (ticket proposé), ou null.
     *
     * @return array<string, mixed>|null
     */
    public static function findingFor(int $resourceId, ?string $today = null): ?array
    {
        return self::scan($today, [$resourceId])['findings'][0] ?? null;
    }

    /**
     * Ajoute à chaque constat son marquage « justifiée » et ses tickets, et son statut : ouvert,
     * justifié (date de revue à venir) ou à revoir (date de revue passée).
     *
     * @param list<array<string, mixed>> $findings
     * @return list<array<string, mixed>>
     */
    private static function withDecisions(array $findings, string $today): array
    {
        if ($findings === []) {
            return [];
        }
        $ids = array_map(static fn (array $f): int => (int) $f['id'], $findings);
        $reviews = UnderusedReview::forResources($ids);
        $tickets = UnderusedTicket::forResources($ids);
        foreach ($findings as &$finding) {
            $key = $finding['id'] . "\x1F" . $finding['detection'];
            $review = $reviews[$key] ?? null;
            $finding['review'] = $review;
            $finding['status'] = match (true) {
                $review === null                  => self::STATUS_OPEN,
                $review['review_date'] > $today   => self::STATUS_JUSTIFIED,
                default                           => self::STATUS_REVIEW_DUE,
            };
            $finding['tickets'] = array_values(array_filter(
                $tickets[$finding['id']] ?? [],
                static fn (array $t): bool => $t['detection'] === $finding['detection']
            ));
            $finding['open_ticket'] = null;
            foreach ($finding['tickets'] as $ticket) {
                if ($ticket['is_open']) {
                    $finding['open_ticket'] = $ticket;
                    break;
                }
            }
        }
        unset($finding);

        return $findings;
    }

    /**
     * Chiffres de tête : constats à traiter (ouverts ou à revoir), économie mensuelle estimée par
     * devise, constats justifiés.
     *
     * @param list<array<string, mixed>> $findings
     * @return array{to_review: int, justified: int, review_due: int, savings: array<string, float>}
     */
    public static function summary(array $findings): array
    {
        $summary = ['to_review' => 0, 'justified' => 0, 'review_due' => 0, 'savings' => []];
        foreach ($findings as $finding) {
            if ($finding['status'] === self::STATUS_JUSTIFIED) {
                $summary['justified']++;
                continue;
            }
            $summary['to_review']++;
            if ($finding['status'] === self::STATUS_REVIEW_DUE) {
                $summary['review_due']++;
            }
            $currency = (string) $finding['currency'];
            $previous = $summary['savings'][$currency] ?? 0.0;
            $summary['savings'][$currency] = round($previous + (float) $finding['saving'], 2);
        }
        arsort($summary['savings']);

        return $summary;
    }

    /**
     * Constats filtrés pour l'affichage : à traiter (ouverts et à revoir) ou justifiés, d'un type ou
     * de tous.
     *
     * @param list<array<string, mixed>> $findings
     * @return list<array<string, mixed>>
     */
    public static function filter(array $findings, string $view, string $detection): array
    {
        return array_values(array_filter(
            $findings,
            static fn (array $f): bool => ($detection === '' || $f['detection'] === $detection)
                && ($view === self::STATUS_JUSTIFIED
                    ? $f['status'] === self::STATUS_JUSTIFIED
                    : $f['status'] !== self::STATUS_JUSTIFIED)
        ));
    }
}
