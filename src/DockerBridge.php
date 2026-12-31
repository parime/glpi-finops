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

use CommonDBTM;
use DbUtils;
use Glpi\DBAL\QueryFunction;
use Plugin;

/**
 * Lecture de l'Inventaire Docker (issue #13, parime/glpi-docker-inventory) : hôtes, services, réservations et
 * consommation mesurée. Rien n'y est écrit et aucun de ses calculs n'est refait : le verdict « surdimensionné »
 * et les environnements sont les siens. Aucune connexion à Portainer, Kubernetes ou Proxmox.
 *
 * Le plugin est facultatif : absent, inactif ou antérieur à la version 0.33.0 (réservations), il n'y a rien à lire.
 *
 * @phpstan-import-type Reserved from ContainerCostMath
 * @phpstan-type Node array{id: int, hostname: string, computers_id: int, connection: int, services: array<int, int>}
 */
final class DockerBridge
{
    public const PLUGIN = 'dockerinventory';
    /** Première version qui enregistre les réservations et la consommation des services. */
    public const MIN_VERSION = '0.33.0';

    private const PREFIX = 'glpi_plugin_dockerinventory_';
    public const SERVICES = self::PREFIX . 'services';
    public const NODES = self::PREFIX . 'nodes';
    public const PLACEMENT = self::PREFIX . 'services_nodes';
    public const USAGES = self::PREFIX . 'serviceusages';
    public const CONNECTIONS = self::PREFIX . 'connections';

    private const FK_CONNECTION = 'plugin_dockerinventory_connections_id';
    private const FK_SERVICE = 'plugin_dockerinventory_services_id';
    private const FK_NODE = 'plugin_dockerinventory_nodes_id';

    /** Colonnes lues : une seule absente, et la version installée ne convient pas. */
    public const COLUMNS = [
        self::SERVICES    => [
            'name', 'kind', 'stack_name', self::FK_CONNECTION, 'endpoint_uid', 'appliances_id', 'running_replicas',
            'resources', 'sizing_status', 'is_retired',
        ],
        self::NODES       => ['hostname', 'role', 'computers_id', self::FK_CONNECTION, 'endpoint_uid', 'is_retired',
            'last_seen'],
        self::PLACEMENT   => [self::FK_SERVICE, self::FK_NODE, 'running_tasks'],
        self::USAGES      => [self::FK_SERVICE, 'samples', 'cpu_samples', 'cpu_max', 'mem_max'],
        self::CONNECTIONS => ['entities_id', 'is_recursive'],
    ];

    public const OVERSIZED = 'oversized';
    /** Hôte Docker autonome : il porte tous les services de son environnement. */
    private const STANDALONE = 'standalone';
    /** Conteneur LXC de Proxmox VE : une machine, avec son propre coût dans FinOps. */
    private const LXC = 'lxc';

    public const CLASSES = [
        'service' => 'GlpiPlugin\Dockerinventory\Service',
        'drift'   => 'GlpiPlugin\Dockerinventory\ServiceDrift',
    ];

    /**
     * @param array<string, string> $classes Remplacées dans les tests seulement.
     */
    public function __construct(
        private readonly ?bool $active = null,
        private readonly array $classes = self::CLASSES
    ) {
    }

    public function isActive(): bool
    {
        return $this->active ?? Plugin::isPluginActive(self::PLUGIN);
    }

    /** La version installée donne-t-elle tout ce qui est lu ici ? */
    public function isSupported(): bool
    {
        global $DB;

        if (!$this->isActive() || !is_a($this->classes['service'], CommonDBTM::class, true)) {
            return false;
        }
        foreach (self::COLUMNS as $table => $columns) {
            if (!$DB->tableExists($table)) {
                return false;
            }
            foreach ($columns as $column) {
                if (!$DB->fieldExists($table, $column)) {
                    return false;
                }
            }
        }

        return true;
    }

    /** La session peut-elle lire les services de l'Inventaire Docker ? */
    public function canRead(): bool
    {
        return $this->isSupported() && (bool) $this->classes['service']::canView();
    }

    /** Un hôte actif de l'inventaire est-il cet ordinateur ? */
    public function hasHost(int $computersId): bool
    {
        return $computersId > 0 && $this->canRead()
            && countElementsInTable(self::NODES, ['computers_id' => $computersId, 'is_retired' => 0]) > 0;
    }

    /**
     * Services actifs, sans contrôle des droits : ceux que la session ne peut pas lire comptent dans la part
     * réservée d'un hôte, mais ne doivent être montrés nulle part (voir readable()).
     *
     * @return array<int, array{name: string, stack: string, appliances_id: int, running: int, place: string,
     *     reserved: Reserved|null, is_oversized: bool}>
     */
    public function services(): array
    {
        global $DB;

        $services = [];
        $iterator = $DB->request([
            'SELECT' => ['id', ...self::COLUMNS[self::SERVICES]],
            'FROM'   => self::SERVICES,
            'WHERE'  => ['is_retired' => 0, ['kind' => ['<>', self::LXC]]],
            'ORDER'  => ['stack_name', 'name', 'id'],
        ]);
        foreach ($iterator as $row) {
            $services[(int) $row['id']] = [
                'name'          => (string) $row['name'],
                'stack'         => (string) $row['stack_name'],
                'appliances_id' => (int) $row['appliances_id'],
                'running'       => (int) $row['running_replicas'],
                'place'         => self::place($row),
                'reserved'      => ContainerCostMath::reserved($row['resources']),
                'is_oversized'  => $row['sizing_status'] === self::OVERSIZED,
            ];
        }

        return $services;
    }

    /**
     * Services que la session peut lire, avec leurs droits et leurs entités dans l'Inventaire Docker.
     *
     * @param list<int> $ids
     * @return array<int, CommonDBTM>
     */
    public function readable(array $ids): array
    {
        return ItemLoader::readable($this->classes['service'], $ids);
    }

    /**
     * Hôtes actifs, avec les instances en cours de chaque service. Le plus récemment vu d'abord.
     *
     * @param array<int, array{running: int, place: string, ...}> $services Voir services().
     * @return array<int, Node>
     */
    public function nodes(array $services): array
    {
        global $DB;

        $standalone = [];
        foreach ($services as $id => $service) {
            $standalone[$service['place']][$id] = max(0, $service['running']);
        }
        $nodes = [];
        $isStandalone = [];
        $iterator = $DB->request([
            'SELECT' => ['id', ...self::COLUMNS[self::NODES]],
            'FROM'   => self::NODES,
            'WHERE'  => ['is_retired' => 0],
            'ORDER'  => ['last_seen DESC', 'id DESC'],
        ]);
        foreach ($iterator as $row) {
            $nodes[(int) $row['id']] = [
                'id'           => (int) $row['id'],
                'hostname'     => (string) $row['hostname'],
                'computers_id' => (int) $row['computers_id'],
                'connection'   => (int) $row[self::FK_CONNECTION],
                'services'     => $row['role'] === self::STANDALONE ? $standalone[self::place($row)] ?? [] : [],
            ];
            $isStandalone[(int) $row['id']] = $row['role'] === self::STANDALONE;
        }
        foreach ($nodes === [] ? [] : $DB->request(['FROM' => self::PLACEMENT]) as $row) {
            $node = (int) $row[self::FK_NODE];
            $service = (int) $row[self::FK_SERVICE];
            if (isset($nodes[$node], $services[$service]) && !$isStandalone[$node]) {
                $nodes[$node]['services'][$service] = max(0, (int) $row['running_tasks']);
            }
        }

        return $nodes;
    }

    /**
     * Connexions des entités de la session : le nom d'un hôte sans ordinateur n'est montré que pour elles.
     *
     * @return list<int>
     */
    public function visibleConnections(): array
    {
        global $DB;

        $iterator = $DB->request([
            'SELECT' => 'id',
            'FROM'   => self::CONNECTIONS,
            'WHERE'  => (new DbUtils())->getEntitiesRestrictCriteria(self::CONNECTIONS, '', '', true),
        ]);

        return array_map('intval', array_column(iterator_to_array($iterator, false), 'id'));
    }

    /**
     * Plus haute consommation mesurée d'une instance, sur l'historique gardé par l'Inventaire Docker.
     *
     * @param list<int> $ids
     * @return array<int, array{samples: int, cpu_samples: int, cpu: int, memory: int}>
     */
    public function usages(array $ids): array
    {
        global $DB;

        $usages = [];
        $iterator = $ids === [] ? [] : $DB->request([
            'SELECT'  => [
                self::FK_SERVICE,
                QueryFunction::sum('samples', false, 'samples_total'),
                QueryFunction::sum('cpu_samples', false, 'cpu_samples_total'),
                QueryFunction::max('cpu_max', 'cpu_peak'),
                QueryFunction::max('mem_max', 'mem_peak'),
            ],
            'FROM'    => self::USAGES,
            'WHERE'   => [self::FK_SERVICE => $ids],
            'GROUPBY' => self::FK_SERVICE,
        ]);
        foreach ($iterator as $row) {
            $usages[(int) $row[self::FK_SERVICE]] = [
                'samples'     => (int) $row['samples_total'],
                'cpu_samples' => (int) $row['cpu_samples_total'],
                'cpu'         => (int) $row['cpu_peak'],
                'memory'      => (int) $row['mem_peak'],
            ];
        }

        return $usages;
    }

    /**
     * Applications présentes dans plusieurs environnements, telles que l'Inventaire Docker les rapproche.
     *
     * @return list<array{name: string, environments: array<string, list<int>>}> Services par environnement.
     */
    public function environments(): array
    {
        $class = $this->classes['drift'];
        if (!$this->canRead() || !method_exists($class, 'environments')) {
            return [];
        }
        $groups = [];
        foreach ($class::environments()['groups'] ?? [] as $group) {
            $environments = [];
            foreach ($group['environments'] ?? [] as $environment) {
                foreach ($environment['services'] ?? [] as $service) {
                    // L'identifiant n'est donné que dans l'adresse de la fiche.
                    parse_str((string) parse_url((string) ($service['url'] ?? ''), PHP_URL_QUERY), $query);
                    if (is_numeric($query['id'] ?? null)) {
                        $environments[(string) $environment['name']][] = (int) $query['id'];
                    }
                }
            }
            if (count($environments) > 1) {
                $groups[] = [
                    'name'         => implode(' / ', array_filter(
                        [(string) ($group['application'] ?? ''), (string) ($group['service'] ?? '')]
                    )),
                    'environments' => $environments,
                ];
            }
        }

        return $groups;
    }

    /**
     * Environnement Docker d'un service ou d'un hôte autonome.
     *
     * @param array<string, mixed> $row
     */
    private static function place(array $row): string
    {
        return $row[self::FK_CONNECTION] . '|' . $row['endpoint_uid'];
    }
}
