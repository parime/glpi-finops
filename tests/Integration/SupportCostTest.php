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

use Change;
use CommonITILActor;
use Computer;
use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Finops\Allocation;
use GlpiPlugin\Finops\Config;
use GlpiPlugin\Finops\Display;
use GlpiPlugin\Finops\Install\CostTables;
use GlpiPlugin\Finops\Menu;
use GlpiPlugin\Finops\SupportAccess;
use GlpiPlugin\Finops\SupportCost;
use GlpiPlugin\Finops\SupportMath;
use Item_Ticket;
use ITILCategory;
use PHPUnit\Framework\TestCase;
use Ticket;

/**
 * Rapport des coûts du support (issue #166) sur de vrais tickets, coûts et tâches fictifs : montants
 * calculés à la main dans chaque test. Aucun texte traduit comparé.
 */
final class SupportCostTest extends TestCase
{
    use SupportFixtures;

    protected function setUp(): void
    {
        $this->openSupport();
    }

    protected function tearDown(): void
    {
        global $DB;

        $DB->delete(CostTables::RESOURCES, ['entities_id' => [$this->clientA, $this->clientB]]);
        $this->closeSupport();
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function report(array $input): array
    {
        $report = SupportCost::report(SupportCost::filters(
            $input + ['from' => '2027-01', 'to' => '2027-03', 'entity' => $this->clientA],
            0
        ));
        $this->assertNotNull($report);

        return $report;
    }

    public function testACostIsCountedOnceWithSeveralTasksAndActors(): void
    {
        $tech = $this->userId('tech');
        $normal = $this->userId('normal');
        $ticket = $this->ticket($this->clientA);
        $this->actor($ticket, $tech, CommonITILActor::ASSIGN);
        $this->actor($ticket, $normal, CommonITILActor::ASSIGN);
        $this->actor($ticket, $normal, CommonITILActor::REQUESTER);
        // 1 h 30 à 60 = 90 ; 30 min à 80 = 40 ; fixe 25,50 ; matériel 12,25 : total 167,75.
        $this->cost($ticket, ['begin_date' => '2027-01-31', 'end_date' => '2027-02-04', 'actiontime' => 5400,
            'cost_time' => 60, 'cost_fixed' => 25.5]);
        $this->cost($ticket, ['begin_date' => '2027-01-15', 'actiontime' => 1800, 'cost_time' => 80,
            'cost_material' => 12.25]);
        $this->task($ticket, 60, '2027-01-31 23:30:00', ['users_id_tech' => $tech]);
        $this->task($ticket, 20, '2027-02-01 00:00:00', ['users_id_tech' => $tech]);
        $this->task($ticket, 0, '2027-02-02 10:00:00', ['users_id_tech' => $normal]);

        foreach (SupportCost::DIMENSIONS as $by) {
            $report = $this->report(['by' => $by]);
            $total = $report['total'];
            $this->assertSame(
                [130.0, 25.5, 12.25, 167.75, 2, 1.33, 3, 1],
                [$total['time'], $total['fixed'], $total['material'], $total['total'], $total['costs'],
                    $total['hours'], $total['tasks'], $total['untimed']],
                $by
            );
            $this->assertSame(167.75, round(array_sum(array_column($report['rows'], 'total')), 2), $by);
        }

        // À cheval sur deux mois : tout en janvier, mois de la date de début. Mars vide : inconnu, pas 0.
        $months = array_column($report['months'], null, 'month');
        $this->assertSame(['2027-01', '2027-02', '2027-03'], array_keys($months));
        $this->assertSame([167.75, 1.0], [$months['2027-01']['total'], $months['2027-01']['hours']]);
        $this->assertSame([null, 0.33], [$months['2027-02']['total'], $months['2027-02']['hours']]);
        $this->assertSame([null, null], [$months['2027-03']['total'], $months['2027-03']['hours']]);
        $this->assertNull($months['2027-02']['change']);

        // Technicien : le coût sur la ligne des deux, chaque tâche sur celle de son technicien.
        $rows = $this->report(['by' => 'technician'])['rows'];
        $this->assertCount(3, $rows);
        $this->assertSame([167.75, null, null], array_column($rows, 'total'));
        $this->assertStringContainsString(' + ', $rows[0]['label']);
        $this->assertSame(1.33, $rows[1]['hours']);
        $this->assertNull($rows[2]['hours']);
    }

    public function testFilters(): void
    {
        $tech = $this->userId('tech');
        $parent = $this->make(ITILCategory::class, [
            'name' => 'Réseau fictif', 'entities_id' => 0, 'is_recursive' => 1,
        ]);
        $child = $this->make(ITILCategory::class, [
            'name' => 'Wi-Fi fictif', 'entities_id' => 0, 'is_recursive' => 1, 'itilcategories_id' => $parent,
        ]);
        $group = $this->make(\Group::class, ['name' => 'Équipe fictive', 'entities_id' => 0, 'is_recursive' => 1]);
        $one = $this->ticket($this->clientA, ['itilcategories_id' => $child]);
        $two = $this->ticket($this->clientA);
        $elsewhere = $this->ticket($this->clientB);
        foreach ([$one => 10, $two => 20, $elsewhere => 40] as $ticket => $amount) {
            $this->cost($ticket, ['begin_date' => '2027-02-10', 'cost_fixed' => $amount]);
            $this->task($ticket, $amount, '2027-02-10 09:00:00', ['users_id_tech' => $ticket === $one ? $tech : 0]);
        }
        $this->actor($one, $tech, CommonITILActor::ASSIGN);
        $this->actor($two, $tech, CommonITILActor::REQUESTER);
        $this->group($two, $group);

        $this->assertSame(30.0, $this->report([])['total']['total']);
        $this->assertSame(40.0, $this->report(['entity' => $this->clientB])['total']['total']);
        $this->assertSame(10.0, $this->report(['category' => $parent])['total']['total']);
        $this->assertSame([10.0, 0.17], $this->totals(['technician' => $tech]));
        $this->assertSame([20.0, 0.33], $this->totals(['requester' => $tech]));
        $this->assertSame([20.0, 0.33], $this->totals(['group' => $group]));
        $this->assertCount(2, $this->report(['by' => 'group'])['rows']);
        $this->assertCount(2, $this->report(['by' => 'category'])['rows']);

        // Ticket à la corbeille : plus compté.
        (new Ticket())->delete(['id' => $one]);
        $this->assertSame(20.0, $this->report([])['total']['total']);
    }

    private function group(int $ticket, int $group): void
    {
        global $DB;

        $DB->insert('glpi_groups_tickets', [
            'tickets_id' => $ticket, 'groups_id' => $group, 'type' => CommonITILActor::ASSIGN,
        ]);
    }

    /**
     * @param array<string, mixed> $input
     * @return list<float|null>
     */
    private function totals(array $input): array
    {
        $total = $this->report($input)['total'];

        return [$total['total'], $total['hours']];
    }

    public function testDatesOfACostAndUndatedOnes(): void
    {
        global $DB;

        $ticket = $this->ticket($this->clientA);
        $costs = [];
        // Jour de saisie d'un coût : absent de GLPI 11, où le coût sans autre date est signalé.
        $entryDay = $DB->fieldExists('glpi_ticketcosts', 'date_creation');
        foreach (
            [1 => ['begin_date' => null, 'end_date' => '2027-02-28'], 2 => ['date_creation' => '2027-03-31 23:59:59'],
            4 => ['date_creation' => null]] as $amount => $dates
        ) {
            $costs[$amount] = $this->cost($ticket, ['cost_fixed' => $amount]);
            if (!$entryDay) {
                unset($dates['date_creation']);
            }
            $DB->update('glpi_ticketcosts', $dates + ['begin_date' => null, 'end_date' => null], [
                'id' => $costs[$amount],
            ]);
        }
        $this->task($ticket, 30, null);
        $report = $this->report([]);
        $this->assertSame([null, 1.0, $entryDay ? 2.0 : null], array_column($report['months'], 'total'));
        $this->assertSame($entryDay ? 100.0 : null, $report['months'][2]['change']);
        $this->assertSame(['cost' => $entryDay ? 1 : 2, 'task' => 1], $report['undated']);
    }

    public function testProblemsAndChangesAndTypes(): void
    {
        $change = $this->make(Change::class, [
            'name' => 'Changement fictif', 'content' => 'Description fictive', 'entities_id' => $this->clientA,
        ]);
        $this->make(\ChangeCost::class, ['changes_id' => $change, 'name' => 'Coût', 'begin_date' => '2027-01-02',
            'cost_fixed' => 7]);
        $this->cost($this->ticket($this->clientA), ['begin_date' => '2027-01-02', 'cost_fixed' => 3]);
        $rows = $this->report(['by' => 'type'])['rows'];
        $this->assertSame([7.0, 3.0], array_column($rows, 'total'));

        // Sans droit sur les changements ni les coûts des tickets : absents et signalés.
        $_SESSION['glpiactiveprofile']['change'] = 0;
        $_SESSION['glpiactiveprofile']['ticketcost'] = 0;
        $_SESSION['glpiactiveprofile']['task'] = \CommonITILTask::SEEPUBLIC;
        $report = $this->report(['by' => 'type']);
        $this->assertSame([], $report['rows']);
        $this->assertNull($report['total']['total']);
        $missing = SupportCost::missing($report['levels']);
        $this->assertCount(3, $missing['hidden']);
        $this->assertCount(2, $missing['partial']);
    }

    public function testRefusedEntityAndFilterDefaults(): void
    {
        $filters = SupportCost::filters([], 5, '2027-02-15');
        $this->assertSame(['2026-09', '2027-02', 'entity', 5], [
            $filters['from'], $filters['to'], $filters['by'], $filters['entity'],
        ]);
        $filters = SupportCost::filters(['from' => '2027-05', 'to' => '2027-01', 'by' => 'x', 'group' => ['1']], 0);
        $this->assertSame(['2027-01', '2027-05', 'entity', 0], [
            $filters['from'], $filters['to'], $filters['by'], $filters['group'],
        ]);
        $filters = SupportCost::filters(['from' => '1990-01', 'to' => '2027-01'], 0);
        $this->assertSame('2024-02', $filters['from']);

        $_SESSION['glpishowallentities'] = 0;
        $_SESSION['glpiactiveentities'] = [$this->clientA => $this->clientA];
        $this->assertNull(SupportCost::report(SupportCost::filters(['entity' => $this->clientB], 0)));
    }

    public function testCsvHasOneRowPerMonthAndValueAndNeutralizesFormulas(): void
    {
        $category = $this->make(ITILCategory::class, ['name' => '=1+1', 'entities_id' => 0, 'is_recursive' => 1]);
        $ticket = $this->ticket($this->clientA, ['itilcategories_id' => $category]);
        $this->cost($ticket, ['begin_date' => '2027-01-05', 'cost_fixed' => 10]);
        $this->task($ticket, 90, '2027-02-05 10:00:00');
        $lines = explode("\r\n", trim(SupportCost::csv($this->report(['by' => 'category']), 'category')));
        $this->assertCount(3, $lines);
        $currency = Config::defaultCurrency();
        $this->assertSame("2027-01;'=1+1;0,00;10,00;0,00;10,00;$currency;1;;0;0", $lines[1]);
        $this->assertSame("2027-02;'=1+1;;;;;;0;1,50;1;0", $lines[2]);
    }

    public function testShowbackAddsTheSupportCostsByEntityAndCostCenter(): void
    {
        global $DB;

        $computers = [];
        foreach (['CC-1', 'cc-1 ', 'CC-2'] as $index => $center) {
            $computers[] = $id = $this->make(Computer::class, [
                'name' => 'Poste fictif ' . $index, 'entities_id' => $this->clientA,
            ]);
            $DB->insert(CostTables::RESOURCES, [
                'entities_id' => $this->clientA, 'provider' => 'generic', 'resource' => 'support-' . $index,
                'itemtype' => Computer::class, 'items_id' => $id,
                'tags' => json_encode([Allocation::costCenterTag() => $center]),
            ]);
        }
        // Une même valeur sur deux matériels ; deux valeurs différentes ; aucun matériel.
        $tickets = [];
        foreach ([[$computers[0], $computers[1]], [$computers[0], $computers[2]], []] as $index => $assets) {
            $tickets[] = $ticket = $this->ticket($this->clientA);
            $this->cost($ticket, ['begin_date' => '2027-01-05', 'cost_fixed' => 10 ** $index, 'actiontime' => 0]);
            foreach ($assets as $asset) {
                $this->make(Item_Ticket::class, [
                    'tickets_id' => $ticket, 'itemtype' => Computer::class, 'items_id' => $asset,
                ]);
            }
        }
        $lines = array_values(array_filter(
            SupportCost::showbackLines('2027-01', '2027-01'),
            fn (array $line): bool => $line['entities_id'] === $this->clientA
        ));
        $this->assertSame(111.0, array_sum(array_column($lines, 'total')));
        $found = [];
        foreach (Allocation::showback('2027-01', '2027-01', 'cost_center', '', $lines) as $table) {
            foreach ($table['rows'] as $row) {
                $found[$row['key']] = $row['cost'];
            }
            $found['?'] = $table['unallocated'];
        }
        $this->assertSame(['cc-1' => 1.0, '?' => 110.0], $found);
        $tables = Allocation::showback('2027-01', '2027-01', 'entity', '', $lines);
        $this->assertSame((string) $this->clientA, $tables[0]['rows'][0]['key']);
        $this->assertSame(111.0, $tables[0]['rows'][0]['cost']);

        $centers = SupportCost::ticketCostCenters($tickets);
        $this->assertSame('cc-1', mb_strtolower(trim($centers[$tickets[0]])));
        $this->assertSame('', $centers[$tickets[1]]);
        $this->assertArrayNotHasKey($tickets[2], $centers);
        $this->assertSame([], SupportCost::ticketCostCenters([]));

        // Sans droit sur les coûts : rien n'est ajouté.
        foreach (['ticketcost', 'problem', 'change'] as $right) {
            $_SESSION['glpiactiveprofile'][$right] = 0;
        }
        $this->assertSame([], SupportCost::showbackLines('2027-01', '2027-01'));
    }

    public function testPageShowsTheFiguresAndTheMissingRights(): void
    {
        $ticket = $this->ticket($this->clientA);
        $this->cost($ticket, ['begin_date' => '2027-01-05', 'cost_fixed' => 1234.5]);
        $this->task($ticket, 0, '2027-01-05 10:00:00');
        $this->task($ticket, 0, null);
        $filters = SupportCost::filters(['from' => '2027-01', 'to' => '2027-02', 'entity' => $this->clientA], 0);
        $_SESSION['glpiactiveprofile']['change'] = 0;
        $_SESSION['glpiactiveprofile']['task'] = \CommonITILTask::SEEPUBLIC;
        $report = SupportCost::report($filters);
        $this->assertNotNull($report);
        $variables = [
            'tabs' => Menu::tabs(Menu::TAB_OVERVIEW), 'page_url' => '/x', 'export_url' => '/x', 'filters' => $filters,
            'costs_url' => '/x', 'time_url' => '/x', 'dimensions' => SupportCost::dimensions(),
            'report' => $report, 'max_rows' => 0, 'max_months' => SupportMath::MAX_MONTHS,
        ] + SupportCost::missing($report['levels']);
        $html = TemplateRenderer::getInstance()->render('@finops/supportcost.html.twig', $variables);
        $this->assertStringContainsString(Display::number(1234.5), $html);
        $this->assertStringContainsString('ti-eye-off', $html);
        $this->assertStringContainsString('ti-calendar-off', $html);
        $this->assertStringContainsString('finops-support-months', $html);
        $empty = SupportCost::report(['from' => '2020-01', 'to' => '2020-01'] + $filters);
        $html = TemplateRenderer::getInstance()->render(
            '@finops/supportcost.html.twig',
            ['report' => $empty] + $variables
        );
        $this->assertStringNotContainsString('finops-support-months', $html);
        $this->assertSame(SupportAccess::NONE, $report['levels'][Change::class]['cost']);
    }
}
