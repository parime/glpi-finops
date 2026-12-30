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
use CronTask;
use Entity;
use GlpiPlugin\Finops\Install\TimeCreditTables;
use GlpiPlugin\Finops\NotificationTargetTimeCredit;
use GlpiPlugin\Finops\TimeCredit;
use GlpiPlugin\Finops\TimeCreditMath;
use GlpiPlugin\Finops\TimeCreditMonitor;
use Notification;
use PHPUnit\Framework\TestCase;
use Session;
use Ticket;
use Ticket_Contract;
use TicketTask;

/**
 * Forfaits de temps (issue #138) sur un vrai contrat, de vrais tickets liés et leurs tâches : le
 * décompte lit la durée des tâches (rien n'est recopié), arrondit chaque tâche, ignore les tâches
 * hors période, d'un ticket non lié ou marquées « non décomptées », reporte le reliquat, enregistre
 * les alertes une seule fois et les efface quand le niveau n'est plus atteint. Données fictives,
 * supprimées à la fin. Aucun texte traduit comparé.
 */
final class TimeCreditTest extends TestCase
{
    private int $entity = 0;
    private int $contract = 0;
    /** @var list<int> */
    private array $tickets = [];
    /** @var list<int> */
    private array $credits = [];

    protected function setUp(): void
    {
        Session::changeActiveEntities(0, true);
        $suffix = bin2hex(random_bytes(3));
        $this->entity = (int) (new Entity())->add(['name' => 'FinOps forfait ' . $suffix, 'entities_id' => 0]);
        $this->assertGreaterThan(0, $this->entity);
        Session::changeActiveEntities(0, true);
        $this->contract = (int) (new Contract())->add([
            'name'        => 'Contrat support fictif ' . $suffix,
            'entities_id' => $this->entity,
        ]);
        $this->assertGreaterThan(0, $this->contract);
    }

    protected function tearDown(): void
    {
        global $DB;

        $DB->delete(TimeCreditTables::EXCLUSIONS, ['tickets_id' => $this->tickets ?: [0]]);
        foreach ($this->credits as $id) {
            (new TimeCredit())->delete(['id' => $id], true);
        }
        foreach ($this->tickets as $id) {
            (new Ticket())->delete(['id' => $id], true);
        }
        (new Contract())->delete(['id' => $this->contract], true);
        (new Entity())->delete(['id' => $this->entity], true);
    }

    /**
     * Ticket de l'entité de test, lié au contrat ou non.
     */
    private function ticket(bool $linked = true): int
    {
        $id = (int) (new Ticket())->add([
            'name'        => 'Demande fictive',
            'content'     => 'Intervention fictive',
            'entities_id' => $this->entity,
        ]);
        $this->assertGreaterThan(0, $id);
        $this->tickets[] = $id;
        if ($linked) {
            $this->assertGreaterThan(0, (int) (new Ticket_Contract())->add([
                'tickets_id'   => $id,
                'contracts_id' => $this->contract,
            ]));
        }

        return $id;
    }

    private function task(int $ticket, int $minutes, string $date): int
    {
        $id = (int) (new TicketTask())->add([
            'tickets_id' => $ticket,
            'content'    => 'Tâche fictive',
            'actiontime' => $minutes * 60,
            'date'       => $date,
        ]);
        $this->assertGreaterThan(0, $id);

        return $id;
    }

    /**
     * @param array<string, mixed> $input
     */
    private function credit(array $input = []): int
    {
        $id = (int) (new TimeCredit())->add($input + [
            'contracts_id' => $this->contract,
            'name'         => 'Forfait fictif',
            'begin_date'   => '2027-01-01',
            'end_date'     => '2027-06-30',
            'unit'         => TimeCreditMath::UNIT_HOUR,
            'quantity'     => '10',
            'rounding'     => 15,
            'notify'       => 0,
        ]);
        $this->assertGreaterThan(0, $id);
        $this->credits[] = $id;

        return $id;
    }

    /**
     * @return array<string, mixed>
     */
    private function row(int $id): array
    {
        $credit = new TimeCredit();
        $this->assertTrue($credit->getFromDB($id));

        return $credit->fields;
    }

    public function testCreditFollowsTheContractAndIsValidated(): void
    {
        $id = $this->credit(['name' => '']);
        $row = $this->row($id);
        $this->assertSame($this->entity, (int) $row['entities_id']);
        $this->assertStringStartsWith('Contrat support fictif', (string) $row['name']);
        $this->assertSame(80, (int) $row['warning_threshold']);
        $this->assertSame(100, (int) $row['critical_threshold']);

        $credit = new TimeCredit();
        $this->assertFalse($credit->add(['contracts_id' => 0, 'begin_date' => '2027-01-01',
            'end_date' => '2027-02-01', 'quantity' => 5]));
        $this->assertFalse($credit->add(['contracts_id' => $this->contract, 'begin_date' => '2027-03-01',
            'end_date' => '2027-02-01', 'quantity' => 5]));
        $this->assertFalse($credit->add(['contracts_id' => $this->contract, 'begin_date' => '2027-01-01',
            'end_date' => '2027-02-01', 'quantity' => 0]));
        // Messages de refus de la session, sans comparer leur texte.
        $_SESSION['MESSAGE_AFTER_REDIRECT'] = [];
    }

    public function testTasksAreReadRoundedAndFiltered(): void
    {
        $id = $this->credit();
        $linked = $this->ticket();
        $other = $this->ticket(false);
        $counted = $this->task($linked, 20, '2027-02-10 09:00:00');
        $this->task($linked, 60, '2027-03-01 14:00:00');
        // Hors période, et ticket non lié au contrat : ignorés.
        $this->task($linked, 120, '2026-12-31 18:00:00');
        $this->task($other, 300, '2027-02-10 10:00:00');

        $tasks = TimeCreditMonitor::tasks($this->row($id));
        $this->assertCount(2, $tasks);
        $this->assertSame(1200, $tasks[0]['seconds']);
        $this->assertSame(1800, $tasks[0]['counted']);
        $this->assertSame(1.5, TimeCreditMonitor::consumedHours($this->row($id)));

        // Durée changée dans GLPI : le décompte suit, rien n'est recopié.
        $task = new TicketTask();
        $this->assertTrue($task->update(['id' => $counted, 'tickets_id' => $linked, 'actiontime' => 2 * 3600]));
        $this->assertSame(3.0, TimeCreditMonitor::consumedHours($this->row($id)));

        // Tâche « non décomptée », puis remise dans le décompte.
        $this->assertTrue(TimeCreditMonitor::setExcluded($counted, true, 'Garantie'));
        $this->assertSame(1.0, TimeCreditMonitor::consumedHours($this->row($id)));
        $this->assertTrue(TimeCreditMonitor::tasks($this->row($id))[0]['excluded']);
        $this->assertTrue(TimeCreditMonitor::setExcluded($counted, false));
        $this->assertSame(3.0, TimeCreditMonitor::consumedHours($this->row($id)));

        // Vue du ticket : le forfait du contrat lié et le temps de ce ticket.
        $rows = TimeCredit::forTicket($linked, '2027-03-15');
        $this->assertCount(1, $rows);
        $this->assertSame(3.0, $rows[0]['ticket_consumed']);
        $this->assertSame(1, TimeCredit::countForTicket($linked));
        $this->assertSame(0, TimeCredit::countForTicket($other));
    }

    public function testDaysCarryOverAndStatus(): void
    {
        $previous = $this->credit([
            'begin_date' => '2026-07-01', 'end_date' => '2026-12-31', 'unit' => TimeCreditMath::UNIT_DAY,
            'quantity' => '1', 'hours_per_day' => '8', 'rounding' => 0,
        ]);
        $id = $this->credit([
            'unit' => TimeCreditMath::UNIT_DAY, 'quantity' => '0.5', 'hours_per_day' => '8', 'rounding' => 0,
            'carry_over' => 1,
        ]);
        $ticket = $this->ticket();
        // 6 heures sur la période précédente : 2 heures reportées.
        $this->task($ticket, 360, '2026-11-02 09:00:00');
        $this->task($ticket, 300, '2027-01-15 09:00:00');

        $evaluation = TimeCreditMonitor::evaluate($this->row($id), '2027-01-20');
        $this->assertSame(0.25, $evaluation['carried']);
        $this->assertSame(0.75, $evaluation['available']);
        $this->assertSame(0.63, $evaluation['consumed']);
        $this->assertSame(83, $evaluation['ratio']);
        $this->assertSame(TimeCreditMath::STATUS_WARNING, $evaluation['status']);
        $this->assertSame(TimeCreditMath::PERIOD_CURRENT, $evaluation['period_state']);
        $ended = TimeCreditMonitor::evaluate($this->row($previous), '2027-01-20');
        $this->assertSame(TimeCreditMath::PERIOD_ENDED, $ended['period_state']);

        // Sans report : 5 heures sur 4, dépassement valorisé au taux horaire.
        $this->assertTrue((new TimeCredit())->update(['id' => $id, 'carry_over' => 0, 'hourly_rate' => '90']));
        $evaluation = TimeCreditMonitor::evaluate($this->row($id), '2027-01-20');
        $this->assertSame(TimeCreditMath::STATUS_OVERRUN, $evaluation['status']);
        $this->assertSame(450.0, $evaluation['consumed_value']);
        $this->assertSame(90.0, $evaluation['overrun_value']);
        $this->assertContains($id, array_column(TimeCredit::listing('overrun', 0, '2027-01-20'), 'id'));
    }

    public function testAlertsAreRecordedOnceAndClearedWhenNoLongerReached(): void
    {
        global $DB;

        $id = $this->credit(['quantity' => '1', 'rounding' => 0]);
        $ticket = $this->ticket();
        $this->task($ticket, 50, '2027-02-01 09:00:00');
        $where = ['id' => $id];

        $this->assertSame(['checked' => 1, 'alerts' => 1], TimeCreditMonitor::check($where, null, false));
        $this->assertSame(['checked' => 1, 'alerts' => 0], TimeCreditMonitor::check($where, null, false));
        $this->task($ticket, 20, '2027-02-02 09:00:00');
        $this->assertSame(['checked' => 1, 'alerts' => 1], TimeCreditMonitor::check($where, null, false));
        $this->assertCount(2, TimeCreditMonitor::history($id));
        $this->assertSame(TimeCreditMath::STATUS_OVERRUN, (string) $this->row($id)['last_status']);

        // Quantité augmentée : niveaux effacés, une nouvelle alerte partira au prochain passage.
        $this->assertTrue((new TimeCredit())->update(['id' => $id, 'quantity' => '10']));
        TimeCreditMonitor::check($where, null, false);
        $this->assertSame([], TimeCreditMonitor::history($id));

        // Suppression du forfait : son historique part avec lui, les tâches restent.
        $this->assertTrue((new TimeCredit())->delete(['id' => $id], true));
        $this->assertSame(0, countElementsInTable(TimeCreditTables::ALERTS, ['plugin_finops_timecredits_id' => $id]));
        $this->assertGreaterThan(0, countElementsInTable(TicketTask::getTable(), ['tickets_id' => $ticket]));
        $DB->delete(TimeCreditTables::ALERTS, ['plugin_finops_timecredits_id' => $id]);
    }

    public function testNotificationIsSeededWithTheManagerTarget(): void
    {
        $this->assertSame(
            count(TimeCreditMonitor::EVENTS),
            countElementsInTable(Notification::getTable(), ['itemtype' => TimeCredit::class])
        );
        $target = new NotificationTargetTimeCredit(0, TimeCreditMonitor::EVENT_WARNING, new TimeCredit());
        $this->assertSame(TimeCreditMonitor::EVENTS, array_keys($target->getEvents()));
    }

    public function testLabelsRightsAndDefaults(): void
    {
        $this->assertNotSame('', TimeCredit::getTypeName(2));
        $this->assertStringStartsWith('ti ', TimeCredit::getIcon());
        $this->assertStringContainsString('/front/timecredit.php', TimeCredit::getFormURL());
        $this->assertSame(TimeCreditMath::UNITS, array_keys(TimeCredit::units()));
        $this->assertSame(TimeCreditMath::UNITS, array_keys(TimeCredit::unitSuffixes()));
        $this->assertSame(TimeCreditMath::ROUNDINGS, array_keys(TimeCredit::roundings()));
        $this->assertSame(TimeCreditMath::STATUSES, array_keys(TimeCredit::statuses()));
        $this->assertCount(3, TimeCredit::periodStates());
        $this->assertCount(2, TimeCredit::levels());
        $this->assertTrue(TimeCredit::canCreate());
        $this->assertTrue(TimeCredit::canUpdate());
        $this->assertTrue(TimeCredit::canPurge());
        $defaults = TimeCredit::defaults();
        $this->assertLessThan($defaults['end_date'], $defaults['begin_date']);
        $this->assertMatchesRegularExpression('/^[A-Z]{3}$/', $defaults['currency']);
        $this->assertArrayHasKey('description', TimeCredit::cronInfo(TimeCreditMonitor::CRON_NAME));
        $this->assertSame([], TimeCredit::cronInfo('other'));
    }

    public function testTabsOfTheContractAndOfTheTicket(): void
    {
        $id = $this->credit(['name' => 'Forfait onglet fictif', 'begin_date' => date('Y-01-01'),
            'end_date' => date('Y-12-31'), 'rounding' => 0]);
        $linked = $this->ticket();
        $other = $this->ticket(false);
        $this->task($linked, 30, date('Y-m-d 08:00:00'));
        $contract = new Contract();
        $this->assertTrue($contract->getFromDB($this->contract));
        $ticket = new Ticket();
        $this->assertTrue($ticket->getFromDB($linked));
        $unlinked = new Ticket();
        $this->assertTrue($unlinked->getFromDB($other));

        $tab = new TimeCredit();
        $this->assertNotSame('', $tab->getTabNameForItem($contract));
        $this->assertNotSame('', $tab->getTabNameForItem($ticket));
        $this->assertSame('', $tab->getTabNameForItem($unlinked));
        $this->assertSame('', $tab->getTabNameForItem(new Entity()));

        foreach ([$contract, $ticket] as $item) {
            ob_start();
            $shown = TimeCredit::displayTabContentForItem($item);
            $html = (string) ob_get_clean();
            $this->assertTrue($shown);
            $this->assertStringContainsString('Forfait onglet fictif', $html);
            $this->assertStringContainsString('_glpi_csrf_token', $html);
        }
        $entity = new Entity();
        $this->assertTrue($entity->getFromDB($this->entity));
        $this->assertFalse(TimeCredit::displayTabContentForItem($entity));
        $this->assertContains($id, array_column(TimeCredit::listing('', $this->contract), 'id'));
    }

    public function testAutomaticActionAndNotificationData(): void
    {
        $id = $this->credit(['quantity' => '1', 'rounding' => 0, 'begin_date' => date('Y-01-01'),
            'end_date' => date('Y-12-31'), 'users_id' => (int) Session::getLoginUserID()]);
        $ticket = $this->ticket();
        $this->task($ticket, 55, date('Y-m-d 08:00:00'));
        $this->assertContains($id, array_column(TimeCredit::listing('alert'), 'id'));

        $task = new CronTask();
        $this->assertTrue((bool) $task->getFromDBbyName(TimeCredit::class, TimeCreditMonitor::CRON_NAME));
        $this->assertSame(1, TimeCredit::cronTimecreditalerts($task));
        $this->assertCount(1, TimeCreditMonitor::history($id));

        $credit = new TimeCredit();
        $this->assertTrue($credit->getFromDB($id));
        $target = new NotificationTargetTimeCredit($this->entity, TimeCreditMonitor::EVENT_WARNING, $credit);
        $target->addAdditionalTargets();
        $this->assertArrayHasKey(
            Notification::USER_TYPE . '_' . NotificationTargetTimeCredit::TARGET_MANAGER,
            $target->notification_targets
        );
        $target->addDataForTemplate(TimeCreditMonitor::EVENT_WARNING);
        $this->assertSame((string) $credit->fields['name'], $target->data['##timecredit.name##']);
        $this->assertSame('91', $target->data['##timecredit.ratio##']);
        $this->assertStringContainsString('timecredit.php?id=' . $id, $target->data['##timecredit.url##']);
    }

    public function testCsvStatementNeutralizesFormulas(): void
    {
        $id = $this->credit(['rounding' => 0]);
        $ticket = $this->ticket();
        $task = $this->task($ticket, 90, '2027-02-01 09:00:00');
        TimeCreditMonitor::setExcluded($task, true, '=HYPERLINK("x")');
        $present = TimeCredit::present($this->row($id), '2027-02-02');
        $csv = TimeCredit::csv($present, TimeCredit::presentTasks(TimeCreditMonitor::tasks($this->row($id))));
        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertStringContainsString('1,50', $csv);
    }

    public function testTicketsOfTheStatementFollowTheTicketRight(): void
    {
        global $DB;

        $id = $this->credit(['rounding' => 0]);
        $mine = $this->ticket();
        $other = $this->ticket();
        $this->task($mine, 60, '2027-02-01 09:00:00');
        $this->task($other, 30, '2027-02-01 11:00:00');
        $DB->update(Ticket::getTable(), ['users_id_recipient' => 0, 'name' => 'Autre demande'], ['id' => $other]);
        $DB->update(
            Ticket::getTable(),
            ['users_id_recipient' => Session::getLoginUserID(), 'name' => 'Ma demande'],
            ['id' => $mine]
        );
        $credit = TimeCredit::present($this->row($id), '2027-02-02');
        $tasks = TimeCreditMonitor::tasks($this->row($id));

        $this->assertSame([], TimeCredit::presentTasks([]));
        $all = TimeCredit::presentTasks($tasks);
        $this->assertSame(['Ma demande', 'Autre demande'], array_column($all, 'ticket'));
        $this->assertSame(Ticket::getFormURLWithID($other), $all[1]['ticket_url']);

        $profile = $_SESSION['glpiactiveprofile'];
        $_SESSION['glpiactiveprofile'] = ['ticket' => Ticket::READMY, 'ticketvalidation' => 0] + $profile;
        try {
            $own = TimeCredit::presentTasks($tasks);
            $csv = TimeCredit::csv($credit, $own);
            $_SESSION['glpiactiveprofile']['ticket'] = 0;
            $none = TimeCredit::presentTasks($tasks);
        } finally {
            $_SESSION['glpiactiveprofile'] = $profile;
        }
        $this->assertSame(['Ma demande', '#' . $other], array_column($own, 'ticket'));
        $this->assertSame([Ticket::getFormURLWithID($mine), ''], array_column($own, 'ticket_url'));
        $this->assertStringContainsString('Ma demande', $csv);
        $this->assertStringNotContainsString('Autre demande', $csv);
        $this->assertSame(['', ''], array_column($none, 'ticket_url'));
        // Les durées restent celles de toutes les tâches du forfait.
        $this->assertSame(array_column($all, 'counted'), array_column($own, 'counted'));
    }

    public function testLinkedItemsFollowTheirReadRight(): void
    {
        $row = $this->row($this->credit(['users_id' => Session::getLoginUserID()]));
        $contract = new Contract();
        $this->assertTrue($contract->getFromDB($this->contract));
        $shown = TimeCredit::present($row, '2027-02-01');
        $this->assertSame(
            ['name' => $contract->fields['name'], 'url' => $contract->getLinkURL()],
            $shown['contract']
        );
        $this->assertNotSame('', $shown['manager']['url']);

        $profile = $_SESSION['glpiactiveprofile'];
        $_SESSION['glpiactiveprofile'] = ['contract' => 0, 'user' => 0] + $profile;
        try {
            $hidden = TimeCredit::present($row, '2027-02-01');
        } finally {
            $_SESSION['glpiactiveprofile'] = $profile;
        }
        $this->assertSame(['name' => '#' . $this->contract, 'url' => ''], $hidden['contract']);
        $this->assertSame('', $hidden['manager']['url']);
    }
}
