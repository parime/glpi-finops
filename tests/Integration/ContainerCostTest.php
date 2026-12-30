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

namespace GlpiPlugin\Finops\Tests\Integration;

use Appliance;
use CommonDBTM;
use Computer;
use Entity;
use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Finops\ContainerCost;
use GlpiPlugin\Finops\CostApi;
use GlpiPlugin\Finops\DockerBridge;
use GlpiPlugin\Finops\Install\CostTables;
use GlpiPlugin\Finops\Install\OpenCostTables;
use GlpiPlugin\Finops\Install\VirtualTables;
use GlpiPlugin\Finops\Menu;
use GlpiPlugin\Finops\Tests\Fake\FakeDockerService;
use GlpiPlugin\Finops\VirtPlatform;
use PHPUnit\Framework\TestCase;
use Session;

/**
 * Cost of the containerized services (issue #13) in a real GLPI. The tables of the Docker inventory are created
 * when that plugin is not installed, and only then dropped. The month is far in the past: no other data.
 */
final class ContainerCostTest extends TestCase
{
    private const TODAY = '2019-06-15';
    private const MONTH = '2019-05';
    private const CORE = 1000000;
    private const GIB = 1073741824;
    private const FAKES = ['service' => FakeDockerService::class, 'drift' => FakeDockerService::class];

    /** Colonnes utiles, avec les types de parime/glpi-docker-inventory (src/Install/Installer.php). */
    private const SCHEMA = [
        DockerBridge::CONNECTIONS => "`entities_id` int unsigned NOT NULL DEFAULT '0',
            `is_recursive` tinyint NOT NULL DEFAULT '0'",
        DockerBridge::SERVICES    => "`name` varchar(255) NOT NULL DEFAULT '',
            `entities_id` int unsigned NOT NULL DEFAULT '0', `is_recursive` tinyint NOT NULL DEFAULT '0',
            `plugin_dockerinventory_connections_id` int unsigned NOT NULL DEFAULT '0',
            `endpoint_uid` int NOT NULL DEFAULT '0', `service_uid` varchar(255) NOT NULL DEFAULT '',
            `kind` varchar(16) NOT NULL DEFAULT 'swarm', `stack_name` varchar(255) NOT NULL DEFAULT '',
            `appliances_id` int unsigned NOT NULL DEFAULT '0', `running_replicas` int NOT NULL DEFAULT '0',
            `resources` text, `sizing_status` varchar(16) NOT NULL DEFAULT '',
            `is_retired` tinyint NOT NULL DEFAULT '0'",
        DockerBridge::NODES       => "`plugin_dockerinventory_connections_id` int unsigned NOT NULL DEFAULT '0',
            `endpoint_uid` int NOT NULL DEFAULT '0', `node_uid` varchar(64) NOT NULL DEFAULT '',
            `hostname` varchar(255) NOT NULL DEFAULT '', `role` varchar(32) NOT NULL DEFAULT '',
            `computers_id` int unsigned NOT NULL DEFAULT '0', `is_retired` tinyint NOT NULL DEFAULT '0',
            `last_seen` timestamp NULL DEFAULT NULL",
        DockerBridge::PLACEMENT   => "`plugin_dockerinventory_services_id` int unsigned NOT NULL DEFAULT '0',
            `plugin_dockerinventory_nodes_id` int unsigned NOT NULL DEFAULT '0',
            `running_tasks` int NOT NULL DEFAULT '0'",
        DockerBridge::USAGES      => "`plugin_dockerinventory_connections_id` int unsigned NOT NULL DEFAULT '0',
            `plugin_dockerinventory_services_id` int unsigned NOT NULL DEFAULT '0', `day` date DEFAULT NULL,
            `samples` int NOT NULL DEFAULT '0', `cpu_samples` int NOT NULL DEFAULT '0',
            `cpu_max` bigint NOT NULL DEFAULT '0', `mem_max` bigint NOT NULL DEFAULT '0'",
    ];

    /** @var list<string> Tables créées par ce test. */
    private static array $tables = [];

    private int $entity;
    private int $other;
    private int $connection;
    private DockerBridge $docker;

    /** @var list<CommonDBTM> */
    private array $created = [];

    /** @var list<array{0: string, 1: int}> */
    private array $rows = [];

    public static function setUpBeforeClass(): void
    {
        global $DB;

        $DB->disableTableCaching();
        foreach (self::SCHEMA as $table => $columns) {
            if (!$DB->tableExists($table, false)) {
                $DB->doQuery("CREATE TABLE `{$table}` (`id` int unsigned NOT NULL AUTO_INCREMENT, {$columns},
                    PRIMARY KEY (`id`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                    ROW_FORMAT=DYNAMIC");
                self::$tables[] = $table;
            }
        }
    }

    public static function tearDownAfterClass(): void
    {
        global $DB;

        foreach (self::$tables as $table) {
            $DB->dropTable($table, true);
        }
        self::$tables = [];
    }

    protected function setUp(): void
    {
        Session::changeActiveEntities(0, true);
        FakeDockerService::$view = true;
        FakeDockerService::$environments = [];
        $this->docker = new DockerBridge(true, self::FAKES);
        $this->entity = $this->add(new Entity(), ['name' => 'finops box ' . uniqid(), 'entities_id' => 0]);
        $this->other = $this->add(new Entity(), ['name' => 'finops box other ' . uniqid(), 'entities_id' => 0]);
        Session::changeActiveEntities($this->entity, false);
        $this->connection = $this->insert(DockerBridge::CONNECTIONS, ['entities_id' => $this->entity]);
    }

    protected function tearDown(): void
    {
        global $DB;

        Session::changeActiveEntities(0, true);
        foreach (array_reverse($this->rows) as [$table, $id]) {
            $DB->delete($table, ['id' => $id]);
        }
        foreach (array_reverse($this->created) as $item) {
            $item->delete(['id' => $item->getID()], true);
        }
        $_SESSION['MESSAGE_AFTER_REDIRECT'] = [];
    }

    /**
     * @param array<string, mixed> $input
     */
    private function add(CommonDBTM $item, array $input): int
    {
        $id = (int) $item->add($input);
        $this->assertGreaterThan(0, $id);
        $this->created[] = $item;

        return $id;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function insert(string $table, array $row): int
    {
        global $DB;

        $DB->insert($table, $row);
        $id = (int) $DB->insertId();
        $this->rows[] = [$table, $id];

        return $id;
    }

    /** Ordinateur ; avec ses composants si une taille est donnée. */
    private function computer(string $name, int $cores = 0, int $gib = 0, ?int $entity = null): int
    {
        $id = $this->add(new Computer(), ['name' => $name, 'entities_id' => $entity ?? $this->entity]);
        if ($cores > 0) {
            $link = ['itemtype' => 'Computer', 'items_id' => $id];
            $this->insert('glpi_items_deviceprocessors', $link + ['nbcores' => $cores]);
            $this->insert('glpi_items_devicememories', $link + ['size' => $gib * 1024]);
        }

        return $id;
    }

    /**
     * @param array<string, mixed> $line
     */
    private function cost(int $computer, float $amount, array $line = [], ?int $entity = null): void
    {
        $resource = [
            'entities_id' => $entity ?? $this->entity,
            'provider'    => $line['provider'] ?? 'box-cloud',
            'resource'    => $line['resource'] ?? 'vm-' . $computer,
        ];
        if (countElementsInTable(CostTables::RESOURCES, $resource) === 0) {
            $this->insert(CostTables::RESOURCES, $resource + ['itemtype' => 'Computer', 'items_id' => $computer]);
        }
        $this->insert(CostTables::LINES, $line + $resource + [
            'usage_date' => self::MONTH . '-01', 'usage_month' => self::MONTH, 'cost' => $amount, 'currency' => 'XTS',
            'source_key' => hash('sha256', uniqid('box', true)),
        ]);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function node(int $computer, array $row = []): int
    {
        return $this->insert(DockerBridge::NODES, $row + [
            'plugin_dockerinventory_connections_id' => $this->connection, 'endpoint_uid' => 1, 'role' => 'worker',
            'node_uid' => uniqid(), 'hostname' => 'node-' . $computer, 'computers_id' => $computer,
            'last_seen' => '2019-06-01 10:00:00',
        ]);
    }

    /**
     * @param array<int, int> $placement Instances en cours par nœud.
     * @param array<string, mixed> $row
     */
    private function service(string $name, ?float $cores, ?float $gib, array $placement = [], array $row = []): int
    {
        $id = $this->insert(DockerBridge::SERVICES, $row + [
            'name'             => $name,
            'entities_id'      => $this->entity,
            'service_uid'      => uniqid(),
            'plugin_dockerinventory_connections_id' => $this->connection,
            'endpoint_uid'     => 1,
            'running_replicas' => array_sum($placement),
            'resources'        => (string) json_encode([
                'cpu_request' => $cores === null ? null : (int) ($cores * self::CORE),
                'mem_request' => $gib === null ? null : (int) ($gib * self::GIB),
            ]),
        ]);
        foreach ($placement as $node => $tasks) {
            $this->insert(DockerBridge::PLACEMENT, [
                'plugin_dockerinventory_services_id' => $id, 'plugin_dockerinventory_nodes_id' => $node,
                'running_tasks' => $tasks,
            ]);
        }

        return $id;
    }

    /**
     * @return array<string, mixed>
     */
    private function page(string $search = '', int $host = 0): array
    {
        return ContainerCost::page(self::TODAY, self::MONTH, $search, $host, $this->docker);
    }

    /**
     * @param array<string, mixed> $page
     * @return array<string, mixed>
     */
    private static function row(array $page, string $name): array
    {
        $rows = array_merge($page['unknown'], ...array_column($page['tables'], 'rows'));

        return array_column($rows, null, 'name')[$name] ?? [];
    }

    /**
     * @param array<string, mixed> $page
     */
    private static function html(array $page): string
    {
        return TemplateRenderer::getInstance()->render('@finops/containercosts.html.twig', $page + [
            'tabs' => Menu::tabs(Menu::TAB_OVERVIEW), 'page_url' => '/page', 'resources_url' => '/resources',
        ]);
    }

    public function testAServicePaysItsReservationsOnEachHostAndNothingIsAddedToTheCosts(): void
    {
        $first = $this->computer('box-1', 4, 16);
        $second = $this->computer('box-2', 2, 8);
        $this->cost($first, 80.0);
        $this->cost($second, 40.0);
        $nodes = [$this->node($first), $this->node($second)];
        $application = $this->add(new Appliance(), ['name' => 'Shop', 'entities_id' => $this->entity]);
        $web = $this->service('web', 1.0, 2.0, [$nodes[0] => 2, $nodes[1] => 1], [
            'appliances_id' => $application, 'sizing_status' => DockerBridge::OVERSIZED, 'stack_name' => 'shop',
        ]);
        $this->service('cache', null, 4.0, [$nodes[0] => 1]);
        $this->service('free', null, null, [$nodes[0] => 1]);
        $this->service('gone', 1.0, 1.0, [$nodes[0] => 1], ['is_retired' => 1]);
        $this->service('ct-1', 1.0, 1.0, [$nodes[0] => 1], ['kind' => 'lxc']);
        foreach (['2019-06-01' => 0.25, '2019-06-02' => 0.5] as $day => $peak) {
            $this->insert(DockerBridge::USAGES, [
                'plugin_dockerinventory_services_id' => $web, 'day' => $day, 'samples' => 30, 'cpu_samples' => 30,
                'cpu_max' => (int) ($peak * self::CORE), 'mem_max' => 2 * self::GIB,
            ]);
        }

        $before = CostApi::byProvider(self::MONTH, self::MONTH);
        $page = $this->page();
        $this->assertSame(ContainerCost::READY, $page['state']);
        $row = self::row($page, 'web');
        // box-1 : 2 cœurs sur 4 (20) et 4 Gio sur 16 (10) ; box-2 : 1 sur 2 (10) et 2 sur 8 (5).
        $this->assertEqualsWithDelta(45.0, $row['costs']['XTS'], 1e-6);
        // Moitié du processeur au-delà du maximum mesuré, rien pour la mémoire.
        $this->assertEqualsWithDelta(15.0, $row['oversized']['XTS'], 1e-6);
        $this->assertSame('Shop', $row['application']['name']);
        $this->assertSame([], $row['reasons']);
        $this->assertEqualsWithDelta(10.0, self::row($page, 'cache')['costs']['XTS'], 1e-6);
        $this->assertSame([ContainerCost::HALF_RESERVED => true], self::row($page, 'cache')['reasons']);
        $this->assertSame([ContainerCost::UNRESERVED => true], self::row($page, 'free')['reasons']);
        $this->assertSame([], self::row($page, 'gone'));
        $this->assertSame([], self::row($page, 'ct-1'));

        $this->assertCount(1, $page['totals']);
        $this->assertEqualsWithDelta(120.0, $page['totals'][0]['total'], 1e-6);
        $this->assertEqualsWithDelta(55.0, $page['totals'][0]['services'], 1e-6);
        $this->assertEqualsWithDelta(65.0, $page['totals'][0]['other'], 1e-6);
        $this->assertSame(['box-1', 'box-2'], array_column($page['hosts'], 'name'));
        $this->assertSame($before, CostApi::byProvider(self::MONTH, self::MONTH), 'coûts importés inchangés');

        $html = self::html($page);
        $this->assertStringContainsString('45.00', $html);
        $this->assertStringContainsString('Shop', $html);

        $only = $this->page('', $second);
        $this->assertSame(['web'], array_column($only['tables'][0]['rows'], 'name'));
        $this->assertEqualsWithDelta(15.0, $only['tables'][0]['total'], 1e-6);
        $found = $this->page('SHOP');
        $this->assertSame(1, $found['tables'][0]['count']);
        $this->assertSame([], $found['unknown']);
        $this->assertStringContainsString('/page', self::html($this->page('nothing-matches')));
    }

    public function testAHostReadByTwoConnectionsIsDividedOnce(): void
    {
        $computer = $this->computer('box-twice', 2, 4);
        $this->cost($computer, 40.0);
        $agent = $this->insert(DockerBridge::CONNECTIONS, ['entities_id' => $this->entity]);
        // Hôte autonome : tous les services de son environnement, sans table de placement.
        $this->node($computer, ['role' => 'standalone', 'endpoint_uid' => 5]);
        $this->node($computer, [
            'role' => 'standalone', 'endpoint_uid' => 0, 'plugin_dockerinventory_connections_id' => $agent,
            'last_seen' => '2019-06-10 10:00:00',
        ]);
        $this->service('app', 1.0, 2.0, [], ['endpoint_uid' => 5, 'running_replicas' => 1]);
        $this->service('stopped', 1.0, 2.0, [], ['endpoint_uid' => 5, 'running_replicas' => 0]);
        $this->service('app-agent', null, null, [], [
            'endpoint_uid' => 0, 'plugin_dockerinventory_connections_id' => $agent, 'running_replicas' => 1,
            'resources' => null,
        ]);

        $page = $this->page();
        $this->assertCount(1, $page['hosts']);
        $this->assertSame(1, $page['hosts'][0]['duplicates']);
        $this->assertEqualsWithDelta(40.0, $page['totals'][0]['total'], 1e-6);
        $this->assertEqualsWithDelta(20.0, self::row($page, 'app')['costs']['XTS'], 1e-6);
        $this->assertSame([ContainerCost::STOPPED => true], self::row($page, 'stopped')['reasons']);
        $this->assertSame(
            [ContainerCost::UNREAD => true, ContainerCost::DUPLICATE => true],
            self::row($page, 'app-agent')['reasons']
        );
        $this->assertStringContainsString('box-twice', self::html($page));
    }

    public function testOnPremisesMachineUsesItsPricesItsSizeAndItsDays(): void
    {
        $computer = $this->computer('box-vm');
        $platform = $this->insert(VirtualTables::PLATFORMS, [
            'entities_id' => $this->entity, 'kind' => VirtPlatform::KIND_PROXMOX, 'name' => 'pve',
            'price_vcpu' => 1, 'price_ram_gb' => 2, 'price_disk_gb' => '0.08',
        ]);
        $this->insert(VirtualTables::PRICES, [
            VirtualTables::FOREIGN_KEY => $platform, 'scope' => VirtPlatform::SCOPE_HOST, 'name' => 'pve1',
            'price_vcpu' => 5,
        ]);
        $this->insert(VirtualTables::VMS, [
            VirtualTables::FOREIGN_KEY => $platform, 'entities_id' => $this->entity, 'ref' => 'qemu/100',
            'resource' => 'uuid-100', 'name' => 'box-vm', 'host' => 'pve1', 'usage_date' => '2019-06-14',
        ]);
        $import = $this->insert(CostTables::IMPORTS, ['entities_id' => $this->entity]);
        $tags = ['vcpu' => '4', 'memory_gb' => '16', 'disk_gb' => '100', 'power' => 'on'];
        foreach (['2019-05-01', '2019-05-02', '2019-05-31'] as $day) {
            $this->insert(VirtualTables::DAYS, [
                VirtualTables::FOREIGN_KEY => $platform, 'plugin_finops_costimports_id' => $import,
                'usage_date' => $day,
            ]);
            $this->cost($computer, 2.0, [
                'provider' => VirtPlatform::KIND_PROXMOX, 'resource' => 'uuid-100', 'usage_date' => $day,
                'tags' => (string) json_encode($tags),
            ]);
        }
        $this->service('api', 2.0, 4.0, [$this->node($computer) => 1]);

        $page = $this->page();
        $host = $page['hosts'][0];
        // 5 x 4 + 2 x 16 + 0,08 x 100 = 60 : 6,00 lus = 2,00 processeur, 3,20 mémoire, 0,80 disque.
        $this->assertSame(['cpu' => 4 * self::CORE, 'memory' => 16 * self::GIB], $host['size']);
        $this->assertSame(28, $host['missing'], 'jours sans lecture annoncés');
        $this->assertEqualsWithDelta(0.8, $host['costs']['XTS']['disk'], 1e-6);
        $this->assertEqualsWithDelta(1.8, $host['costs']['XTS']['services'], 1e-6);
        $this->assertEqualsWithDelta(3.4, $host['costs']['XTS']['free'], 1e-6);
        $this->assertStringContainsString('28', self::html($page));

        // Plateforme oubliée : moitié processeur, moitié mémoire, sans disque ni jours attendus.
        $this->assertNull(VirtPlatform::pricing('proxmox', $this->other, 'uuid-100', self::MONTH, self::TODAY));
    }

    public function testWhatPreventsACostIsSaid(): void
    {
        $free = $this->computer('box-free', 2, 4);
        $sizeless = $this->computer('box-sizeless', 2, 0);
        $outside = $this->computer('box-outside', 2, 4);
        $this->cost($sizeless, 10.0);
        $this->cost($outside, 10.0, [], $this->other);
        $this->service('on-free', 1.0, 1.0, [$this->node($free) => 1]);
        $this->service('on-sizeless', 1.0, 1.0, [$this->node($sizeless) => 1]);
        $this->service('on-outside', 1.0, 1.0, [$this->node($outside) => 1]);
        $this->service('on-unlinked', 1.0, 1.0, [$this->node(0, ['hostname' => 'box-unlinked']) => 1]);
        $this->service('nowhere', 1.0, 1.0, [], ['running_replicas' => 2]);
        $foreign = $this->insert(DockerBridge::CONNECTIONS, ['entities_id' => $this->other]);
        $this->node(0, ['hostname' => 'box-foreign', 'plugin_dockerinventory_connections_id' => $foreign]);

        $page = $this->page();
        $this->assertSame([], $page['tables']);
        $this->assertSame(5, $page['unknown_count']);
        $expected = [
            'on-free' => ContainerCost::NO_COST, 'on-sizeless' => ContainerCost::NO_SIZE,
            'on-outside' => ContainerCost::OUTSIDE, 'on-unlinked' => ContainerCost::UNLINKED,
            'nowhere' => ContainerCost::NO_HOST,
        ];
        foreach ($expected as $name => $reason) {
            $this->assertSame([$reason => true], self::row($page, $name)['reasons'], $name);
        }
        $this->assertSame(['box-unlinked'], $page['unlinked']);
        $this->assertEqualsWithDelta(10.0, $page['totals'][0]['other'], 1e-6, 'coût gardé, non divisé');
        $this->assertStringContainsString('box-unlinked', self::html($page));
    }

    public function testRightsAndEntitiesOfBothSides(): void
    {
        $shared = $this->computer('box-shared', 2, 4);
        $foreign = $this->computer('box-secret', 2, 4, $this->other);
        $this->cost($shared, 40.0);
        $this->cost($foreign, 40.0, [], $this->other);
        $node = $this->node($shared);
        $this->service('mine', 1.0, 1.0, [$node => 1]);
        $this->service('secret-service', 1.0, 1.0, [$node => 1], ['entities_id' => $this->other]);
        $this->service('on-secret', 1.0, 1.0, [$this->node($foreign) => 1]);

        $page = $this->page();
        $this->assertSame(1, $page['hidden_services']);
        $this->assertCount(1, $page['hosts']);
        $this->assertSame(1, $page['hosts'][0]['hidden']);
        // La part du service caché n'est pas donnée aux autres : 10 + 5 pour le visible, le reste à part.
        $this->assertEqualsWithDelta(15.0, $page['hosts'][0]['costs']['XTS']['services'], 1e-6);
        $this->assertEqualsWithDelta(25.0, $page['hosts'][0]['costs']['XTS']['free'], 1e-6);
        $this->assertSame([ContainerCost::UNLINKED => true], self::row($page, 'on-secret')['reasons']);
        $html = self::html($page);
        $this->assertStringNotContainsString('secret-service', $html);
        $this->assertStringNotContainsString('box-secret', $html);

        $this->assertStringContainsString('host=' . $shared, ContainerCost::urlForComputer($shared, $this->docker));
        $this->assertSame('', ContainerCost::urlForComputer($this->computer('box-none'), $this->docker));
        FakeDockerService::$view = false;
        $this->assertSame(ContainerCost::FORBIDDEN, $this->page()['state']);
        $this->assertSame('', ContainerCost::urlForComputer($shared, $this->docker));
        $this->assertStringNotContainsString('mine', self::html($this->page()));
    }

    public function testInventoryAbsentOrTooOld(): void
    {
        $inactive = ContainerCost::page(self::TODAY, 'nonsense', '', 0, new DockerBridge(false, self::FAKES));
        $this->assertSame(ContainerCost::INACTIVE, $inactive['state']);
        $this->assertSame(self::MONTH, $inactive['month'], 'dernier mois terminé');
        $this->assertCount(12, $inactive['months']);
        $tooOld = ContainerCost::page(self::TODAY, null, '', 0, new DockerBridge(true, [
            'service' => 'GlpiPlugin\Dockerinventory\Missing', 'drift' => 'GlpiPlugin\Dockerinventory\Missing',
        ]));
        $this->assertSame(ContainerCost::TOO_OLD, $tooOld['state']);
        $this->assertStringContainsString(DockerBridge::MIN_VERSION, self::html($tooOld));
        $this->assertNotSame('', self::html($inactive));
        $noDrift = new DockerBridge(true, ['drift' => 'GlpiPlugin\Dockerinventory\Missing'] + self::FAKES);
        $this->assertSame([], $noDrift->environments());
    }

    public function testTestEnvironmentLargerThanProduction(): void
    {
        $production = $this->service('shop', 1.0, 1.0, [], ['running_replicas' => 2]);
        $staging = $this->service('shop-staging', 1.0, 4.0, [], ['running_replicas' => 1]);
        $unknown = $this->service('shop-dev', null, 9.0, [], ['running_replicas' => 1]);
        $url = static fn (int $id): array => ['services' => [['url' => '/front/service.form.php?id=' . $id]]];
        FakeDockerService::$environments = ['groups' => [
            ['application' => 'alone', 'service' => '', 'environments' => [['name' => 'Production'] + $url(1)]],
            ['application' => 'shop', 'service' => 'web', 'environments' => [
                ['name' => 'Production'] + $url($production), ['name' => 'Recette'] + $url($staging),
                ['name' => 'Dev'] + $url($unknown), ['name' => 'Ailleurs'] + $url(999999999),
            ]],
        ]];

        $page = $this->page();
        $this->assertCount(1, $page['environments']);
        $this->assertSame('shop / web', $page['environments'][0]['name']);
        $this->assertSame(
            [false, true, true, false],
            array_column($page['environments'][0]['environments'], 'is_larger')
        );
        $this->assertNull($page['environments'][0]['environments'][3]['cpu'], 'service invisible : rien à comparer');
        $this->assertStringContainsString('shop / web', self::html($page));
        $this->assertSame([], $this->page('shop')['environments']);
    }

    public function testNodeAlreadyDividedByOpenCostIsSaid(): void
    {
        $computer = $this->computer('box-k8s', 2, 4);
        $this->cost($computer, 40.0);
        $namespace = $this->insert(CostTables::RESOURCES, [
            'entities_id' => $this->entity, 'provider' => 'opencost', 'resource' => 'opencost-987654/c/shop',
            'itemtype' => 'Computer', 'items_id' => $computer,
        ]);
        $this->assertGreaterThan(0, $namespace);
        $month = $this->insert(OpenCostTables::MONTHS, [
            'plugin_finops_opencostclusters_id' => 987654, 'entities_id' => $this->entity,
            'usage_month' => self::MONTH, 'billing_mode' => 'split', 'billed_scope' => 'provider',
            'billed_value' => 'box-cloud', 'currency' => 'XTS',
        ]);
        $this->insert(OpenCostTables::ALLOCATIONS, [
            'plugin_finops_opencostmonths_id' => $month, 'alloc_key' => 'shop', 'cluster' => 'c',
            'namespace' => 'shop', 'cost' => 1,
        ]);
        $this->service('pod', 1.0, 1.0, [$this->node($computer) => 1]);

        $page = $this->page();
        $this->assertTrue($page['hosts'][0]['opencost']);
        $this->assertEqualsWithDelta(40.0, $page['totals'][0]['total'], 1e-6);
    }
}
