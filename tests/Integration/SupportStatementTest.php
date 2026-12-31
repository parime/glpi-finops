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

use CommonITILTask;
use Contract;
use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Finops\AccountingExport;
use GlpiPlugin\Finops\Config;
use GlpiPlugin\Finops\Display;
use GlpiPlugin\Finops\Install\SupportTables;
use GlpiPlugin\Finops\Install\TimeCreditTables;
use GlpiPlugin\Finops\Menu;
use GlpiPlugin\Finops\SupportAccess;
use GlpiPlugin\Finops\SupportFees;
use GlpiPlugin\Finops\SupportMath;
use GlpiPlugin\Finops\SupportNames;
use GlpiPlugin\Finops\SupportRates;
use GlpiPlugin\Finops\SupportStatement;
use GlpiPlugin\Finops\TimeCredit;
use GlpiPlugin\Finops\TimeCreditMonitor;
use PHPUnit\Framework\TestCase;
use TaskCategory;
use Ticket;
use Ticket_Contract;
use TicketTask;

/**
 * Relevé mensuel du temps passé (issue #166) : tarifs, forfaits, catégories non facturables, devises,
 * clôture, exports et droits, sur de vraies tâches fictives. Aucun texte traduit comparé.
 */
final class SupportStatementTest extends TestCase
{
    use SupportFixtures;

    private const MONTH = '2025-11';

    protected function setUp(): void
    {
        $this->openSupport();
    }

    protected function tearDown(): void
    {
        global $DB;

        $DB->delete(SupportTables::RATES, ['users_id' => [$this->userId('tech'), $this->userId('normal')]]);
        $this->closeSupport();
    }

    /**
     * @return array<string, mixed>
     */
    private function build(?int $entity = null, string $month = self::MONTH): array
    {
        $statement = SupportStatement::build($entity ?? $this->clientA, true, $month);
        $this->assertNotNull($statement);

        return $statement;
    }

    /**
     * @return array{entity: int, recursive: bool, month: string}
     */
    private function filters(string $month = self::MONTH): array
    {
        return ['entity' => $this->clientA, 'recursive' => true, 'month' => $month];
    }

    public function testRatesAndSettings(): void
    {
        $tech = $this->userId('tech');
        $category = $this->make(TaskCategory::class, ['name' => 'Trajet fictif', 'entities_id' => 0]);
        $saved = Config::saveSupport([
            'support_rate' => '75,5', 'support_free_categories' => [(string) $category, '999999', 'x', ['1']],
        ]);
        $this->assertSame([
            'support_rate' => '75.5', 'support_free_categories' => (string) $category, 'credit_ticket_costs' => '0',
        ], $saved);
        $this->assertSame(75.5, SupportRates::defaultRate());
        $this->assertSame([$category], SupportRates::freeCategories());
        $this->assertSame('', Config::saveSupport(['support_rate' => 'abc'])['support_rate']);
        $this->assertNull(SupportRates::defaultRate());
        $this->assertSame([], SupportRates::ids('x'));

        $this->assertFalse(SupportRates::save(0, '50', 'EUR'));
        $this->assertFalse(SupportRates::save(99999999, '50', 'EUR'));
        $this->assertFalse(SupportRates::save($tech, 'abc', 'EUR'));
        $this->assertTrue(SupportRates::save($tech, '50', 'chf'));
        $this->assertTrue(SupportRates::save($tech, '60', '?'));
        $this->assertSame(
            ['rate' => 60.0, 'currency' => Config::defaultCurrency()],
            SupportRates::byTechnician()[$tech]
        );
        $this->assertContains($tech, array_column(SupportRates::listing(), 'users_id'));
        SupportRates::delete($tech);
        $this->assertArrayNotHasKey($tech, SupportRates::byTechnician());

        $this->assertStringContainsString('99999999', SupportNames::users([99999999])[99999999]);
        $this->assertSame([], SupportNames::tree('glpi_entities', []));
    }

    public function testLinesAmountsAndStatuses(): void
    {
        $tech = $this->userId('tech');
        $normal = $this->userId('normal');
        $parent = $this->make(TaskCategory::class, ['name' => 'Interne fictif', 'entities_id' => 0]);
        $free = $this->make(TaskCategory::class, [
            'name' => 'Trajet fictif', 'entities_id' => 0, 'taskcategories_id' => $parent,
        ]);
        Config::saveSupport(['support_rate' => '60', 'support_free_categories' => [$parent]]);
        $this->assertTrue(SupportRates::save($tech, '99.99', 'CHF'));
        $ticket = $this->ticket($this->clientA);
        // 20 min à 99,99 CHF = 33,33 ; 1 h 30 à 60 = 90 ; 30 min le dernier soir du mois = 30.
        $this->task($ticket, 20, '2025-11-01 00:00:00', ['users_id_tech' => $tech]);
        $this->task($ticket, 90, '2025-11-10 09:00:00', ['users_id_tech' => $normal]);
        $this->task($ticket, 30, '2025-11-30 23:59:59');
        $this->task($ticket, 45, '2025-11-11 09:00:00', ['taskcategories_id' => $free]);
        $this->task($ticket, 0, '2025-11-12 09:00:00');
        $excluded = $this->task($ticket, 15, '2025-11-13 09:00:00');
        $this->assertTrue(TimeCreditMonitor::setExcluded($excluded, true, 'Garantie'));
        // Hors du mois, autre client, sans date : pas dans le relevé.
        $this->task($ticket, 60, '2025-12-01 00:00:00');
        $this->task($this->ticket($this->clientB), 60, '2025-11-10 09:00:00');
        $this->task($ticket, 60, null);

        $statement = $this->build();
        $this->assertSame(SupportAccess::FULL, $statement['level']);
        $this->assertSame(
            [33.33, 90.0, null, null, null, 30.0],
            array_column($statement['lines'], 'amount')
        );
        $this->assertSame([
            SupportMath::BILLABLE, SupportMath::BILLABLE, SupportMath::NOT_BILLABLE, SupportMath::BILLABLE,
            SupportMath::EXCLUDED, SupportMath::BILLABLE,
        ], array_column($statement['lines'], 'status'));
        $total = $statement['total'];
        $default = Config::defaultCurrency();
        $this->assertSame(['CHF' => 33.33, $default => 120.0], $total['amounts']);
        $this->assertSame([2.33, 0.75, 0.25], [
            $total['hours']['billable'], $total['hours']['not_billable'], $total['hours']['excluded'],
        ]);
        $this->assertSame([6, 1, 0, 1], [
            $total['tasks'], $total['untimed'], $total['unrated'], $statement['undated'],
        ]);
        $this->assertSame([$this->clientA], array_column($statement['clients'], 'id'));

        // Plus de tarif par défaut : montants inconnus, signalés, pas d'export comptable.
        Config::saveSupport([]);
        $statement = $this->build();
        $this->assertSame(['CHF' => 33.33], $statement['total']['amounts']);
        $this->assertSame(4, $statement['total']['unrated']);
        $this->assertNull(SupportStatement::accountingFile($statement, $this->filters()));
        TimeCreditMonitor::setExcluded($excluded, false);
    }

    public function testATaskCoveredByATimeCreditIsFlaggedOnce(): void
    {
        Config::saveSupport(['support_rate' => '60']);
        $ticket = $this->ticket($this->clientA);
        foreach (['Contrat fictif 1', 'Contrat fictif 2'] as $name) {
            $contract = $this->make(Contract::class, ['name' => $name, 'entities_id' => $this->clientA]);
            $this->make(Ticket_Contract::class, ['tickets_id' => $ticket, 'contracts_id' => $contract]);
            $credit = $this->make(TimeCredit::class, [
                'contracts_id' => $contract, 'begin_date' => '2025-11-01', 'end_date' => '2025-11-15',
                'quantity' => 10, 'notify' => 0,
            ]);
        }
        $this->task($ticket, 60, '2025-11-15 23:00:00');
        $this->task($ticket, 60, '2025-11-16 00:00:00');
        $statement = $this->build();
        $this->assertSame(
            [SupportMath::CREDIT, SupportMath::BILLABLE],
            array_column($statement['lines'], 'status')
        );
        $this->assertSame([1.0, 1.0], [
            $statement['total']['hours']['credit'], $statement['total']['hours']['billable'],
        ]);
        $this->assertSame([60.0], array_values($statement['total']['amounts']));

        // Forfaits désactivés : la tâche redevient facturable.
        global $DB;
        $DB->update(TimeCreditTables::CREDITS, ['is_active' => 0], ['entities_id' => $this->clientA]);
        $this->assertSame([120.0], array_values($this->build()['total']['amounts']));
        $this->assertGreaterThan(0, $credit);
    }

    public function testAClosedMonthNoLongerChangesAndIsNeverBilledTwice(): void
    {
        global $DB;

        Config::saveSupport(['support_rate' => '60']);
        $ticket = $this->ticket($this->clientA, ['name' => 'Titre initial']);
        $task = $this->task($ticket, 60, '2025-11-10 09:00:00');
        $gone = $this->task($ticket, 30, '2025-11-11 09:00:00');
        $this->assertSame([$this->clientA], $this->build()['open']);
        $result = SupportStatement::requestClose($this->filters());
        $this->assertTrue($result['done']);
        $this->assertStringContainsString(Display::month(self::MONTH), $result['message']);
        $this->assertFalse(SupportStatement::requestClose($this->filters())['done']);

        // Durée, tarif, titre et suppression ensuite : le relevé clos garde ses lignes.
        Config::saveSupport(['support_rate' => '100']);
        $DB->update('glpi_tickettasks', ['actiontime' => 36000], ['id' => $task]);
        $DB->update('glpi_tickets', ['name' => 'Titre changé'], ['id' => $ticket]);
        $this->assertTrue((new TicketTask())->delete(['id' => $gone], true));
        $this->task($ticket, 15, '2025-11-20 09:00:00');
        $statement = $this->build();
        $this->assertSame([[60.0, true, 'Titre initial'], [30.0, true, 'Titre initial']], array_map(
            static fn (array $line): array => [$line['amount'], $line['frozen'], $line['ticket']],
            $statement['lines']
        ));
        $this->assertSame([$this->clientA], $statement['closed']);
        $this->assertSame([], $statement['open']);
        // La tâche ajoutée après la clôture est signalée, pas facturée.
        $this->assertSame(1, $statement['clients'][0]['late']);

        // Ticket déplacé chez un autre client : la tâche close n'y est pas facturée de nouveau.
        $DB->update('glpi_tickets', ['entities_id' => $this->clientB], ['id' => $ticket]);
        $moved = $this->build($this->clientB);
        $this->assertSame(
            [SupportMath::ALREADY_BILLED, SupportMath::BILLABLE],
            array_column($moved['lines'], 'status')
        );
        $this->assertSame([25.0], array_values($moved['total']['amounts']));
        $DB->update('glpi_tickets', ['entities_id' => $this->clientA], ['id' => $ticket]);

        // Droits partiels : seulement les lignes des tâches lisibles, la tâche supprimée ne l'est plus.
        $_SESSION['glpiactiveprofile']['task'] = CommonITILTask::SEEPUBLIC;
        $partial = $this->build();
        $this->assertSame(SupportAccess::PARTIAL, $partial['level']);
        $this->assertSame([$task], array_column($partial['lines'], 'id'));
        $DB->update('glpi_tickettasks', ['is_private' => 1], ['id' => $task]);
        $this->assertSame([], $this->build()['lines']);
        $this->assertNotSame('', SupportStatement::closeRefusal(self::MONTH));
        $_SESSION = $this->session;

        // Réouverture : de nouveau lu dans GLPI (10 h à 100 et 15 min à 100).
        $this->assertTrue(SupportStatement::requestReopen($this->filters())['done']);
        $this->assertFalse(SupportStatement::requestReopen($this->filters())['done']);
        $this->assertSame([1025.0], array_values($this->build()['total']['amounts']));
        $this->assertSame(0, SupportStatement::close($this->clientA, true, self::MONTH) - 1);
        $actions = array_column(AccountingExport::journal(), 'action');
        $this->assertContains(AccountingExport::ACTION_SUPPORT_CLOSE, $actions);
        $this->assertContains(AccountingExport::ACTION_SUPPORT_REOPEN, $actions);
    }

    public function testRefusals(): void
    {
        $this->assertSame('', SupportStatement::closeRefusal('2027-01', '2027-02-01'));
        $this->assertNotSame('', SupportStatement::closeRefusal('2027-02', '2027-02-28'));
        $this->assertFalse(SupportStatement::requestClose($this->filters('2999-01'))['done']);

        $_SESSION['glpiactiveprofile']['task'] = 0;
        $this->task($this->ticket($this->clientA), 60, '2025-11-10 09:00:00');
        $statement = $this->build();
        $this->assertSame([SupportAccess::NONE, [], []], [
            $statement['level'], $statement['lines'], $statement['clients'],
        ]);
        $this->assertNull(SupportStatement::accountingFile($statement, $this->filters()));
        $_SESSION = $this->session;

        $_SESSION['glpishowallentities'] = 0;
        $_SESSION['glpiactiveentities'] = [$this->clientB => $this->clientB];
        $this->assertNull(SupportStatement::build($this->clientA, true, self::MONTH));
        $this->assertSame(0, SupportStatement::close($this->clientA, true, self::MONTH));
        $this->assertSame(0, SupportStatement::reopen($this->clientA, true, self::MONTH));
    }

    public function testSettingsShowTheChosenCategories(): void
    {
        // GLPI 11 lit la sélection multiple dans « value », GLPI 12 aussi dans « values » : sans elle,
        // enregistrer l'onglet effacerait les catégories choisies.
        $category = $this->make(\TaskCategory::class, ['name' => 'Trajet fictif 166', 'entities_id' => 0]);
        $html = \Glpi\Application\View\TemplateRenderer::getInstance()->render('@finops/_config_support.html.twig', [
            'values' => ['support_rate' => '', 'credit_ticket_costs' => 0], 'currency' => 'EUR', 'support_rates' => [],
            'support_categories' => [$category],
        ]);
        $this->assertStringContainsString('Trajet fictif 166', $html);
    }

    public function testFiltersAndUrl(): void
    {
        $this->assertSame(
            ['entity' => 3, 'recursive' => true, 'month' => '2026-12'],
            SupportStatement::filters([], 3, '2027-01-04')
        );
        $input = ['entity' => ['x'], 'recursive' => '0', 'month' => '2027-13'];
        $filters = SupportStatement::filters($input, 3, '2027-01-04');
        $this->assertSame(['entity' => 3, 'recursive' => false, 'month' => '2026-12'], $filters);
        $this->assertStringEndsWith(
            '/front/supporttime.php?entity=3&recursive=0&month=2026-12',
            SupportStatement::url($filters)
        );
    }

    public function testExports(): void
    {
        global $DB;

        Config::saveSupport(['support_rate' => '60']);
        $ticket = $this->ticket($this->clientA, ['name' => '=cmd']);
        $this->task($ticket, 20, '2025-11-10 09:00:00');
        $this->task($ticket, 70, '2025-11-11 09:00:00');
        $this->task($ticket, 0, '2025-11-12 09:00:00');
        $statement = $this->build();
        $file = SupportStatement::file($statement, $this->filters());
        $this->assertStringEndsWith('.csv', $file['filename']);
        $lines = array_map(
            static fn (string $line): array => str_getcsv($line, ';', '"', ''),
            explode("\r\n", trim($file['content']))
        );
        $currency = Config::defaultCurrency();
        $this->assertCount(5, $lines);
        $this->assertSame([(string) $ticket, "'=cmd", '20', '0,33', '60,00', '20,00', $currency], [
            $lines[1][2], $lines[1][3], $lines[1][6], $lines[1][7], $lines[1][9], $lines[1][10], $lines[1][11],
        ]);
        // Durée non saisie : cellules vides, pas 0.
        $this->assertSame(['', '', ''], [$lines[3][6], $lines[3][7], $lines[3][10]]);
        $this->assertSame(['90,00', $currency], [$lines[4][10], $lines[4][11]]);

        $rows = SupportStatement::accountingRows($statement);
        $this->assertSame([[90.0, 2, $this->clientA]], array_map(
            static fn (array $row): array => [$row['amount'], $row['lines'], $row['entity_id']],
            $rows
        ));
        $file = SupportStatement::accountingFile($statement, $this->filters());
        $this->assertNotNull($file);
        $this->assertStringContainsString(self::MONTH, $file['content']);
        $entry = array_values(array_filter(
            AccountingExport::journal(),
            static fn (array $row): bool => $row['action'] === AccountingExport::ACTION_SUPPORT_EXPORT
        ))[0];
        $this->assertSame([self::MONTH, 1, ''], [$entry['month'], $entry['rows'], $entry['totals']]);
        $this->assertNotSame('', $entry['format']);
    }

    public function testPagesShowTheStatement(): void
    {
        Config::saveSupport(['support_rate' => '60']);
        $ticket = $this->ticket($this->clientA, ['name' => 'Titre <b>fictif</b>']);
        $this->task($ticket, 90, '2025-11-10 09:00:00', ['users_id_tech' => $this->userId('tech')]);
        $this->task($ticket, 0, '2025-11-10 09:00:00');
        $this->task($ticket, 0, null);
        $statement = $this->build();
        $render = fn (array $statement, string $refusal = ''): string => TemplateRenderer::getInstance()->render(
            '@finops/supporttime.html.twig',
            [
                'tabs' => Menu::tabs(Menu::TAB_OVERVIEW), 'page_url' => '/x', 'costs_url' => '/x', 'time_url' => '/x',
                'export_url' => '/x', 'form_url' => '/form', 'filters' => $this->filters(),
                'statement' => $statement, 'statuses' => SupportStatement::statuses(), 'max_lines' => 1,
                'can_manage' => true, 'can_reopen' => true, 'close_refusal' => $refusal, 'config_url' => '/config',
                'fee_types' => SupportFees::types(), 'currency' => 'EUR',
                'credits' => [], 'entities' => SupportStatement::names($statement), 'pdf_refusal' => '',
            ]
        );
        $html = $render($statement);
        $this->assertStringContainsString('90.00', $html);
        $this->assertStringContainsString('Titre &lt;b&gt;fictif', $html);
        $this->assertStringContainsString('name="close"', $html);
        $this->assertStringContainsString('name="accounting"', $html);
        $this->assertStringNotContainsString('name="reopen"', $html);
        $this->assertStringContainsString('REFUS', $render($statement, 'REFUS'));

        SupportStatement::close($this->clientA, true, self::MONTH);
        $this->assertStringContainsString('name="reopen"', $render($this->build()));
        Config::saveSupport([]);
        $_SESSION['glpiactiveprofile']['task'] = CommonITILTask::SEEPUBLIC;
        $html = $render($this->build());
        $this->assertStringNotContainsString('name="reopen"', $html);
        $this->assertStringNotContainsString('name="accounting"', $html);
        $_SESSION['glpiactiveprofile']['task'] = 0;
        $html = $render($this->build());
        $this->assertStringContainsString('ti-eye-off', $html);
        $this->assertStringNotContainsString('name="close"', $html);
        $this->assertSame(SupportAccess::NONE, SupportAccess::level(Ticket::class, 'task'));
    }
}
