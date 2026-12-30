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

use Contract;
use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Finops\Config;
use GlpiPlugin\Finops\Install\SupportTables;
use GlpiPlugin\Finops\Menu;
use GlpiPlugin\Finops\SupportAccess;
use GlpiPlugin\Finops\SupportFees;
use GlpiPlugin\Finops\SupportPdf;
use GlpiPlugin\Finops\SupportRates;
use GlpiPlugin\Finops\SupportStatement;
use GlpiPlugin\Finops\SupportUncovered;
use GlpiPlugin\Finops\TimeCredit;
use GlpiPlugin\Finops\TimeCreditMonitor;
use PHPUnit\Framework\TestCase;
use Ticket;
use Ticket_Contract;

/**
 * Frais forfaitaires du relevé et tickets hors contrat (issue #156). Données fictives, aucun texte traduit
 * comparé.
 */
final class SupportFeesTest extends TestCase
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
     * @param array<string, mixed> $input
     */
    private function fee(array $input = []): string
    {
        return SupportFees::add($input + [
            'fee_entity' => (string) $this->clientA, 'fee_date' => '2025-11-12', 'fee_type' => 'travel',
            'fee_name' => 'Trajet fictif', 'fee_amount' => '45,50', 'fee_currency' => 'eur', 'fee_ticket' => '',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function build(string $month = self::MONTH): array
    {
        $statement = SupportStatement::build($this->clientA, true, $month);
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

    public function testRefusals(): void
    {
        $foreign = $this->ticket($this->clientB);
        foreach (
            [
                ['fee_entity' => '99999999'], ['fee_entity' => ''], ['fee_date' => '2025-02-30'],
                ['fee_amount' => '0'], ['fee_amount' => '-5'], ['fee_amount' => 'abc'], ['fee_amount' => ['1']],
                ['fee_currency' => 'EURO'], ['fee_ticket' => (string) $foreign], ['fee_ticket' => '99999999'],
            ] as $input
        ) {
            $this->assertNotSame('', $this->fee($input), json_encode($input, JSON_THROW_ON_ERROR));
        }
        $this->assertSame([], $this->build()['fees']);
        $this->assertFalse(SupportFees::delete(99999999));
    }

    public function testFeesEnterTheStatementTheExportsAndThePdf(): void
    {
        Config::saveSupport(['support_rate' => '60']);
        $ticket = $this->ticket($this->clientA, ['name' => 'Panne <b>fictive</b>']);
        $this->task($ticket, 60, '2025-11-10 09:00:00');
        $this->assertSame('', $this->fee(['fee_ticket' => (string) $ticket]));
        $this->assertSame('', $this->fee(['fee_type' => 'inconnu', 'fee_name' => '', 'fee_amount' => '100']));
        $this->assertSame('', $this->fee(['fee_date' => '2025-11-30', 'fee_currency' => 'CHF', 'fee_amount' => 20]));
        $this->assertSame('', $this->fee(['fee_date' => '2025-12-01']));

        $statement = $this->build();
        $this->assertSame([45.5, 100.0, 20.0], array_column($statement['fees'], 'amount'));
        $this->assertSame(['travel', 'other', 'travel'], array_column($statement['fees'], 'type'));
        $this->assertSame(['CHF' => 20.0, 'EUR' => 205.5], $statement['total']['amounts']);
        $this->assertSame(['CHF' => 20.0, 'EUR' => 145.5], $statement['total']['fees']);
        $this->assertSame(['CHF' => 20.0, 'EUR' => 205.5], $statement['clients'][0]['amounts']);
        $this->assertSame(1, $statement['clients'][0]['tasks']);
        $this->assertSame([205.5, 20.0], array_column(SupportStatement::accountingRows($statement), 'amount'));
        $this->assertSame([3, 1], array_column(SupportStatement::accountingRows($statement), 'lines'));
        $csv = SupportStatement::csv($statement);
        $this->assertSame(7, substr_count(trim($csv), "\n") + 1);
        $this->assertStringContainsString('45,5', $csv);

        $section = SupportPdf::sections($statement, self::MONTH)[0];
        $plain = implode('', SupportPdf::html($section, self::MONTH, false));
        $this->assertStringContainsString('Trajet fictif', $plain);
        $this->assertStringNotContainsString('45.50', $plain);
        $this->assertStringNotContainsString('<b>fictive', $plain);
        $this->assertStringContainsString('45.50', implode('', SupportPdf::html($section, self::MONTH, true)));
        $this->assertStringStartsWith('%PDF-', SupportPdf::file($statement, $this->filters(), true)['content']);

        // Un mois sans tâche, mais avec un frais, se voit et s'exporte.
        $december = $this->build('2025-12');
        $this->assertSame([[], ['EUR' => 45.5]], [$december['lines'], $december['clients'][0]['amounts']]);
        $this->assertCount(1, SupportStatement::accountingRows($december));

        // Sans aucun droit sur les tâches, rien ; ticket illisible : son seul numéro.
        $rights = $_SESSION['glpiactiveprofile'];
        $_SESSION['glpiactiveprofile']['ticket'] = Ticket::READMY;
        $fee = $this->build()['fees'][0];
        $this->assertSame([$ticket, '', false], [$fee['tickets_id'], $fee['ticket'], $fee['readable']]);
        $_SESSION['glpiactiveprofile']['task'] = 0;
        $this->assertSame([], $this->build()['fees']);
        $_SESSION['glpiactiveprofile'] = $rights;

        $this->assertTrue(SupportFees::delete($statement['fees'][1]['id']));
        $this->assertCount(2, $this->build()['fees']);
    }

    public function testClosingFreezesTheFeesAndReopeningFreesThem(): void
    {
        global $DB;

        $ticket = $this->ticket($this->clientA, ['name' => 'Titre initial']);
        $this->assertSame('', $this->fee(['fee_ticket' => (string) $ticket]));
        $id = $this->build()['fees'][0]['id'];
        $this->assertTrue(SupportStatement::requestClose($this->filters())['done']);
        $DB->update('glpi_tickets', ['name' => 'Autre titre'], ['id' => $ticket]);

        $statement = $this->build();
        $this->assertSame([true, 'Titre initial', 45.5], [
            $statement['fees'][0]['frozen'], $statement['fees'][0]['ticket'], $statement['fees'][0]['amount'],
        ]);
        $this->assertSame(['EUR' => 45.5], $statement['total']['amounts']);
        $this->assertNotNull($statement['clients'][0]['closed']);
        // Mois clos : ni ajout, ni suppression ; les autres mois restent ouverts.
        $this->assertNotSame('', $this->fee());
        $this->assertFalse(SupportFees::delete($id));
        $this->assertSame('', $this->fee(['fee_date' => '2025-12-02']));

        $this->assertTrue(SupportStatement::requestReopen($this->filters())['done']);
        $fee = $this->build()['fees'][0];
        $this->assertSame([$id, false, 'Autre titre'], [$fee['id'], $fee['frozen'], $fee['ticket']]);
        $this->assertTrue(SupportFees::delete($id));
        $this->assertSame(0, countElementsInTable(SupportTables::FEES, ['id' => $id]));
    }

    public function testUncoveredTicketsAndTheirReason(): void
    {
        $contract = $this->make(Contract::class, ['name' => 'Contrat fictif 156', 'entities_id' => $this->clientA]);
        $credit = $this->make(TimeCredit::class, [
            'contracts_id' => $contract, 'name' => 'Forfait fictif 156', 'begin_date' => '2025-11-01',
            'end_date' => '2025-11-30', 'quantity' => 10, 'notify' => 0,
        ]);
        $loose = $this->ticket($this->clientA, ['name' => 'Sans contrat']);
        $this->task($loose, 90, '2025-11-05 09:00:00');
        $this->task($loose, 30, '2025-12-05 09:00:00');
        $this->task($loose, 0, '2025-11-06 09:00:00');
        $excluded = $this->task($loose, 600, '2025-11-07 09:00:00');
        $this->assertTrue(TimeCreditMonitor::setExcluded($excluded, true, 'Garantie'));
        // Couvert en novembre, plus en décembre.
        $partly = $this->ticket($this->clientA, ['name' => 'Couvert en partie']);
        $this->make(Ticket_Contract::class, ['tickets_id' => $partly, 'contracts_id' => $contract]);
        $this->task($partly, 60, '2025-11-05 09:00:00');
        $this->task($partly, 45, '2025-12-05 09:00:00');
        $this->task($this->ticket($this->clientB), 60, '2025-11-05 09:00:00');

        $filters = SupportUncovered::filters(
            ['entity' => (string) $this->clientA, 'from' => '2025-12', 'to' => '2025-11'],
            0
        );
        $this->assertSame(['2025-11', '2025-12'], [$filters['from'], $filters['to']]);
        $report = SupportUncovered::report($filters);
        $this->assertNotNull($report);
        $this->assertSame([[$loose, 2.0, 2, 'no_contract'], [$partly, 0.75, 1, 'no_credit']], array_map(
            static fn (array $row): array => [$row['id'], $row['hours'], $row['tasks'], $row['reason']],
            $report['rows']
        ));
        $this->assertSame([2.75, 3], [$report['hours'], $report['tasks']]);
        $this->assertSame(['Forfait fictif 156'], array_column($report['rows'][0]['suggestions'], 'name'));
        $this->assertSame(['Contrat fictif 156'], array_column($report['rows'][1]['contracts'], 'name'));
        $this->assertStringContainsString('id=' . $credit, $report['rows'][0]['suggestions'][0]['url']);
        $this->assertSame(3, substr_count(trim(SupportUncovered::csv($report)), "\n") + 1);
        $html = TemplateRenderer::getInstance()->render('@finops/supportuncovered.html.twig', [
            'tabs' => [], 'page_url' => Menu::url(Menu::TAB_SUPPORT_UNCOVERED), 'filters' => $filters,
            'report' => $report, 'reasons' => SupportUncovered::reasons(), 'max_rows' => 1,
        ]);
        $this->assertStringContainsString('Sans contrat', $html);
        $this->assertStringNotContainsString('Couvert en partie', $html);

        // Mois clos : les tâches déjà dans un relevé sont signalées.
        $this->assertTrue(SupportStatement::requestClose($this->filters())['done']);
        $this->assertSame([1, 0], array_column(SupportUncovered::report($filters)['rows'] ?? [], 'billed'));

        $this->assertNull(SupportUncovered::report(['entity' => 99999999] + $filters));
        $_SESSION['glpiactiveprofile']['task'] = 0;
        $report = SupportUncovered::report($filters);
        $this->assertSame([SupportAccess::NONE, []], [$report['level'] ?? '', $report['rows'] ?? null]);
        $this->assertSame([], SupportRates::freeCategories());
    }

    public function testAParentCreditIsSuggestedButNeverAppliesByItself(): void
    {
        $contract = $this->make(Contract::class, [
            'name' => 'Contrat racine 156', 'entities_id' => 0, 'is_recursive' => 1,
        ]);
        $credit = $this->make(TimeCredit::class, [
            'contracts_id' => $contract, 'name' => 'Forfait racine 156', 'begin_date' => '2025-11-01',
            'end_date' => '2025-11-30', 'quantity' => 10, 'notify' => 0,
        ]);
        $ticket = $this->ticket($this->clientA);
        $this->task($ticket, 60, '2025-11-05 09:00:00');
        $filters = ['entity' => $this->clientA, 'recursive' => true, 'from' => self::MONTH, 'to' => self::MONTH];
        $rows = SupportUncovered::report($filters)['rows'] ?? [];
        $names = array_column($rows[0]['suggestions'], 'parent', 'name');
        $this->assertTrue($names['Forfait racine 156'] ?? null);

        $this->make(Ticket_Contract::class, ['tickets_id' => $ticket, 'contracts_id' => $contract]);
        $this->assertSame([], SupportUncovered::report($filters)['rows'] ?? null);
        $item = new TimeCredit();
        $this->assertTrue($item->getFromDB($credit));
        $shown = TimeCredit::present($item->fields);
        $this->assertSame([1.0, true], [$shown['consumed'], $shown['has_children']]);
    }
}
