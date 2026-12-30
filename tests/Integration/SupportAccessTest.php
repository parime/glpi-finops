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
use CommonITILObject;
use CommonITILTask;
use GlpiPlugin\Finops\SupportAccess;
use Group;
use PHPUnit\Framework\TestCase;
use Problem;
use Session;
use Ticket;
use TicketCost;
use TicketTask;
use TicketValidation;
use User;

/**
 * Droits des coûts du support (issue #166) : pour chaque combinaison de droits, les critères de
 * requête donnent exactement les coûts et les tâches que GLPI laisse lire un par un (can()).
 */
final class SupportAccessTest extends TestCase
{
    use SupportFixtures;

    protected function setUp(): void
    {
        $this->openSupport();
    }

    protected function tearDown(): void
    {
        $this->closeSupport();
    }

    /**
     * @param class-string<CommonITILObject> $itemtype
     * @param array<mixed>|null $where
     * @return list<int>
     */
    private function read(string $itemtype, string $kind, ?array $where): array
    {
        global $DB;

        if ($where === null) {
            return [];
        }
        $table = SupportAccess::table($itemtype, $kind);
        $where[] = [$itemtype::getTable() . '.entities_id' => [$this->clientA, $this->clientB]];
        $ids = array_map('intval', array_column(iterator_to_array($DB->request([
            'SELECT'     => $table . '.id',
            'FROM'       => $table,
            'INNER JOIN' => [$itemtype::getTable() => ['ON' => [
                $itemtype::getTable() => 'id', $table => $itemtype::getForeignKeyField(),
            ]]],
            'WHERE'      => $where,
        ]), false), 'id'));
        sort($ids);

        return $ids;
    }

    public function testTicketsCostsAndTasksFollowTheRightsOfGlpi(): void
    {
        global $DB;

        $me = (int) Session::getLoginUserID();
        $other = $this->userId('tech');
        $group = $this->make(Group::class, ['name' => 'Groupe fictif support', 'entities_id' => 0]);
        $assigned = ['status' => CommonITILObject::ASSIGNED];
        $tickets = [];
        foreach (
            ['none', 'new', 'recipient', 'mine', 'watched', 'assigned', 'groupmine', 'groupassigned', 'valid',
            'deleted', 'elsewhere'] as $case
        ) {
            $tickets[$case] = $this->ticket($case === 'elsewhere' ? $this->clientB : $this->clientA);
            $DB->update(
                'glpi_tickets',
                $case === 'new' ? ['status' => CommonITILObject::INCOMING] : $assigned,
                ['id' => $tickets[$case]]
            );
        }
        $DB->update('glpi_tickets', ['users_id_recipient' => $me], ['id' => $tickets['recipient']]);
        $DB->update('glpi_tickets', ['is_deleted' => 1], ['id' => $tickets['deleted']]);
        $this->actor($tickets['mine'], $me, CommonITILActor::REQUESTER);
        $this->actor($tickets['watched'], $me, CommonITILActor::OBSERVER);
        $this->actor($tickets['assigned'], $me, CommonITILActor::ASSIGN);
        $this->actor($tickets['none'], $other, CommonITILActor::ASSIGN);
        foreach (['groupmine' => CommonITILActor::REQUESTER, 'groupassigned' => CommonITILActor::ASSIGN] as $c => $t) {
            $DB->insert('glpi_groups_tickets', ['tickets_id' => $tickets[$c], 'groups_id' => $group, 'type' => $t]);
        }
        $DB->insert('glpi_ticketvalidations', [
            'tickets_id' => $tickets['valid'], 'itemtype_target' => User::class, 'items_id_target' => $me,
            'users_id_validate' => $me,
        ]);
        $costs = [];
        $tasks = [];
        foreach ($tickets as $ticket) {
            $costs[] = $this->cost($ticket, ['begin_date' => '2027-01-10', 'cost_fixed' => 10]);
            $day = '2027-01-10 09:00:00';
            $tasks[] = $this->task($ticket, 10, $day, ['users_id' => $other]);
            foreach (
                [['users_id' => $other], ['users_id' => $me], ['users_id_tech' => $me],
                ['groups_id_tech' => $group]] as $private
            ) {
                $tasks[] = $this->task($ticket, 10, $day, ['is_private' => 1] + $private);
            }
        }
        $live = static fn (Ticket $ticket): bool => (int) $ticket->fields['is_deleted'] === 0;

        $_SESSION['glpigroups'] = [$group];
        $_SESSION['glpishowallentities'] = 0;
        $_SESSION['glpiactiveentities'] = [$this->clientA => $this->clientA];
        $checked = 0;
        $seen = [];
        foreach (
            [
            0, Ticket::READALL, Ticket::READMY, Ticket::READGROUP, Ticket::READASSIGN, Ticket::READNEWTICKET,
            Ticket::READMY | Ticket::READGROUP | Ticket::READASSIGN,
            ] as $ticketRight
        ) {
            foreach ([0, CommonITILTask::SEEPUBLIC, CommonITILTask::SEEPRIVATE] as $taskRight) {
                foreach ([0, TicketValidation::VALIDATEREQUEST] as $validationRight) {
                    $_SESSION['glpiactiveprofile'] = array_merge($_SESSION['glpiactiveprofile'], [
                        'ticket' => $ticketRight, 'task' => $taskRight, 'ticketvalidation' => $validationRight,
                        'ticketcost' => $taskRight === 0 ? 0 : READ,
                    ]);
                    $label = "ticket=$ticketRight task=$taskRight validation=$validationRight";
                    $expected = array_values(array_filter($tasks, static function (int $id) use ($live): bool {
                        $task = new TicketTask();
                        $ticket = new Ticket();

                        // can() montre toujours à l'auteur sa tâche privée, même sans droit sur les tâches
                        // ni sur le ticket : le relevé demande en plus ces deux droits.
                        return TicketTask::canView() && $task->can($id, READ)
                            && $ticket->can((int) $task->fields['tickets_id'], READ) && $live($ticket);
                    }));
                    $this->assertSame(
                        $expected,
                        $this->read(Ticket::class, 'task', SupportAccess::tasks(Ticket::class)),
                        $label
                    );
                    $expectedCosts = array_values(array_filter($costs, static function (int $id) use ($live): bool {
                        $cost = new TicketCost();
                        $ticket = new Ticket();

                        return $cost->can($id, READ) && $ticket->getFromDB((int) $cost->fields['tickets_id'])
                            && $live($ticket);
                    }));
                    $this->assertSame(
                        $expectedCosts,
                        $this->read(Ticket::class, 'cost', SupportAccess::costs(Ticket::class)),
                        $label
                    );
                    $seen[count($expected)] = true;
                    $checked++;
                }
            }
        }
        // Validation écrite sans étape : retirée ici, GLPI échouerait à la supprimer avec le ticket.
        $DB->delete('glpi_ticketvalidations', ['tickets_id' => $tickets['valid']]);
        $this->assertSame(42, $checked);
        // Le jeu de données distingue bien les cas.
        $this->assertGreaterThan(8, count($seen));
    }

    public function testProblemsAndChangesFollowTheRightsOfGlpi(): void
    {
        global $DB;

        $me = (int) Session::getLoginUserID();
        $group = $this->make(Group::class, ['name' => 'Groupe fictif problème', 'entities_id' => 0]);
        foreach ([Problem::class, Change::class] as $itemtype) {
            $_SESSION = $this->session;
            $key = $itemtype::getForeignKeyField();
            $costClass = SupportAccess::TYPES[$itemtype]['cost'];
            $taskClass = SupportAccess::TYPES[$itemtype]['task'];
            $costs = [];
            $tasks = [];
            foreach (['none', 'mine', 'group'] as $case) {
                $id = $this->make($itemtype, [
                    'name' => 'Élément fictif', 'content' => 'Description fictive', 'entities_id' => $this->clientA,
                ]);
                $DB->delete(SupportAccess::table($itemtype, 'user'), [$key => $id]);
                $DB->delete(SupportAccess::table($itemtype, 'group'), [$key => $id]);
                if ($case === 'mine') {
                    $DB->insert(SupportAccess::table($itemtype, 'user'), [
                        $key => $id, 'users_id' => $me, 'type' => CommonITILActor::ASSIGN,
                    ]);
                } elseif ($case === 'group') {
                    $DB->insert(SupportAccess::table($itemtype, 'group'), [
                        $key => $id, 'groups_id' => $group, 'type' => CommonITILActor::OBSERVER,
                    ]);
                }
                $costs[] = $this->make($costClass, [$key => $id, 'name' => 'Coût fictif', 'cost_fixed' => 5]);
                $tasks[] = $this->make($taskClass, [$key => $id, 'content' => 'Tâche fictive']);
                $private = $this->make($taskClass, [$key => $id, 'content' => 'Tâche fictive', 'is_private' => 1]);
                $DB->update($taskClass::getTable(), ['users_id' => 0], ['id' => $private]);
                $tasks[] = $private;
            }
            $_SESSION['glpigroups'] = [$group];
            foreach ([0 => 0, $itemtype::READMY => 2, $itemtype::READALL => 3] as $right => $count) {
                foreach ([0, CommonITILTask::SEEPUBLIC, CommonITILTask::SEEPRIVATE] as $taskRight) {
                    $_SESSION['glpiactiveprofile'][$itemtype::$rightname] = $right;
                    $_SESSION['glpiactiveprofile']['task'] = $taskRight;
                    $expected = array_values(array_filter(
                        $tasks,
                        static fn (int $id): bool => (new $taskClass())->can($id, READ)
                    ));
                    $this->assertSame($expected, $this->read($itemtype, 'task', SupportAccess::tasks($itemtype)));
                    $expected = array_values(array_filter(
                        $costs,
                        static fn (int $id): bool => (new $costClass())->can($id, READ)
                    ));
                    $this->assertCount($count, $expected);
                    $this->assertSame($expected, $this->read($itemtype, 'cost', SupportAccess::costs($itemtype)));
                }
            }
        }
    }

    public function testLevelsAndScope(): void
    {
        $this->assertSame(SupportAccess::FULL, SupportAccess::level(Ticket::class, 'task'));
        $this->assertSame(SupportAccess::FULL, SupportAccess::level(Problem::class, 'cost'));
        $_SESSION['glpiactiveprofile']['task'] = CommonITILTask::SEEPUBLIC;
        $this->assertSame(SupportAccess::PARTIAL, SupportAccess::level(Ticket::class, 'task'));
        $this->assertSame(SupportAccess::FULL, SupportAccess::level(Ticket::class, 'cost'));
        $_SESSION['glpiactiveprofile']['ticketcost'] = 0;
        $this->assertSame(SupportAccess::NONE, SupportAccess::level(Ticket::class, 'cost'));
        // Interface simplifiée : rien, même avec les droits.
        $_SESSION['glpiactiveprofile']['interface'] = 'helpdesk';
        $this->assertNull(SupportAccess::items(Ticket::class));
        $_SESSION = $this->session;

        $all = SupportAccess::scope(0, true);
        $this->assertContains($this->clientA, $all ?? []);
        $this->assertSame([0], SupportAccess::scope(0, false));
        $_SESSION['glpishowallentities'] = 0;
        $_SESSION['glpiactiveentities'] = [$this->clientA => $this->clientA];
        $this->assertSame([$this->clientA], SupportAccess::scope($this->clientA, true));
        $this->assertNull(SupportAccess::scope($this->clientB, true));
    }
}
