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

use Budget;
use Change;
use CommonDBTM;
use Computer;
use GlpiPlugin\Finops\Display;
use GlpiPlugin\Finops\Estimate;
use GlpiPlugin\Finops\EstimateActual;
use GlpiPlugin\Finops\EstimateProject;
use GlpiPlugin\Finops\EstimateStore;
use GlpiPlugin\Finops\Import\CostImporter;
use GlpiPlugin\Finops\Import\CsvCostParser;
use GlpiPlugin\Finops\Install\CostTables;
use GlpiPlugin\Finops\Install\ExchangeRateTables;
use GlpiPlugin\Finops\Menu;
use GlpiPlugin\Finops\Resource;
use Item_Project;
use Itil_Project;
use Project;
use ProjectTask;
use ProjectTask_Ticket;
use ProjectTeam;
use Session;
use Ticket;

/**
 * Estimation d'un projet (issue #170) : droits de GLPI sur les projets, total avec les tickets et changements liés,
 * sans double compte ni montant illisible. Données fictives. Aucun texte traduit comparé.
 */
final class EstimateProjectTest extends EstimateTestCase
{
    /**
     * @param array<string, mixed> $input
     */
    private function project(array $input = []): Project
    {
        $project = new Project();
        $this->make($project, $input + ['name' => 'Nouveau site', 'entities_id' => $this->entity]);

        return $project;
    }

    private function link(Project $project, CommonDBTM $item): void
    {
        $this->make(new Itil_Project(), [
            'projects_id' => $project->getID(), 'itemtype' => $item::getType(), 'items_id' => $item->getID(),
        ]);
    }

    private function task(Project $project, Ticket $ticket): ProjectTask
    {
        $task = new ProjectTask();
        $this->make($task, ['name' => 'Installer', 'projects_id' => $project->getID()]);
        $this->make(new ProjectTask_Ticket(), [
            'projecttasks_id' => $task->getID(), 'tickets_id' => $ticket->getID(),
        ]);

        return $task;
    }

    /**
     * Élément renommé, avec une ligne à ce prix mensuel.
     *
     * @template T of CommonDBTM
     * @param T $item
     * @return T
     */
    private function priced(CommonDBTM $item, string $name, string $price): CommonDBTM
    {
        $item->update(['id' => $item->getID(), 'name' => $name]);
        $item->getFromDB($item->getID());
        self::line($item, ['quantity' => '1', 'unit_price' => $price]);

        return $item;
    }

    /**
     * @param array<string, mixed> $rights
     */
    private function profile(array $rights): void
    {
        $_SESSION['glpiactiveprofile'] = $rights + [Menu::RIGHTNAME => READ | UPDATE] + $this->session;
    }

    /**
     * @return array<string, mixed>
     */
    private function total(Project $project): array
    {
        $total = EstimateProject::of($project);
        $this->assertNotNull($total);

        return $total;
    }

    public function testEachLinkedRecordCountsOnce(): void
    {
        $project = $this->project();
        self::line($project, ['name' => 'Ligne du projet', 'quantity' => '1', 'unit_price' => '1000']);
        $this->assertNull(EstimateProject::of($project), 'rien à ajouter au projet');
        $this->assertStringNotContainsString('finops-estimate-project', self::tab($project));

        $ticket = $this->priced($this->ticket(), 'Demande liee deux fois', '100');
        $change = $this->priced($this->change(), 'Changement lie', '10');
        $this->link($project, $ticket);
        $this->task($project, $ticket);
        $this->task($project, $ticket);
        $this->link($project, $change);
        $this->link($project, $this->ticket());
        $viaTask = $this->priced($this->ticket(), 'Demande par tache', '1');
        $this->task($project, $viaTask);

        // Rien de tout cela ne compte : autre projet, ticket et tâche à la corbeille.
        $this->link($this->project(), $this->priced($this->ticket(), 'Autre projet', '5000'));
        $trashed = $this->priced($this->ticket(), 'Demande jetee', '5000');
        $this->link($project, $trashed);
        $trashed->delete(['id' => $trashed->getID()]);
        $task = $this->task($project, $this->priced($this->ticket(), 'Tache jetee', '5000'));
        $task->delete(['id' => $task->getID()]);

        $total = $this->total($project);
        $this->assertEqualsWithDelta(1111.0, $total['month']['total'], 0.001);
        $this->assertEqualsWithDelta(13332.0, $total['year']['total'], 0.001);
        $this->assertFalse($total['is_hidden']);
        $this->assertCount(4, $total['rows']);
        $html = self::tab($project);
        $this->assertStringContainsString(Display::number(1111), $html);
        foreach (['Demande liee deux fois', 'Changement lie', 'Demande par tache', 'Ligne du projet'] as $name) {
            $this->assertStringContainsString($name, $html);
        }
        foreach (['Autre projet', 'Demande jetee', 'Tache jetee'] as $name) {
            $this->assertStringNotContainsString($name, $html);
        }
        $this->assertNotSame('', (new Estimate())->getTabNameForItem($project));
    }

    public function testAnUnreadableTicketOnlyMakesTheTotalPartial(): void
    {
        $project = $this->project();
        self::line($project, ['quantity' => '1', 'unit_price' => '10']);
        $this->link($project, $this->priced($this->ticket(), 'Demande confidentielle', '7777'));
        $this->link($project, $this->priced($this->change(), 'Changement lisible', '5'));

        $this->profile(['project' => Project::READALL, 'ticket' => 0, 'ticketvalidation' => 0,
            'change' => Change::READALL]);
        $total = $this->total($project);
        $this->assertTrue($total['is_hidden']);
        $this->assertEqualsWithDelta(15.0, $total['month']['total'], 0.001);
        $html = self::tab($project);
        $this->assertStringContainsString('ti-eye-off', $html);
        foreach (['confidentielle', '7 777', '7777', '7 792'] as $secret) {
            $this->assertStringNotContainsString($secret, $html);
        }
    }

    public function testAnUnreadableTicketSaysNothingOfItsOwnEstimate(): void
    {
        $with = $this->project();
        $this->link($with, $this->priced($this->ticket($this->other), 'Demande voisine', '7777'));
        $without = $this->project();
        $this->link($without, $this->ticket($this->other));

        Session::changeActiveEntities($this->entity, false);
        $total = $this->total($with);
        $this->assertSame($total, $this->total($without), 'même réponse avec et sans estimation');
        $this->assertSame([true, []], [$total['is_hidden'], $total['rows']]);
        $html = self::tab($with);
        $this->assertStringContainsString('ti-eye-off', $html);
        $this->assertStringNotContainsString('Demande voisine', $html);
    }

    public function testSeeingOnlyOnesOwnProjects(): void
    {
        $foreign = $this->project(['users_id' => 0]);
        $managed = $this->project(['users_id' => (int) Session::getLoginUserID()]);
        $teamed = $this->project(['users_id' => 0]);
        $this->make(new ProjectTeam(), ['projects_id' => $teamed->getID(), 'itemtype' => 'User',
            'items_id' => (int) Session::getLoginUserID()]);
        foreach ([$foreign, $managed, $teamed] as $project) {
            self::line($project);
            $project->getFromDB($project->getID());
        }

        $this->profile(['project' => Project::READMY | UPDATE]);
        $this->denied($foreign, READ);
        $this->denied($foreign, UPDATE);
        $this->assertSame('', self::tab($foreign));
        foreach ([$managed, $teamed] as $project) {
            $this->assertSame($project->getID(), Estimate::item('Project', $project->getID(), UPDATE)->getID());
            $this->assertStringContainsString('name="save_line"', self::tab($project));
        }

        $this->profile(['project' => Project::READALL]);
        $this->assertNotSame('', self::tab($foreign));
        $this->denied($foreign, UPDATE);
        $this->profile(['project' => 0]);
        $this->denied($managed, READ);
        $this->assertSame('', self::tab($managed));
    }

    public function testEntitiesFollowTheProject(): void
    {
        $theirs = $this->project(['entities_id' => $this->other]);
        $shared = $this->project(['entities_id' => 0, 'is_recursive' => 1]);
        $root = $this->project(['entities_id' => 0]);
        foreach ([$theirs, $shared, $root] as $project) {
            self::line($project);
        }

        Session::changeActiveEntities($this->entity, false);
        $this->denied($theirs, READ);
        $this->denied($root, READ);
        $this->assertSame('', self::tab($theirs));
        $this->assertSame($shared->getID(), Estimate::item('Project', $shared->getID(), READ)->getID());
        $this->denied($shared, UPDATE);
        $this->assertStringNotContainsString('name="save_line"', self::tab($shared));
    }

    public function testATemplateHasNoEstimateAndATrashedProjectIsReadOnly(): void
    {
        $template = $this->project(['is_template' => 1, 'template_name' => 'Modele']);
        $this->assertSame('', (new Estimate())->getTabNameForItem($template));
        $this->assertSame('', self::tab($template));
        $this->denied($template, READ);

        $project = $this->project();
        self::line($project);
        $project->delete(['id' => $project->getID()]);
        $project->getFromDB($project->getID());
        $this->assertStringNotContainsString('name="save_line"', self::tab($project));
        $this->denied($project, UPDATE);
        $project->restore(['id' => $project->getID()]);
        $this->assertCount(1, self::lines($project), 'restauré avec son estimation');

        $project->delete(['id' => $project->getID()], true);
        $this->assertNull(EstimateStore::find($project));
    }

    public function testCurrenciesAreNeverMixed(): void
    {
        global $DB;

        $project = $this->project();
        self::line($project, ['quantity' => '1', 'unit_price' => '100']);
        $ticket = $this->ticket();
        self::line($ticket, ['quantity' => '1', 'unit_price' => '10', 'currency' => 'USD']);
        $this->link($project, $ticket);

        $total = $this->total($project);
        $this->assertSame('EUR', $total['currency']);
        $this->assertEqualsWithDelta(100.0, $total['month']['total'], 0.001);
        $missing = [['currency' => 'USD', 'amount' => 10.0]];
        $this->assertEquals($missing, $total['month']['uncounted']);
        $this->assertEquals($missing, $total['rows'][1]['month']['uncounted']);
        $this->assertStringContainsString('10.00 USD', self::tab($project));

        \Config::setConfigurationValues('plugin:finops', ['reference_currency' => 'EUR']);
        $DB->insert(ExchangeRateTables::RATES, ['usage_month' => date('Y-m'), 'currency' => 'USD',
            'reference_currency' => 'EUR', 'rate' => '0.9']);
        $total = $this->total($project);
        $this->assertEqualsWithDelta(109.0, $total['month']['total'], 0.001);
        $this->assertEqualsWithDelta(9.0, $total['rows'][1]['month']['total'], 0.001);
        $this->assertSame([], $total['month']['uncounted']);
    }

    public function testTheBudgetAndTheActualCostAreThoseOfTheProject(): void
    {
        global $DB;

        $project = $this->project();
        self::line($project, ['quantity' => '1', 'unit_price' => '10']);
        $this->link($project, $this->priced($this->ticket(), 'Demande', '500'));
        $budget = new Budget();
        $this->make($budget, ['name' => 'Enveloppe', 'value' => 1000, 'entities_id' => $this->entity,
            'begin_date' => date('Y-01-01'), 'end_date' => date('Y-12-31')]);
        EstimateStore::setBudget($project, 'core_' . $budget->getID());
        $this->assertStringContainsString('880.00 EUR', self::tab($project), '12 mois à 10, sans le ticket');

        $computer = new Computer();
        $this->make($computer, ['name' => 'srv-projet', 'entities_id' => $this->entity]);
        $csv = "date,provider,account,service,resource,cost,currency\n2026-02-10," . self::PROVIDER
            . ",a,VM,vm-1,130,EUR\n";
        (new CostImporter())->import((new CsvCostParser('EUR', 1048576))->parseString($csv), $this->entity, 'p.csv');
        $row = $DB->request(['FROM' => CostTables::RESOURCES, 'WHERE' => [
            'provider' => self::PROVIDER, 'entities_id' => $this->entity,
        ]])->current();
        $this->assertTrue(Resource::link((int) $row['id'], 'Computer', $computer->getID()));
        $this->assertStringNotContainsString('srv-projet', self::tab($project));
        $this->make(new Item_Project(), ['projects_id' => $project->getID(), 'itemtype' => 'Computer',
            'items_id' => $computer->getID()]);
        $actual = EstimateActual::of($project, 'EUR', '2026-03-15');
        $this->assertNotNull($actual);
        $this->assertEqualsWithDelta(130.0, $actual['total'], 0.001);
        $this->assertSame(['srv-projet'], array_column($actual['items'], 'name'));
    }
}
