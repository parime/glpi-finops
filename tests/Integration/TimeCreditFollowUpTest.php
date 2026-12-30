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

use CommonITILActor;
use CommonITILTask;
use Contract;
use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Finops\Config;
use GlpiPlugin\Finops\CustomerCredits;
use GlpiPlugin\Finops\Install\SupportTables;
use GlpiPlugin\Finops\Install\TimeCreditTables;
use GlpiPlugin\Finops\Profile;
use GlpiPlugin\Finops\SupportCredits;
use GlpiPlugin\Finops\SupportPdf;
use GlpiPlugin\Finops\SupportStatement;
use GlpiPlugin\Finops\TimeCredit;
use GlpiPlugin\Finops\TimeCreditMonitor;
use GlpiPlugin\Finops\TimeCreditRates;
use Migration;
use PHPUnit\Framework\TestCase;
use Session;
use TaskCategory;
use Ticket;
use Ticket_Contract;

/**
 * Suite des forfaits de temps (issue #156) : tarifs par catégorie et par date, soldes figés à la
 * clôture du mois, relevé PDF et vue client. Données fictives, aucun texte traduit comparé.
 */
final class TimeCreditFollowUpTest extends TestCase
{
    use SupportFixtures;

    private const MONTH = '2025-11';

    protected function setUp(): void
    {
        $this->openSupport();
    }

    protected function tearDown(): void
    {
        $this->closeSupport();
    }

    /**
     * Forfait de 10 heures de novembre et décembre 2025, et un ticket lié à son contrat.
     *
     * @param array<string, mixed> $input
     * @return array{credit: int, ticket: int, contract: int}
     */
    private function credit(int $entity, array $input = []): array
    {
        $contract = $this->make(Contract::class, ['name' => 'Contrat fictif 156', 'entities_id' => $entity]);
        $ticket = $this->ticket($entity);
        $this->make(Ticket_Contract::class, ['tickets_id' => $ticket, 'contracts_id' => $contract]);

        return ['credit' => $this->make(TimeCredit::class, $input + [
            'contracts_id' => $contract, 'name' => 'Forfait fictif 156', 'begin_date' => '2025-11-01',
            'end_date' => '2025-12-31', 'quantity' => 10, 'notify' => 0, 'comment' => 'Note interne 156',
        ]), 'ticket' => $ticket, 'contract' => $contract];
    }

    /**
     * @return array<string, mixed>
     */
    private function evaluate(int $credit): array
    {
        $item = new TimeCredit();
        $this->assertTrue($item->getFromDB($credit));

        return TimeCreditMonitor::evaluate($item->fields);
    }

    /**
     * @return array<string, mixed>
     */
    private function statement(): array
    {
        $statement = SupportStatement::build($this->clientA, true, self::MONTH);
        $this->assertNotNull($statement);

        return $statement;
    }

    /**
     * @return array{entity: int, recursive: bool, month: string}
     */
    private function filters(): array
    {
        return ['entity' => $this->clientA, 'recursive' => true, 'month' => self::MONTH];
    }

    public function testRatesFollowTheCategoryAndTheDate(): void
    {
        $parent = $this->make(TaskCategory::class, ['name' => 'Expertise fictive', 'entities_id' => 0]);
        $child = $this->make(TaskCategory::class, [
            'name' => 'Reseau fictif', 'entities_id' => 0, 'taskcategories_id' => $parent,
        ]);
        ['credit' => $credit, 'ticket' => $ticket] = $this->credit($this->clientA, ['quantity' => 3]);
        $this->task($ticket, 60, '2025-11-10 09:00:00', ['taskcategories_id' => $child]);
        $this->task($ticket, 60, '2025-12-10 09:00:00', ['taskcategories_id' => $child]);
        $this->task($ticket, 120, '2025-12-11 09:00:00');

        // Aucun tarif : seuls les temps.
        $value = $this->evaluate($credit);
        $this->assertSame([4.0, null, null, []], [
            $value['consumed_hours'], $value['consumed_value'], $value['overrun_value'], $value['value_by_rate'],
        ]);

        $this->assertTrue(TimeCreditRates::save($credit, $parent, '100', '2025-11-01'));
        $this->assertTrue(TimeCreditRates::save($credit, $parent, '110', '2025-12-01'));
        $this->assertTrue(TimeCreditRates::save($credit, $parent, '120,50', '2025-12-01'));
        $value = $this->evaluate($credit);
        // Sous-catégorie : 100 en novembre, 120,50 en décembre ; deux heures sans tarif.
        $this->assertSame([220.5, 0.0, 2.0], [
            $value['consumed_value'], $value['overrun_value'], $value['unrated_hours'],
        ]);
        $this->assertTrue(TimeCreditRates::save($credit, 0, '60', '2025-01-01'));
        $value = $this->evaluate($credit);
        $this->assertSame([340.5, 60.0, 0.0], [
            $value['consumed_value'], $value['overrun_value'], $value['unrated_hours'],
        ]);
        $this->assertSame([120.5, 100.0, 60.0], array_column($value['value_by_rate'], 'rate'));

        // Refus : tarif ou date illisible, catégorie inconnue, forfait absent.
        $this->assertFalse(TimeCreditRates::save($credit, $parent, 'abc', '2025-11-01'));
        $this->assertFalse(TimeCreditRates::save($credit, $parent, '10', '2025-02-30'));
        $this->assertFalse(TimeCreditRates::save($credit, 99999999, '10', '2025-11-01'));
        $this->assertFalse(TimeCreditRates::save($credit, -1, '10', '2025-11-01'));
        $this->assertFalse(TimeCreditRates::save(0, $parent, '10', '2025-11-01'));

        $rates = TimeCreditRates::listing($credit, '2025-11-15');
        $this->assertSame([
            ['2025-01-01', true], ['2025-12-01', false], ['2025-11-01', true],
        ], array_map(static fn (array $rate): array => [$rate['begin_date'], $rate['current']], $rates));

        // Le tarif d'un autre forfait n'est pas supprimé ; ceux du forfait partent avec lui.
        $other = $this->credit($this->clientA)['credit'];
        TimeCreditRates::delete($other, $rates[0]['id']);
        $this->assertCount(3, TimeCreditRates::listing($credit));
        TimeCreditRates::delete($credit, $rates[0]['id']);
        $this->assertCount(2, TimeCreditRates::listing($credit));
        $this->assertTrue((new TimeCredit())->delete(['id' => $credit], true));
        $where = ['plugin_finops_timecredits_id' => $credit];
        $this->assertSame(0, countElementsInTable(TimeCreditTables::RATES, $where));
    }

    public function testAClosedMonthKeepsTheBalancesAndTheCustomerName(): void
    {
        global $DB;

        ['credit' => $credit, 'ticket' => $ticket] = $this->credit($this->clientA);
        $november = $this->task($ticket, 120, '2025-11-30 23:30:00');
        $this->task($ticket, 60, '2025-12-01 00:00:00');
        $balance = fn (): array => array_map(
            static fn (array $row): array => [
                $row['name'], $row['available'], $row['month_consumed'], $row['consumed'], $row['remaining'],
            ],
            SupportCredits::rows($this->statement()['open'], $this->statement()['closed'], self::MONTH)[$this->clientA]
        );
        // Décembre n'est pas dans le solde de fin novembre.
        $expected = [['Forfait fictif 156', 10.0, 2.0, 2.0, 8.0]];
        $this->assertSame($expected, $balance());
        $this->assertSame([], SupportCredits::rows([$this->clientA], [], '2025-10'));
        $this->assertSame([], SupportCredits::rows([$this->clientB], [], self::MONTH));

        $name = $this->statement()['clients'][0]['entity'];
        $this->assertTrue(SupportStatement::requestClose($this->filters())['done']);
        $DB->update('glpi_tickettasks', ['actiontime' => 36000], ['id' => $november]);
        $DB->update(TimeCreditTables::CREDITS, ['name' => 'Autre nom', 'quantity' => 99], ['id' => $credit]);
        $DB->update('glpi_entities', ['completename' => 'Client renommé'], ['id' => $this->clientA]);
        $this->assertSame($expected, $balance());
        $this->assertSame($name, $this->statement()['clients'][0]['entity']);
        $this->assertSame($name, SupportStatement::names($this->statement())[$this->clientA]);
        $this->assertSame([self::MONTH], array_column(
            SupportCredits::closedMonths($credit, $this->clientA),
            'month'
        ));
        $this->assertSame([], SupportCredits::closedMonths($credit, $this->clientB));

        // Mois clos par une version antérieure : le nom actuel, et l'absence des soldes est dite.
        $DB->update(SupportTables::STATEMENTS, ['entity' => null], ['entities_id' => $this->clientA]);
        $this->assertSame('Client renommé', $this->statement()['clients'][0]['entity']);

        $this->assertTrue(SupportStatement::requestReopen($this->filters())['done']);
        $this->assertSame([], SupportCredits::closedMonths($credit, $this->clientA));
        $this->assertSame([['Autre nom', 99.0, 10.0, 10.0, 89.0]], $balance());
    }

    public function testUpgradeAddsTheCustomerNameWhereAFreshInstallPutsIt(): void
    {
        global $DB;

        $columns = static fn (): array => array_keys($DB->listFields(SupportTables::STATEMENTS, false));
        $DB->disableTableCaching();
        $before = $columns();
        $this->assertContains('entity', $before);
        $migration = new Migration(PLUGIN_FINOPS_VERSION);
        $migration->dropField(SupportTables::STATEMENTS, 'entity');
        $migration->migrationOneTable(SupportTables::STATEMENTS);
        $this->assertNotContains('entity', $columns());
        SupportTables::migrate($migration);
        $this->assertSame($before, $columns());
        SupportTables::migrate($migration);
        $this->assertSame($before, $columns());
    }

    public function testThePdfShowsAmountsOnlyOnRequestAndNeverTheTechnician(): void
    {
        ['ticket' => $ticket] = $this->credit($this->clientA);
        $loose = $this->ticket($this->clientA, ['name' => 'Hors <b>contrat</b>']);
        Config::saveSupport(['support_rate' => '77']);
        $technician = $this->userId('tech');
        $this->task($ticket, 60, '2025-11-10 09:00:00', ['users_id_tech' => $technician]);
        $this->task($loose, 30, '2025-11-11 09:00:00', ['users_id_tech' => $technician]);
        $this->credit($this->clientB);

        $statement = $this->statement();
        $this->assertSame('', SupportPdf::refusal($statement));
        $sections = SupportPdf::sections($statement, self::MONTH);
        $this->assertCount(1, $sections);
        $this->assertCount(2, $sections[0]['lines']);
        $this->assertCount(1, $sections[0]['credits']);
        $plain = implode('', SupportPdf::html($sections[0], self::MONTH, false));
        $this->assertStringContainsString('Forfait fictif 156', $plain);
        $this->assertStringContainsString('Hors &lt;b&gt;contrat&lt;/b&gt;', $plain);
        $this->assertStringNotContainsString('77.00', $plain);
        $this->assertStringNotContainsString('38.50', $plain);
        $this->assertStringNotContainsString((string) getUserName($technician), $plain);
        $priced = implode('', SupportPdf::html($sections[0], self::MONTH, true));
        $this->assertStringContainsString('77.00', $priced);
        $this->assertStringContainsString('38.50', $priced);

        $file = SupportPdf::file($statement, $this->filters(), true);
        $this->assertStringStartsWith('%PDF-', $file['content']);
        $this->assertStringEndsWith('.pdf', $file['filename']);

        // Trop de tâches, ou droits partiels : pas de document incomplet.
        $many = ['lines' => array_fill(0, SupportPdf::MAX_LINES + 1, [])] + $statement;
        $this->assertNotSame('', SupportPdf::refusal($many));
        $_SESSION['glpiactiveprofile']['task'] = CommonITILTask::SEEPUBLIC;
        $this->assertNotSame('', SupportPdf::refusal($this->statement()));
    }

    public function testACustomerWithoutTaskStillGetsTheBalance(): void
    {
        $this->credit($this->clientA);
        $sections = SupportPdf::sections($this->statement(), self::MONTH);
        $this->assertCount(1, $sections);
        $this->assertSame([], $sections[0]['lines']);
        $this->assertSame(10.0, $sections[0]['credits'][0]['remaining']);
        $html = SupportPdf::html($sections[0], self::MONTH, true);
        $this->assertCount(2, $html);
        $this->assertStringContainsString('Forfait fictif 156', $html[0]);
    }

    public function testTheCustomerSeesOnlyTheActiveEntityAndReadableTasks(): void
    {
        $normal = $this->userId('post-only');
        ['credit' => $credit, 'ticket' => $mine, 'contract' => $contract] = $this->credit($this->clientA, [
            'hourly_rate' => 88,
        ]);
        $foreign = $this->credit($this->clientB)['credit'];
        $this->actor($mine, $normal, CommonITILActor::REQUESTER);
        $hidden = $this->ticket($this->clientA, ['name' => 'Ticket confidentiel']);
        $this->make(Ticket_Contract::class, ['tickets_id' => $hidden, 'contracts_id' => $contract]);
        $this->task($mine, 60, '2025-11-10 09:00:00');
        $excluded = $this->task($mine, 30, '2025-11-12 09:00:00');
        $this->assertTrue(TimeCreditMonitor::setExcluded($excluded, true, 'Motif interne'));
        $this->task($mine, 15, '2025-11-11 09:00:00', ['is_private' => 1]);
        $this->task($hidden, 120, '2025-11-11 09:00:00');
        $this->assertTrue(SupportStatement::requestClose($this->filters())['done']);

        // Sans le droit à part, rien, même pour un administrateur.
        unset($_SESSION['glpiactiveprofile'][CustomerCredits::RIGHTNAME]);
        Session::changeActiveEntities($this->clientA, false);
        $this->assertFalse(CustomerCredits::canView());
        $this->assertSame([], CustomerCredits::listing());
        $this->assertNull(CustomerCredits::detail($credit));

        $_SESSION['glpiID'] = $normal;
        $_SESSION['glpigroups'] = [];
        $_SESSION['glpiactiveprofile'] = array_merge($_SESSION['glpiactiveprofile'], [
            'interface' => 'helpdesk', CustomerCredits::RIGHTNAME => READ, 'ticket' => Ticket::READMY,
            'task' => CommonITILTask::SEEPUBLIC, 'ticketvalidation' => 0, 'contract' => 0,
        ]);
        $rows = CustomerCredits::listing('2025-11-20');
        $this->assertSame([$credit], array_column($rows, 'id'));
        $this->assertSame([10.0, 3.25, 6.75], [$rows[0]['available'], $rows[0]['consumed'], $rows[0]['remaining']]);
        $detail = CustomerCredits::detail($credit, '', '2025-11-20');
        $this->assertNotNull($detail);
        $this->assertSame([self::MONTH, ['2025-12', '2025-11']], [$detail['month'], $detail['months']]);
        $this->assertSame([1.0, 0.0], array_column($detail['tasks'], 'counted'));
        // Tâche privée et ticket d'une autre personne : un total, sans titre.
        $this->assertSame(2.25, $detail['other']);
        $this->assertSame([6.75], array_column($detail['closed'], 'remaining'));
        $html = TemplateRenderer::getInstance()->render('@finops/customercredits.html.twig', [
            'page_url' => '/x', 'entity' => 'Client', 'rows' => $rows, 'selected' => $rows[0], 'detail' => $detail,
            'statuses' => TimeCredit::statuses(), 'period_states' => TimeCredit::periodStates(),
        ]);
        foreach (['Ticket confidentiel', 'Motif interne', 'Note interne 156', '_rate', '_value', 'EUR'] as $secret) {
            $this->assertStringNotContainsString($secret, json_encode([$rows, $detail], JSON_THROW_ON_ERROR));
        }
        foreach (['Ticket confidentiel', 'Motif interne', 'Note interne 156', '88.00', 'EUR'] as $secret) {
            $this->assertStringNotContainsString($secret, $html);
        }
        $this->assertStringContainsString('finops-customer-tasks', $html);

        // Mois hors du forfait : ramené dans la période ; forfait d'une autre entité : rien.
        $this->assertSame('2025-12', CustomerCredits::detail($credit, '2031-01', '2027-01-01')['month'] ?? '');
        $this->assertNull(CustomerCredits::detail($foreign));
        $_SESSION['glpiactive_entity'] = $this->clientB;
        $this->assertSame([], CustomerCredits::listing());
    }

    public function testTheCustomerRightIsKeptOnSimplifiedProfilesAndGivenToNobody(): void
    {
        $this->assertContains(CustomerCredits::RIGHTNAME, \Profile::$helpdesk_rights);
        $this->assertGreaterThan(0, countElementsInTable('glpi_profilerights', [
            'name' => CustomerCredits::RIGHTNAME,
        ]));
        $profile = new \Profile();
        $this->assertTrue($profile->getFromDB(1));
        ob_start();
        try {
            Profile::displayTabContentForItem($profile);
        } finally {
            $html = (string) ob_get_clean();
        }
        $this->assertStringContainsString(CustomerCredits::RIGHTNAME, $html);
    }
}
