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

use Entity;
use GlpiPlugin\Finops\Config;
use GlpiPlugin\Finops\CostImport;
use GlpiPlugin\Finops\Import\CostImporter;
use GlpiPlugin\Finops\Import\CsvCostParser;
use GlpiPlugin\Finops\Install\CostTables;
use GlpiPlugin\Finops\Install\UnderusedTables;
use GlpiPlugin\Finops\Underused;
use GlpiPlugin\Finops\UnderusedMath;
use GlpiPlugin\Finops\UnderusedReview;
use GlpiPlugin\Finops\UnderusedTicket;
use PHPUnit\Framework\TestCase;
use Session;
use Ticket;

/**
 * Ressources sous-utilisées (issue #8) sur des coûts importés par l'import CSV dans la base de
 * test : constats, couverture des données, marquage « justifiée » et date de revue, ticket proposé
 * sans doublon, réglages bornés. Données fictives, supprimées à la fin. Aucun texte traduit comparé.
 */
final class UnderusedTest extends TestCase
{
    private const PROVIDER = 'finops-test-underused';
    private const TODAY = '2026-03-20';

    /** @var array<string, string> */
    private array $config = [];
    private int $import = 0;
    private int $entity = 0;
    /** @var list<int> */
    private array $tickets = [];

    protected function setUp(): void
    {
        $this->config = Config::load();
        Config::save(['underused_cpu' => '5', 'underused_days' => '14', 'underused_rightsizing' => '50']
            + $this->config);
        Session::changeActiveEntities(0, true);
        $this->entity = (int) (new Entity())->add([
            'name' => 'FinOps underused ' . bin2hex(random_bytes(3)), 'entities_id' => 0,
        ]);
        $this->assertGreaterThan(0, $this->entity);
        Session::changeActiveEntities(0, true);

        // Dix jours de coûts : une VM arrêtée, un disque libre, une VM au CPU faible, une VM
        // occupée et une ressource sans aucune donnée d'usage.
        $p = self::PROVIDER;
        $csv = "date,provider,account,service,resource,cost,currency,tags\n";
        for ($day = 1; $day <= 10; $day++) {
            $date = sprintf('2026-03-%02d', $day);
            $csv .= "$date,$p,acct-1,Compute,vm-stopped,3,EUR,power=off;owner=glpi\n";
            $csv .= "$date,$p,acct-1,Block storage,disk-free,1,EUR,attached=no\n";
            $csv .= "$date,$p,acct-1,Compute,vm-idle,4,EUR,cpu_avg=1.5;power=on\n";
            $csv .= "$date,$p,acct-1,Compute,vm-busy,4,EUR,cpu_avg=60;power=on\n";
            $csv .= "$date,$p,acct-1,Network,plain-item,2,EUR,env=prod\n";
        }
        $parsed = (new CsvCostParser('EUR', 1048576))->parseString($csv);
        $this->assertNull($parsed['fatal']);
        $this->import = (int) (new CostImporter())->import($parsed, $this->entity, 'underused.csv')['import'];
        $this->assertGreaterThan(0, $this->import);
    }

    protected function tearDown(): void
    {
        global $DB;

        foreach ($this->tickets as $id) {
            (new Ticket())->delete(['id' => $id], true);
        }
        $ids = array_column(iterator_to_array($DB->request([
            'SELECT' => ['id'],
            'FROM'   => CostTables::RESOURCES,
            'WHERE'  => ['provider' => self::PROVIDER],
        ])), 'id');
        if ($ids !== []) {
            $DB->delete(UnderusedTables::TICKETS, ['plugin_finops_resources_id' => $ids]);
            $DB->delete(UnderusedTables::REVIEWS, ['plugin_finops_resources_id' => $ids]);
        }
        (new CostImport())->delete(['id' => $this->import], true);
        $DB->delete(CostTables::LINES, ['provider' => self::PROVIDER]);
        $DB->delete(CostTables::RESOURCES, ['provider' => self::PROVIDER]);
        (new Entity())->delete(['id' => $this->entity], true);
        Config::save($this->config);
    }

    /**
     * Constats de ce test, par ressource.
     *
     * @return array<string, array<string, mixed>>
     */
    private function findings(string $today = self::TODAY): array
    {
        $mine = [];
        foreach (Underused::scan($today)['findings'] as $finding) {
            if ($finding['provider'] === self::PROVIDER) {
                $mine[$finding['resource']] = $finding;
            }
        }

        return $mine;
    }

    public function testOnlyWhatTheDataShowsIsReported(): void
    {
        $findings = $this->findings();
        $this->assertSame(['disk-free', 'vm-idle', 'vm-stopped'], array_keys($this->sorted($findings)));
        $this->assertSame(UnderusedMath::STOPPED, $findings['vm-stopped']['detection']);
        $this->assertSame(30.0, $findings['vm-stopped']['saving']);
        $this->assertSame(UnderusedMath::UNATTACHED, $findings['disk-free']['detection']);
        $this->assertSame(10.0, $findings['disk-free']['monthly_cost']);
        $this->assertSame(UnderusedMath::LOW_CPU, $findings['vm-idle']['detection']);
        // 40 EUR par mois, la moitié économisée par une taille plus petite.
        $this->assertSame(40.0, $findings['vm-idle']['monthly_cost']);
        $this->assertSame(20.0, $findings['vm-idle']['saving']);
        foreach ($findings as $finding) {
            $this->assertSame(Underused::STATUS_OPEN, $finding['status']);
            $this->assertNull($finding['open_ticket']);
        }

        // Couverture : au moins nos ressources (la base partagée peut en contenir d'autres).
        $coverage = Underused::scan(self::TODAY)['coverage'];
        $this->assertGreaterThanOrEqual(3, $coverage[UnderusedMath::SIGNAL_POWER]);
        $this->assertGreaterThanOrEqual(1, $coverage[UnderusedMath::SIGNAL_ATTACHMENT]);
        $this->assertGreaterThanOrEqual(2, $coverage[UnderusedMath::SIGNAL_CPU]);

        // Trois mois plus tard, plus aucune de ces ressources n'est facturée.
        $this->assertSame([], $this->findings('2026-06-30'));
    }

    public function testJustificationHidesTheFindingUntilItsReviewDate(): void
    {
        $finding = $this->findings()['vm-stopped'];
        $id = (int) $finding['id'];

        // Refusé : sans commentaire, date passée, constat inconnu.
        $stopped = UnderusedMath::STOPPED;
        $this->assertNotSame('', UnderusedReview::justify($id, $stopped, '  ', '2026-06-01', self::TODAY));
        $this->assertNotSame('', UnderusedReview::justify($id, $stopped, 'Backup', '2026-03-01', self::TODAY));
        $this->assertNotSame('', UnderusedReview::justify($id, 'deleted', 'Backup', '2026-06-01', self::TODAY));
        $this->assertNotSame('', UnderusedReview::justify($id, $stopped, 'Backup', '2026-02-30', self::TODAY));

        $this->assertSame('', UnderusedReview::justify($id, $stopped, 'Cold standby', '2026-04-15', self::TODAY));
        $justified = $this->findings()['vm-stopped'];
        $this->assertSame(Underused::STATUS_JUSTIFIED, $justified['status']);
        $this->assertSame('Cold standby', $justified['review']['comment']);
        $this->assertSame('2026-04-15', $justified['review']['review_date']);
        $mine = array_values($this->findings());
        $this->assertCount(1, Underused::filter($mine, Underused::STATUS_JUSTIFIED, ''));
        $this->assertCount(2, Underused::filter($mine, Underused::STATUS_OPEN, ''));
        $this->assertCount(1, Underused::filter($mine, Underused::STATUS_OPEN, UnderusedMath::LOW_CPU));
        $summary = Underused::summary($mine);
        $this->assertSame(1, $summary['justified']);
        $this->assertSame(2, $summary['to_review']);
        $this->assertSame(['EUR' => 30.0], $summary['savings']);

        // Mise à jour du marquage, une seule ligne par ressource et constat.
        $this->assertSame('', UnderusedReview::justify($id, $stopped, 'Kept for audit', '2026-04-01', self::TODAY));
        $this->assertSame(1, countElementsInTable(UnderusedTables::REVIEWS, ['plugin_finops_resources_id' => $id]));

        // Date de revue passée : le constat revient « à revoir ».
        $this->assertSame(Underused::STATUS_REVIEW_DUE, $this->findings('2026-04-02')['vm-stopped']['status']);

        $this->assertTrue(UnderusedReview::reopen($id, UnderusedMath::STOPPED));
        $this->assertSame(Underused::STATUS_OPEN, $this->findings()['vm-stopped']['status']);
        $this->assertFalse(UnderusedReview::reopen($id, UnderusedMath::STOPPED));
    }

    public function testProposedTicketIsLinkedAndNotDuplicated(): void
    {
        $findings = $this->findings();
        $id = (int) $findings['disk-free']['id'];

        $result = UnderusedTicket::propose($id, self::TODAY);
        $this->assertTrue($result['created']);
        $this->assertGreaterThan(0, $result['id']);
        $this->tickets[] = $result['id'];
        $ticket = new Ticket();
        $this->assertTrue($ticket->getFromDB($result['id']));
        $this->assertSame($this->entity, (int) $ticket->fields['entities_id']);
        $this->assertStringContainsString('disk-free', (string) $ticket->fields['name']);

        // Le constat connaît son ticket ouvert ; un second clic le réutilise.
        $this->assertSame($result['id'], $this->findings()['disk-free']['open_ticket']['tickets_id']);
        $again = UnderusedTicket::propose($id, self::TODAY);
        $this->assertFalse($again['created']);
        $this->assertSame($result['id'], $again['id']);
        $this->assertSame(1, countElementsInTable(UnderusedTables::TICKETS, ['plugin_finops_resources_id' => $id]));

        // Onglet du ticket : la ressource et son constat.
        $linked = UnderusedTicket::forTicket($result['id']);
        $this->assertCount(1, $linked);
        $this->assertSame('disk-free', $linked[0]['resource']);
        $this->assertSame(UnderusedMath::UNATTACHED, $linked[0]['detection']);

        // Ressource sans constat : rien à proposer.
        global $DB;
        $busy = $DB->request([
            'FROM'  => CostTables::RESOURCES,
            'WHERE' => ['provider' => self::PROVIDER, 'resource' => 'vm-busy'],
        ])->current();
        $refused = UnderusedTicket::propose((int) $busy['id'], self::TODAY);
        $this->assertSame(0, $refused['id']);
        $this->assertNotSame('', $refused['error']);
    }

    public function testSettingsAreSavedBounded(): void
    {
        $saved = Config::save(['underused_cpu' => '250', 'underused_days' => '0', 'underused_rightsizing' => '30']
            + Config::load());
        $this->assertSame('100', $saved['underused_cpu']);
        $this->assertSame('1', $saved['underused_days']);
        $this->assertSame('30', $saved['underused_rightsizing']);
        // Champs absents du formulaire : valeurs gardées.
        $kept = Config::save(['default_currency' => 'EUR']);
        $this->assertSame('30', $kept['underused_rightsizing']);
    }

    /**
     * @param array<string, mixed> $findings
     * @return array<string, mixed>
     */
    private function sorted(array $findings): array
    {
        ksort($findings);

        return $findings;
    }

    public function testLinkedTicketFollowsItsReadRight(): void
    {
        $id = (int) $this->findings()['disk-free']['id'];
        $this->tickets[] = $ticket = UnderusedTicket::propose($id, self::TODAY)['id'];
        $this->assertSame(Ticket::getFormURLWithID($ticket), UnderusedTicket::forResources([$id])[$id][0]['url']);

        $right = $_SESSION['glpiactiveprofile']['ticket'];
        $_SESSION['glpiactiveprofile']['ticket'] = 0;
        try {
            $linked = UnderusedTicket::forResources([$id])[$id][0];
        } finally {
            $_SESSION['glpiactiveprofile']['ticket'] = $right;
        }
        $this->assertSame(['#' . $ticket, ''], [$linked['name'], $linked['url']]);
    }
}
