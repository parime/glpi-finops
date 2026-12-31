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

use Appliance;
use CommonDBTM;
use Computer;

/**
 * Coût des services conteneurisés d'un mois terminé (issue #13), Gestion > FinOps > Coûts > Services
 * conteneurisés. Lecture seule, sans réglage : l'inventaire vient de l'Inventaire Docker (DockerBridge), le coût des
 * hôtes de FinOps (HostCost), le partage de ContainerCostMath.
 *
 * Rien n'est ajouté aux coûts importés : la page montre à quoi sert un coût déjà compté. Un hôte lu par plusieurs
 * connexions n'est partagé qu'une fois. Ce qui empêche de calculer un coût est dit, jamais estimé.
 *
 * @phpstan-import-type Node from DockerBridge
 * @phpstan-import-type Host from HostCost
 * @phpstan-import-type Reserved from ContainerCostMath
 * @phpstan-type Row array{id: int, name: string, url: string, stack: string, application: array{name: string,
 *     url: string}|null, instances: int, cpu: int|null, memory: int|null, is_oversized: bool,
 *     costs: array<string, float>, oversized: array<string, float>, reasons: array<string, true>}
 */
final class ContainerCost
{
    public const MAX_ROWS = 500;
    public const MONTHS = 12;

    public const INACTIVE = 'inactive';
    public const TOO_OLD = 'too_old';
    public const FORBIDDEN = 'forbidden';
    public const READY = 'ready';

    /** Raisons d'un coût absent ou incomplet. */
    public const STOPPED = 'stopped';
    public const UNREAD = 'unread';
    public const UNRESERVED = 'unreserved';
    public const HALF_RESERVED = 'half_reserved';
    public const NO_HOST = 'no_host';
    public const UNLINKED = 'unlinked';
    public const NO_COST = 'no_cost';
    public const OUTSIDE = 'outside';
    public const NO_SIZE = 'no_size';
    public const DUPLICATE = 'duplicate';

    /** @var array<int, Row> Services que la session peut lire. */
    private array $rows = [];

    /** @var array<string, array{currency: string, total: float, services: float, oversized: float, other: float}> */
    private array $totals = [];

    private int $hiddenServices = 0;

    private function __construct(
        private readonly DockerBridge $docker,
        private readonly string $month,
        private readonly string $today
    ) {
    }

    /** Page des services d'un hôte ; vide si l'Inventaire Docker ne connaît pas cet ordinateur. */
    public static function urlForComputer(int $computersId, DockerBridge $docker = new DockerBridge()): string
    {
        return $docker->hasHost($computersId) ? Menu::url(Menu::TAB_CONTAINERS, ['host' => $computersId]) : '';
    }

    /**
     * @param int $host Ordinateur à montrer seul ; 0 : tous.
     * @return array<string, mixed>
     */
    public static function page(
        string $today,
        mixed $month = null,
        string $search = '',
        int $host = 0,
        DockerBridge $docker = new DockerBridge()
    ): array {
        $period = DependencyMath::bounds($today, self::MONTHS);
        $months = ServiceCostMath::months($period['from'], $period['to']);
        $month = in_array($month, $months, true) ? (string) $month : $months[0];
        $page = [
            'state'  => match (true) {
                !$docker->isActive()    => self::INACTIVE,
                !$docker->isSupported() => self::TOO_OLD,
                !$docker->canRead()     => self::FORBIDDEN,
                default                 => self::READY,
            },
            'month'  => $month,
            'months' => $months,
            'search' => $search,
            'host'   => $host,
            'min_version' => DockerBridge::MIN_VERSION,
        ];

        return $page['state'] === self::READY
            ? $page + (new self($docker, $month, $today))->content($search, $host) : $page;
    }

    /**
     * @return array<string, mixed>
     */
    private function content(string $search, int $host): array
    {
        $services = $this->docker->services();
        $nodes = $this->docker->nodes($services);
        if ($host > 0) {
            $nodes = array_filter($nodes, static fn (array $node): bool => $node['computers_id'] === $host);
            $services = array_intersect_key($services, array_replace([], ...array_column($nodes, 'services')));
        }
        $this->readServices($services);
        $connections = array_flip($this->docker->visibleConnections());
        /** @var array<int, Computer> $computers */
        $computers = ItemLoader::readable(Computer::class, array_column($nodes, 'computers_id'));
        $costs = HostCost::of(array_keys($computers), $this->month, $this->today);
        $usages = $this->docker->usages(array_keys(array_filter(
            $services,
            static fn (array $service): bool => $service['is_oversized']
        )));

        $hosts = [];
        $unlinked = [];
        $duplicates = [];
        $placed = [];
        foreach (self::byRichness($nodes, $services) as $node) {
            $placed += $node['services'];
            $computer = $node['computers_id'];
            if (!isset($computers[$computer])) {
                $this->explain(array_keys($node['services']), self::UNLINKED);
                if ($computer === 0 && isset($connections[$node['connection']])) {
                    $unlinked[] = $node['hostname'];
                }
                continue;
            }
            if (isset($hosts[$computer])) {
                // Même ordinateur lu par une autre connexion : son coût est déjà partagé.
                $duplicates[$computer] = ($duplicates[$computer] ?? 0) + 1;
                $this->explain(array_keys($node['services']), self::DUPLICATE);
                continue;
            }
            $hosts[$computer] = LinkedItem::present($computers[$computer])
                + $this->divide($node, $services, $costs[$computer], $usages);
        }
        foreach (array_diff_key($this->rows, $placed) as $id => $row) {
            $this->explain([$id], $services[$id]['running'] > 0 ? self::NO_HOST : self::STOPPED);
        }
        foreach ($duplicates as $computer => $count) {
            $hosts[$computer]['duplicates'] = $count;
        }
        $highest = static fn (array $host): float => max([0.0, ...array_column($host['costs'], 'total')]);
        usort($hosts, static fn (array $a, array $b): int => [$highest($b), $a['name']] <=> [$highest($a), $b['name']]);
        sort($unlinked, SORT_NATURAL | SORT_FLAG_CASE);
        ksort($this->totals);

        return $this->tables($search) + [
            'hosts'           => $hosts,
            'totals'          => array_values($this->totals),
            'unlinked'        => array_values(array_unique($unlinked)),
            'hidden_services' => $this->hiddenServices,
            'environments'    => $host > 0 || $search !== '' ? [] : $this->environments($services),
            'reasons'         => self::reasons(),
            'max_rows'        => self::MAX_ROWS,
        ];
    }

    /**
     * Partage le coût d'un hôte et ajoute la part de chaque service visible à sa ligne.
     *
     * @param Node $node
     * @param array<int, array<string, mixed>> $services
     * @param Host $cost
     * @param array<int, array{samples: int, cpu_samples: int, cpu: int, memory: int}> $usages
     * @return array<string, mixed>
     */
    private function divide(array $node, array $services, array $cost, array $usages): array
    {
        $loads = [];
        foreach ($node['services'] as $id => $tasks) {
            $reserved = $services[$id]['reserved'];
            if ($tasks === 0) {
                $this->explain([$id], self::STOPPED);
            }
            $loads[$id] = ['tasks' => $tasks] + ($reserved ?? ['cpu' => null, 'memory' => null])
                + ContainerCostMath::gaps($reserved ?? ['cpu' => null, 'memory' => null], $usages[$id] ?? null);
        }
        $running = array_filter($loads, static fn (array $load): bool => $load['tasks'] > 0);
        $sums = array_filter($cost['sums'], static fn (array $parts): bool => array_sum($parts) > 0);
        $reason = match (true) {
            $sums === [] && $cost['hidden'] > 0 => self::OUTSIDE,
            $sums === []                        => self::NO_COST,
            $cost['size'] === null              => self::NO_SIZE,
            default                             => '',
        };
        if ($reason !== '') {
            $this->explain(array_keys($running), $reason);
        }
        $host = [
            'size'       => $cost['size'],
            'reason'     => $reason,
            'services'   => count($running),
            'hidden'     => count(array_diff_key($running, $this->rows)),
            'partial'    => $sums !== [] && $cost['hidden'] > 0,
            'missing'    => $cost['missing'],
            'opencost'   => $cost['opencost'],
            'duplicates' => 0,
            'over'       => false,
            'costs'      => [],
        ];
        foreach ($sums as $currency => $parts) {
            $total = array_sum($parts);
            $split = $cost['size'] === null ? null : ContainerCostMath::split($parts, $cost['size'], $running);
            $visible = array_intersect_key($split['services'] ?? [], $this->rows);
            $assigned = array_sum(array_column($visible, 'cost'));
            $oversized = array_sum(array_column($visible, 'oversized'));
            foreach ($visible as $id => $share) {
                if ($share['cost'] > 0) {
                    $this->rows[$id]['costs'][$currency] = ($this->rows[$id]['costs'][$currency] ?? 0.0)
                        + $share['cost'];
                    $this->rows[$id]['oversized'][$currency] = ($this->rows[$id]['oversized'][$currency] ?? 0.0)
                        + $share['oversized'];
                }
            }
            $host['over'] = $split['over'] ?? false;
            $host['costs'][$currency] = [
                'total'     => $total,
                'services'  => $split === null ? null : $assigned,
                // Part des services invisibles pour la session comprise : seul leur nombre est donné.
                'free'      => $split === null ? null : max(0.0, $total - $parts['disk'] - $assigned),
                'disk'      => $parts['disk'],
                'oversized' => $oversized,
            ];
            $sum = $this->totals[$currency] ?? [
                'currency' => (string) $currency, 'total' => 0.0, 'services' => 0.0, 'oversized' => 0.0, 'other' => 0.0,
            ];
            $sum['total'] += $total;
            $sum['services'] += $assigned;
            $sum['oversized'] += $oversized;
            $sum['other'] += $total - $assigned;
            $this->totals[$currency] = $sum;
        }

        return $host;
    }

    /**
     * Ligne de chaque service lisible ; les autres sont seulement comptés.
     *
     * @param array<int, array<string, mixed>> $services
     */
    private function readServices(array $services): void
    {
        $readable = $this->docker->readable(array_keys($services));
        $applications = ItemLoader::readable(Appliance::class, array_column($services, 'appliances_id'));
        foreach ($services as $id => $service) {
            $item = $readable[$id] ?? null;
            if (!$item instanceof CommonDBTM) {
                $this->hiddenServices++;
                continue;
            }
            $application = $applications[$service['appliances_id']] ?? null;
            $reserved = $service['reserved'];
            $this->rows[$id] = ['id' => $id] + LinkedItem::present($item) + [
                'stack'        => $service['stack'],
                'application'  => $application === null ? null : LinkedItem::present($application),
                'instances'    => $service['running'],
                'cpu'          => $reserved['cpu'] ?? null,
                'memory'       => $reserved['memory'] ?? null,
                'is_oversized' => $service['is_oversized'],
                'costs'        => [],
                'oversized'    => [],
                'reasons'      => match (true) {
                    $reserved === null                                         => [self::UNREAD => true],
                    $reserved['cpu'] === null && $reserved['memory'] === null  => [self::UNRESERVED => true],
                    $reserved['cpu'] === null || $reserved['memory'] === null  => [self::HALF_RESERVED => true],
                    default                                                    => [],
                },
            ];
        }
    }

    /**
     * @param list<int> $ids
     */
    private function explain(array $ids, string $reason): void
    {
        foreach ($ids as $id) {
            if (isset($this->rows[$id])) {
                $this->rows[$id]['reasons'][$reason] = true;
            }
        }
    }

    /**
     * Services dont un coût est connu, une table par monnaie, le plus coûteux d'abord ; les autres à part.
     *
     * @return array{tables: list<array<string, mixed>>, unknown: list<Row>, unknown_count: int}
     */
    private function tables(string $search): array
    {
        $rows = $search === '' ? $this->rows : array_filter(
            $this->rows,
            static fn (array $row): bool => mb_stripos($row['name'] . ' ' . $row['stack'], $search) !== false
        );
        $byCurrency = [];
        foreach ($rows as $row) {
            foreach (array_keys($row['costs']) as $currency) {
                $byCurrency[$currency][] = $row;
            }
        }
        ksort($byCurrency);
        $tables = [];
        foreach ($byCurrency as $currency => $list) {
            usort($list, static fn (array $a, array $b): int => [$b['costs'][$currency], $a['name']]
                <=> [$a['costs'][$currency], $b['name']]);
            $tables[] = [
                'currency'  => (string) $currency,
                'rows'      => array_slice($list, 0, self::MAX_ROWS),
                'count'     => count($list),
                'total'     => array_sum(array_column(array_column($list, 'costs'), $currency)),
                'oversized' => array_sum(array_column(array_column($list, 'oversized'), $currency)),
            ];
        }
        $unknown = array_values(array_filter($rows, static fn (array $row): bool => $row['costs'] === []));

        return [
            'tables'        => $tables,
            'unknown'       => array_slice($unknown, 0, self::MAX_ROWS),
            'unknown_count' => count($unknown),
        ];
    }

    /**
     * Applications en plusieurs environnements, celles qui réservent plus que la production d'abord. Un
     * environnement dont un service n'est pas visible ou n'a pas de réservation connue n'est pas comparé.
     *
     * @param array<int, array<string, mixed>> $services
     * @return list<array{name: string, is_larger: bool, environments: list<array<string, mixed>>}>
     */
    private function environments(array $services): array
    {
        $groups = [];
        foreach ($this->docker->environments() as $group) {
            $environments = [];
            foreach ($group['environments'] as $name => $ids) {
                $environments[] = self::environment((string) $name, array_map(
                    fn (int $id): ?array => $this->rows[$id] ?? null,
                    $ids
                ));
            }
            $production = array_values(array_filter(
                $environments,
                static fn (array $environment): bool => $environment['is_production']
            ))[0] ?? null;
            foreach ($environments as $i => $environment) {
                $environments[$i]['is_larger'] = $production !== null && !$environment['is_production']
                    && ContainerCostMath::isLarger($environment, $production);
            }
            $groups[] = [
                'name'         => $group['name'],
                'is_larger'    => in_array(true, array_column($environments, 'is_larger'), true),
                'environments' => $environments,
            ];
        }
        usort($groups, static fn (array $a, array $b): int
            => [$b['is_larger'], $a['name']] <=> [$a['is_larger'], $b['name']]);

        return array_slice($groups, 0, self::MAX_ROWS);
    }

    /**
     * @param list<Row|null> $rows Services de l'environnement ; null : invisible.
     * @return array{name: string, is_production: bool, instances: int, cpu: int|null, memory: int|null,
     *     costs: array<string, float>}
     */
    private static function environment(string $name, array $rows): array
    {
        $out = [
            'name' => $name, 'is_production' => ContainerCostMath::isProduction($name), 'instances' => 0,
            'cpu' => 0, 'memory' => 0, 'costs' => [],
        ];
        foreach ($rows as $row) {
            $out['instances'] += $row['instances'] ?? 0;
            foreach (['cpu', 'memory'] as $nature) {
                $out[$nature] = isset($row[$nature], $out[$nature])
                    ? $out[$nature] + $row['instances'] * $row[$nature] : null;
            }
            foreach ($row['costs'] ?? [] as $currency => $cost) {
                $out['costs'][$currency] = ($out['costs'][$currency] ?? 0.0) + $cost;
            }
        }

        return $out;
    }

    /**
     * Quand un ordinateur est lu par plusieurs connexions, celle qui connaît le plus de réservations d'abord ;
     * à égalité, la plus récente.
     *
     * @param array<int, Node> $nodes
     * @param array<int, array<string, mixed>> $services
     * @return list<Node>
     */
    private static function byRichness(array $nodes, array $services): array
    {
        $known = array_map(static fn (array $node): int => count(array_filter(
            array_intersect_key($services, $node['services']),
            static fn (array $service): bool => $service['reserved'] !== null
        )), $nodes);
        // Tri stable : l'ordre de DockerBridge::nodes(), du plus récent au plus ancien, est gardé.
        uasort($nodes, static fn (array $a, array $b): int => $known[$b['id']] <=> $known[$a['id']]);

        return array_values($nodes);
    }

    /**
     * @return array<string, array{label: string, kind: string}>
     */
    private static function reasons(): array
    {
        return [
            self::STOPPED       => ['label' => __('No running instance', 'finops'), 'kind' => 'neutral'],
            self::UNREAD        => [
                'label' => __('Reservations not read by the inventory', 'finops'), 'kind' => 'neutral',
            ],
            self::UNRESERVED    => ['label' => __('Reserves nothing: no share', 'finops'), 'kind' => 'warning'],
            self::HALF_RESERVED => [
                'label' => __('Partly reserved: share incomplete', 'finops'), 'kind' => 'warning',
            ],
            self::NO_HOST       => ['label' => __('Host unknown to the inventory', 'finops'), 'kind' => 'neutral'],
            self::UNLINKED      => [
                'label' => __('Host without a GLPI computer you can see', 'finops'), 'kind' => 'warning',
            ],
            self::NO_COST       => ['label' => __('Host without a cost this month', 'finops'), 'kind' => 'warning'],
            self::OUTSIDE       => [
                'label' => __('Host billed in an entity you cannot see', 'finops'), 'kind' => 'neutral',
            ],
            self::NO_SIZE       => ['label' => __('Host size unknown', 'finops'), 'kind' => 'warning'],
            self::DUPLICATE     => [
                'label' => __('Host already divided from another connection', 'finops'), 'kind' => 'neutral',
            ],
        ];
    }
}
