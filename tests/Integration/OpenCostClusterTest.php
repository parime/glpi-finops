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
use CronTask;
use GLPIKey;
use GlpiPlugin\Finops\Allocation;
use GlpiPlugin\Finops\AllocationMath;
use GlpiPlugin\Finops\ClosedMonth;
use GlpiPlugin\Finops\CostImport;
use GlpiPlugin\Finops\Display;
use GlpiPlugin\Finops\Import\CostImporter;
use GlpiPlugin\Finops\Install\CostTables;
use GlpiPlugin\Finops\Install\OpenCostTables;
use GlpiPlugin\Finops\OpenCost\OpenCostException;
use GlpiPlugin\Finops\OpenCostCluster;
use GlpiPlugin\Finops\OpenCostMath;
use GlpiPlugin\Finops\OpenCostReport;
use GlpiPlugin\Finops\Resource;
use GlpiPlugin\Finops\Tests\Fake\FakeOpenCost;
use PHPUnit\Framework\TestCase;

/**
 * Clusters OpenCost avec un faux serveur (FakeOpenCost) : surtout, jamais de total gonflé.
 * Mois fictifs de 2019, loin des autres tests.
 */
final class OpenCostClusterTest extends TestCase
{
    private const NAME = 'finops-test-opencost';
    private const NODES = 'finops-test-nodes';

    /** 28 jours de février et 2 jours de mars sont terminés. */
    private const TODAY = '2019-03-03';
    private const MONTH = '2019-02';

    /** @var list<int> */
    private array $appliances = [];

    /** @var array<string, mixed> */
    private array $session = [];

    protected function setUp(): void
    {
        $this->session = $_SESSION;
    }

    protected function tearDown(): void
    {
        global $DB;

        $_SESSION = $this->session;
        foreach (['2019-02', '2019-03'] as $month) {
            ClosedMonth::reopen([0], $month);
        }
        foreach ($DB->request(['FROM' => OpenCostTables::CLUSTERS, 'WHERE' => ['name' => self::NAME]]) as $row) {
            (new OpenCostCluster())->delete(['id' => (int) $row['id']], true);
        }
        $names = [self::NAME, self::NODES];
        foreach ($DB->request(['FROM' => CostTables::IMPORTS, 'WHERE' => ['filename' => $names]]) as $row) {
            (new CostImport())->delete(['id' => (int) $row['id']], true);
        }
        $DB->delete(CostTables::RESOURCES, ['account' => $names]);
        foreach ($this->appliances as $id) {
            (new Appliance())->delete(['id' => $id], true);
        }
        $_SESSION['MESSAGE_AFTER_REDIRECT'] = [];
    }

    /**
     * @param array<string, mixed> $extra
     */
    private function cluster(array $extra = []): OpenCostCluster
    {
        $cluster = new OpenCostCluster();
        $id = (int) $cluster->add($extra + [
            'name' => self::NAME, 'entities_id' => 0, 'url' => FakeOpenCost::BASE . '/', 'currency' => 'usd',
            'months' => 2, 'token' => FakeOpenCost::TOKEN,
        ]);
        $this->assertGreaterThan(0, $id);
        $this->assertTrue($cluster->getFromDB($id));

        return $cluster;
    }

    /** Coût des nœuds, importé d'un fournisseur. */
    private function importNodes(float $cost = 280.0, string $month = self::MONTH): void
    {
        $line = [
            'provider' => 'finops-test-cloud', 'account' => self::NODES, 'service' => 'nodes', 'resource' => '',
            'usage_date' => $month . '-01', 'usage_month' => $month,
            'cost' => (string) $cost, 'currency' => 'EUR', 'tags' => '',
            'source_key' => hash('sha256', self::NODES . $month . $cost),
        ];
        $result = (new CostImporter())->import(['rows' => [$line], 'rejected' => 0], 0, self::NODES, 'csv');
        $this->assertSame(1, $result['created']);
    }

    /**
     * @return array<string, mixed>
     */
    private static function split(): array
    {
        return ['billed_scope' => 'account', 'billed_value' => self::NODES];
    }

    /**
     * @return array{ok: bool, message: string, days: int, created: int, rejected: int}
     */
    private function read(OpenCostCluster $cluster, ?FakeOpenCost $fake = null, string $today = self::TODAY): array
    {
        $result = $cluster->readCosts($fake ?? new FakeOpenCost(), $today);
        $this->assertTrue($result['ok'], $result['message']);

        return $result;
    }

    /**
     * Lignes de coût d'OpenCost d'un cluster.
     *
     * @return list<array<string, mixed>>
     */
    private function lines(): array
    {
        global $DB;

        return iterator_to_array($DB->request([
            'FROM' => CostTables::LINES, 'WHERE' => ['provider' => 'opencost', 'account' => self::NAME],
        ]), false);
    }

    /**
     * Répartition d'un mois par namespace : coûts par devise et par étiquette, et total.
     *
     * @return array<string, array<string, float>>
     */
    private static function byNamespace(string $month = self::MONTH, string $tag = 'namespace'): array
    {
        $out = [];
        foreach (Allocation::showback($month, $month, AllocationMath::DIMENSION_TAG, $tag) as $table) {
            foreach ($table['rows'] as $row) {
                $out[$table['currency']][$row['key']] = $row['cost'];
            }
            $out[$table['currency']]['total'] = $table['total'];
        }

        return $out;
    }

    public function testTokenIsEncryptedAndSafeDefaultsApply(): void
    {
        $cluster = $this->cluster();
        $this->assertSame(FakeOpenCost::BASE, $cluster->fields['url']);
        $this->assertSame('USD', $cluster->fields['currency']);
        $this->assertSame(
            [OpenCostMath::MODE_SPLIT, OpenCostMath::IDLE_SEPARATE, AllocationMath::SHARED_NONE, 0, 0],
            [$cluster->fields['billing_mode'], $cluster->fields['idle_mode'], $cluster->fields['billed_scope'],
                (int) $cluster->fields['is_scheduled'], (int) $cluster->fields['allow_self_signed']]
        );
        $this->assertNotSame(FakeOpenCost::TOKEN, $cluster->fields['token']);
        $this->assertSame(FakeOpenCost::TOKEN, (new GLPIKey())->decrypt($cluster->fields['token']));
        $this->assertStringNotContainsString(FakeOpenCost::TOKEN, (string) json_encode(OpenCostCluster::listing()));
        $this->assertContains(OpenCostCluster::SECURED_FIELDS[0], (new GLPIKey())->getFields());
        $fake = new FakeOpenCost();
        $fake->token = FakeOpenCost::TOKEN;
        $this->read($cluster, $fake);
    }

    public function testSavedTokenStaysWithItsServer(): void
    {
        $cluster = $this->cluster();
        $id = (int) $cluster->getID();
        $form = ['id' => $id, '_form' => 1, 'api_host' => 'OPENCOST.example.test', 'api_port' => '', 'token' => ''];
        $this->assertTrue($cluster->update($form + ['months' => 3]));
        $refused = [
            ['api_host' => 'other.example.test'] + $form,
            ['api_port' => '8443'] + $form,
            ['allow_self_signed' => 1] + $form,
            ['id' => $id, 'url' => 'https://other.example.test'],
        ];
        foreach ($refused as $input) {
            $this->assertFalse($cluster->update($input));
            $this->assertTrue($cluster->getFromDB($id));
            $this->assertSame(FakeOpenCost::TOKEN, (new GLPIKey())->decrypt($cluster->fields['token']));
        }
        $this->assertTrue($cluster->update(['api_host' => 'other.example.test', 'token' => 'fictive-two'] + $form));
        $this->assertTrue($cluster->update(['api_host' => 'third.example.test', '_clear_token' => 1] + $form));
        $this->assertTrue($cluster->getFromDB($id));
        $this->assertSame(['https://third.example.test', ''], [$cluster->fields['url'], $cluster->fields['token']]);
    }

    public function testInvalidSettingsAreRefused(): void
    {
        $base = ['name' => self::NAME, 'url' => FakeOpenCost::BASE, 'currency' => 'EUR'];
        $refused = [
            ['name' => ' '], ['url' => 'http://opencost.example.test'], ['url' => FakeOpenCost::BASE . '/path'],
            ['currency' => 'euro'], ['currency' => ''], ['token' => 'two words'],
            ['billed_scope' => 'account', 'billed_value' => ''], ['billed_scope' => 'tag', 'billed_value' => 'cluster'],
        ];
        foreach ($refused as $input) {
            $this->assertFalse((new OpenCostCluster())->add($input + $base), (string) json_encode($input));
        }
        $cluster = $this->cluster([
            'billing_mode' => 'other', 'idle_mode' => 'other', 'months' => 99, 'billed_scope' => 'entity',
        ]);
        $this->assertSame(
            [OpenCostMath::MODE_SPLIT, OpenCostMath::IDLE_SEPARATE, OpenCostCluster::MAX_MONTHS, 'none'],
            [$cluster->fields['billing_mode'], $cluster->fields['idle_mode'], (int) $cluster->fields['months'],
                $cluster->fields['billed_scope']]
        );
    }

    /** Par défaut, lire OpenCost n'ajoute rien aux totaux. */
    public function testDefaultReadAddsNoCostLine(): void
    {
        $this->importNodes();
        $before = Allocation::showback(self::MONTH, self::MONTH, AllocationMath::DIMENSION_PROVIDER);
        $cluster = $this->cluster();
        $result = $this->read($cluster);
        $this->assertSame([30, 0, 0], [$result['days'], $result['created'], $result['rejected']]);
        $this->assertSame([], $this->lines());
        $this->assertEquals(
            $before,
            Allocation::showback(self::MONTH, self::MONTH, AllocationMath::DIMENSION_PROVIDER)
        );
        $this->assertSame(['EUR' => ['total' => 280.0]], self::byNamespace());

        $report = OpenCostReport::month($cluster, self::MONTH);
        $this->assertNotNull($report);
        $this->assertSame([28, 28, true, false], [
            $report['days'], $report['month_days'], $report['is_final'], $report['closed'],
        ]);
        $this->assertEqualsWithDelta(280.0, $report['total'], 1e-6);
        $this->assertEqualsWithDelta(112.0, $report['idle'], 1e-6);
        $this->assertSame([], $report['billed_totals']);
        $march = OpenCostReport::month($cluster, '');
        $this->assertNotNull($march);
        $this->assertSame(['2019-03', 2, false], [$march['month'], $march['days'], $march['is_final']]);
    }

    /** Le coût des nœuds est réparti, le total ne bouge pas. */
    public function testSplitKeepsTheTotal(): void
    {
        $this->importNodes(1000.0);
        $cluster = $this->cluster(self::split());
        $this->read($cluster);
        $this->assertSame([], $this->lines());
        $this->assertSame(
            ['EUR' => ['shop' => 400.0, '__idle__' => 400.0, 'blog' => 200.0, 'total' => 1000.0]],
            array_map(static function (array $row): array {
                $order = ['shop' => 0, '__idle__' => 0, 'blog' => 0, 'total' => 0];

                return array_replace($order, $row);
            }, self::byNamespace())
        );
        // Un autre axe n'est pas touché.
        $this->assertSame(['EUR' => ['total' => 1000.0]], self::byNamespace(self::MONTH, 'team'));

        $report = OpenCostReport::month($cluster, self::MONTH);
        $this->assertNotNull($report);
        $this->assertEqualsWithDelta(1000.0, $report['billed_totals']['EUR'], 1e-6);
        $shop = array_column($report['rows'], null, 'namespace')['shop'];
        $this->assertEqualsWithDelta(400.0, $shop['billed']['EUR'], 1e-6);
        $this->assertSame(['web', 'db'], array_column($shop['workloads'], 'name'));
        $this->assertEqualsWithDelta(300.0, $shop['workloads'][0]['billed']['EUR'], 1e-6);

        // Inutilisé partagé entre les namespaces : total toujours identique.
        $this->assertTrue($cluster->update(['id' => $cluster->getID(), 'idle_mode' => OpenCostMath::IDLE_SHARED]));
        $shared = self::byNamespace()['EUR'];
        $this->assertArrayNotHasKey('__idle__', $shared);
        $this->assertEqualsWithDelta(666.6667, $shared['shop'], 1e-3);
        $this->assertSame(1000.0, $shared['total']);
    }

    /** Deux clusters payés par la même ligne : elle n'est comptée qu'une fois. */
    public function testTwoClustersShareTheSameLine(): void
    {
        $this->importNodes(1000.0);
        $this->read($this->cluster(self::split()));
        $other = new FakeOpenCost();
        $other->workloads = [['shop', 'deployment', 'web', 10.0]];
        $other->idle = 0;
        $this->read($this->cluster(self::split()), $other);
        $costs = self::byNamespace()['EUR'];
        $this->assertSame(1000.0, $costs['total']);
        $this->assertEqualsWithDelta(700.0, $costs['shop'], 1e-3);
    }

    /** Cluster facturé nulle part ailleurs : lignes des mois terminés seulement, une seule fois. */
    public function testCountCreatesTheLinesOfFinishedMonthsOnce(): void
    {
        $cluster = $this->cluster(['billing_mode' => OpenCostMath::MODE_COUNT]);
        $this->assertSame(4, $this->read($cluster)['created']);
        $lines = $this->lines();
        $this->assertSame([self::MONTH], array_values(array_unique(array_column($lines, 'usage_month'))));
        $this->assertSame(['USD'], array_values(array_unique(array_column($lines, 'currency'))));
        $this->assertEqualsWithDelta(280.0, array_sum(array_column($lines, 'cost')), 1e-3);
        $costs = self::byNamespace()['USD'];
        $this->assertEqualsWithDelta(112.0, $costs['shop'], 1e-3);
        $this->assertEqualsWithDelta(112.0, $costs['__idle__'], 1e-3);

        // Relu le même jour : aucun appel, aucun doublon.
        $fake = new FakeOpenCost();
        $again = $this->read($cluster, $fake);
        $this->assertSame([0, 0, []], [$again['days'], $again['created'], $fake->calls]);
        $this->assertCount(4, $this->lines());

        // Fin de mars : seul mars s'ajoute.
        $this->assertSame(4, $this->read($cluster, null, '2019-04-01')['created']);
        $this->assertCount(8, $this->lines());
        $this->assertEqualsWithDelta(590.0, array_sum(array_column($this->lines(), 'cost')), 1e-3);
    }

    /** Changer d'avis ne laisse aucun double compte. */
    public function testChangingTheChoiceRemovesTheAddedLines(): void
    {
        $this->importNodes(1000.0);
        $cluster = $this->cluster(['billing_mode' => OpenCostMath::MODE_COUNT]);
        $this->read($cluster);
        $this->assertCount(4, $this->lines());
        $this->assertTrue($cluster->update(
            ['id' => $cluster->getID(), 'billing_mode' => OpenCostMath::MODE_SPLIT] + self::split()
        ));
        $this->assertSame([], $this->lines());
        $this->assertSame(['EUR'], array_keys(self::byNamespace()));
        $this->assertSame(1000.0, self::byNamespace()['EUR']['total']);

        $this->assertTrue($cluster->update(['id' => $cluster->getID(), 'billing_mode' => OpenCostMath::MODE_COUNT]));
        $this->assertCount(4, $this->lines());
        $this->assertTrue($cluster->update(['id' => $cluster->getID(), 'idle_mode' => OpenCostMath::IDLE_SHARED]));
        $this->assertCount(3, $this->lines());
        $this->assertEqualsWithDelta(280.0, array_sum(array_column($this->lines(), 'cost')), 1e-3);
    }

    /** Un échec garde les jours lus, la lecture suivante reprend sans les additionner deux fois. */
    public function testFailedReadResumesWithoutCountingTwice(): void
    {
        $cluster = $this->cluster();
        $fake = new FakeOpenCost();
        $fake->failFrom = 3;
        $result = $cluster->readCosts($fake, self::TODAY);
        $this->assertSame([false, 14], [$result['ok'], $result['days']]);
        $this->assertStringNotContainsString('fake failure', $result['message']);
        $this->assertTrue($cluster->getFromDB($cluster->getID()));
        $this->assertSame(
            ['2019-02-15', OpenCostCluster::STATUS_ERROR, OpenCostException::R_SERVER],
            [$cluster->fields['read_until'], $cluster->fields['last_status'], $cluster->fields['last_message']]
        );
        $this->assertStringContainsString($result['message'], OpenCostCluster::readSummary($result));
        $this->assertSame(16, $this->read($cluster)['days']);
        $report = OpenCostReport::month($cluster, self::MONTH);
        $this->assertSame(28, $report['days'] ?? 0);
        $this->assertEqualsWithDelta(280.0, $report['total'] ?? 0, 1e-6);
    }

    /** Une autre lecture passée entre-temps : rien n'est additionné deux fois. */
    public function testConcurrentReadIsRefused(): void
    {
        $cluster = $this->cluster();
        $id = (int) $cluster->getID();
        $fake = new FakeOpenCost();
        $fake->during = function () use ($fake, $id): void {
            $fake->during = null;
            $other = new OpenCostCluster();
            $other->getFromDB($id);
            $this->read($other);
        };
        $this->assertFalse($cluster->readCosts($fake, self::TODAY)['ok']);
        $this->assertSame(OpenCostException::R_BUSY, $cluster->fields['last_message']);
        $this->assertEqualsWithDelta(280.0, OpenCostReport::month($cluster, self::MONTH)['total'] ?? 0, 1e-6);
    }

    /** Un mois clos ne change plus : ni ses coûts, ni sa répartition, ni ses réglages. */
    public function testClosedMonthDoesNotChange(): void
    {
        $this->importNodes(1000.0);
        $cluster = $this->cluster(self::split());
        $this->read($cluster);
        $before = self::byNamespace();
        ClosedMonth::close([0], self::MONTH, 0, 0, '2019-03-05 00:00:00');

        $this->assertTrue($cluster->hasClosedMonth());
        $this->assertFalse($cluster->canPurgeItem());
        $this->assertTrue($cluster->update([
            'id' => $cluster->getID(), 'billing_mode' => OpenCostMath::MODE_COUNT,
            'idle_mode' => OpenCostMath::IDLE_SHARED,
        ]));
        $this->assertSame($before, self::byNamespace());
        $this->assertSame([], $this->lines());
        $this->read($cluster, null, '2019-04-01');
        $this->assertSame(['2019-03'], array_values(array_unique(array_column($this->lines(), 'usage_month'))));
        $this->assertSame($before, self::byNamespace());
    }

    /** Un mois clos avant la première lecture n'est pas demandé. */
    public function testClosedMonthIsNotRead(): void
    {
        ClosedMonth::close([0], self::MONTH, 0, 0, '2019-03-02 00:00:00');
        $fake = new FakeOpenCost();
        $cluster = $this->cluster(['billing_mode' => OpenCostMath::MODE_COUNT]);
        $this->assertSame([2, 0], [$this->read($cluster, $fake)['days'], count($this->lines())]);
        $this->assertCount(1, $fake->calls);
        $this->assertSame(['2019-03'], array_column($cluster->months(), 'usage_month'));
    }

    public function testNamespaceIsLinkedToTheApplianceOfTheSameName(): void
    {
        $this->importNodes(1000.0);
        $cluster = $this->cluster(self::split());
        $fake = new FakeOpenCost();
        $fake->workloads = [['finops-test-ns', 'deployment', 'web', 1.0], ['finops-test-alone', 'job', 'x', 1.0]];
        $this->read($cluster, $fake);
        $this->assertSame(0, OpenCostReport::linkProposals($cluster), 'no appliance, nothing linked');

        $appliance = new Appliance();
        $this->appliances[] = (int) $appliance->add(['name' => 'finops-test-ns', 'entities_id' => 0]);
        $rows = array_column(OpenCostReport::month($cluster, self::MONTH)['rows'] ?? [], null, 'namespace');
        $this->assertSame($this->appliances[0], $rows['finops-test-ns']['proposal']['id'] ?? 0);
        $this->assertNull($rows['finops-test-ns']['linked'], 'nothing is linked by itself');
        $this->assertNull($rows['finops-test-alone']['proposal']);

        $this->assertSame(0, OpenCostReport::linkProposals($cluster, $rows['finops-test-alone']['resource_id']));
        $this->assertSame(1, OpenCostReport::linkProposals($cluster));
        $rows = array_column(OpenCostReport::month($cluster, self::MONTH)['rows'] ?? [], null, 'namespace');
        $this->assertSame('finops-test-ns', $rows['finops-test-ns']['linked']['name'] ?? '');
        $this->assertNull($rows['finops-test-ns']['proposal']);

        // Deux applications du même nom : aucune proposition.
        foreach ([1, 2] as $ignored) {
            $this->appliances[] = (int) (new Appliance())->add(['name' => 'finops-test-alone', 'entities_id' => 0]);
        }
        $this->assertSame(0, OpenCostReport::linkProposals($cluster));
    }

    public function testApplianceShowsItsShareOfTheNodes(): void
    {
        global $DB;

        $month = date('Y-m', (int) strtotime('first day of last month'));
        $this->importNodes(1000.0, $month);
        $cluster = $this->cluster(self::split());
        $this->read($cluster, null, date('Y-m-01'));
        $resource = $DB->request([
            'FROM' => CostTables::RESOURCES, 'WHERE' => ['account' => self::NAME, 'service' => 'shop'],
        ])->current();
        $this->assertIsArray($resource);
        $shares = OpenCostReport::sharesForResources([$resource]);
        $this->assertSame([$month], array_column($shares, 'month'));
        $this->assertEqualsWithDelta(400.0, $shares[0]['costs']['EUR'], 1e-3);
        $this->assertSame([], OpenCostReport::sharesForResources([]));

        $appliance = new Appliance();
        $this->appliances[] = (int) $appliance->add(['name' => 'shop', 'entities_id' => 0]);
        $this->assertTrue(Resource::link((int) $resource['id'], Appliance::class, $this->appliances[0]));
        $appliance->getFromDB($this->appliances[0]);
        ob_start();
        Resource::displayTabContentForItem($appliance);
        $this->assertStringContainsString(Display::month($month), (string) ob_get_clean());
    }

    public function testRightsAndEntities(): void
    {
        $cluster = $this->cluster();
        $id = (int) $cluster->getID();
        $this->assertTrue($cluster->can($id, READ));
        $this->assertTrue($cluster->can($id, UPDATE));

        $_SESSION['glpiactiveprofile'][OpenCostCluster::RIGHTNAME] = READ;
        $_SESSION['glpiactiveprofile']['config'] = 0;
        $this->assertTrue((new OpenCostCluster())->can($id, READ));
        $this->assertFalse((new OpenCostCluster())->can($id, UPDATE));
        $this->assertFalse((new OpenCostCluster())->can($id, PURGE));
        $this->assertFalse(OpenCostCluster::canLaunchRead());

        // Entité hors de la session.
        $_SESSION['glpiactiveentities'] = [999999 => 999999];
        $_SESSION['glpiactiveentities_string'] = "'999999'";
        $_SESSION['glpiparententities'] = [];
        $_SESSION['glpishowallentities'] = 0;
        $this->assertFalse((new OpenCostCluster())->can($id, READ));
        $this->assertNotContains($id, array_column(OpenCostCluster::listing(), 'id'));
    }

    public function testEntityIsKeptOnceCostsAreRead(): void
    {
        $cluster = $this->cluster();
        $this->read($cluster);
        $this->assertFalse($cluster->update(['id' => $cluster->getID(), 'entities_id' => 999999]));
        $this->assertTrue($cluster->update(['id' => $cluster->getID(), 'entities_id' => 0, 'months' => 4]));
    }

    public function testScheduledTaskReadsOnlyMarkedClusters(): void
    {
        $this->cluster();
        $this->assertNotSame([], OpenCostCluster::cronInfo(OpenCostCluster::CRON_NAME));
        $this->assertSame([], OpenCostCluster::cronInfo('other'));
        $task = new CronTask();
        $this->assertTrue($task->getFromDBbyName(OpenCostCluster::class, OpenCostCluster::CRON_NAME));
        $this->assertSame(CronTask::STATE_DISABLE, (int) $task->fields['state']);
        if (countElementsInTable(OpenCostTables::CLUSTERS, ['is_scheduled' => 1]) === 0) {
            $this->assertSame(0, OpenCostCluster::cronOpencostallocation($task), 'no cluster is marked, no call');
        }
    }

    public function testPurgeRemovesWhatWasRead(): void
    {
        $cluster = $this->cluster();
        $this->read($cluster);
        $id = (int) $cluster->getID();
        $months = array_map('intval', array_column($cluster->months(), 'id'));
        $this->assertCount(2, $months);
        $this->assertTrue($cluster->delete(['id' => $id], true));
        $this->assertSame(0, countElementsInTable(
            OpenCostTables::MONTHS,
            ['plugin_finops_opencostclusters_id' => $id]
        ));
        $this->assertSame([], OpenCostCluster::items($months));
    }
}
