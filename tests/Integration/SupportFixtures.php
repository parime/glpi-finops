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

use CommonDBTM;
use Entity;
use GlpiPlugin\Finops\Config;
use GlpiPlugin\Finops\Install\AccountingExportTables;
use GlpiPlugin\Finops\Install\SupportTables;
use Session;
use Ticket;
use TicketCost;
use TicketTask;

/**
 * Données fictives des tests des coûts du support (issue #166), supprimées à la fin : deux clients
 * (entités), leurs tickets, leurs coûts et leurs tâches. Session du super-administrateur remise en
 * état après chaque test.
 */
trait SupportFixtures
{
    private int $clientA = 0;
    private int $clientB = 0;
    /** @var list<array{0: class-string<CommonDBTM>, 1: int}> */
    private array $created = [];
    /** @var array<string, mixed> */
    private array $session = [];

    private function openSupport(): void
    {
        Session::changeActiveEntities(0, true);
        Config::saveSupport([]);
        $suffix = bin2hex(random_bytes(3));
        $this->clientA = $this->make(Entity::class, ['name' => 'Client A ' . $suffix, 'entities_id' => 0]);
        $this->clientB = $this->make(Entity::class, ['name' => 'Client B ' . $suffix, 'entities_id' => 0]);
        Session::changeActiveEntities(0, true);
        $this->session = $_SESSION;
    }

    private function closeSupport(): void
    {
        global $DB;

        $_SESSION = $this->session;
        $entities = [$this->clientA, $this->clientB];
        $statements = array_column(iterator_to_array($DB->request([
            'FROM' => SupportTables::STATEMENTS, 'WHERE' => ['entities_id' => $entities],
        ]), false), 'id');
        if ($statements !== []) {
            $DB->delete(SupportTables::LINES, ['plugin_finops_supportstatements_id' => $statements]);
            $DB->delete(SupportTables::CREDITS, ['plugin_finops_supportstatements_id' => $statements]);
            $DB->delete(SupportTables::STATEMENTS, ['id' => $statements]);
        }
        $DB->delete(SupportTables::FEES, ['entities_id' => $entities]);
        $DB->delete(AccountingExportTables::EXPORTS, ['entities_id' => $entities]);
        foreach (array_reverse($this->created) as [$class, $id]) {
            (new $class())->delete(['id' => $id], true);
        }
        Config::saveSupport([]);
        $_SESSION['MESSAGE_AFTER_REDIRECT'] = [];
    }

    /**
     * @param class-string<CommonDBTM> $class
     * @param array<string, mixed> $input
     */
    private function make(string $class, array $input): int
    {
        $id = (int) (new $class())->add($input);
        $this->assertGreaterThan(0, $id, $class);
        $this->created[] = [$class, $id];

        return $id;
    }

    /**
     * Ticket sans acteur : ceux que GLPI ajoute seul sont retirés.
     *
     * @param array<string, mixed> $input
     */
    private function ticket(int $entity, array $input = []): int
    {
        global $DB;

        $id = $this->make(Ticket::class, $input + [
            'name' => 'Demande fictive', 'content' => 'Panne fictive', 'entities_id' => $entity,
        ]);
        $DB->delete('glpi_tickets_users', ['tickets_id' => $id]);
        $DB->delete('glpi_groups_tickets', ['tickets_id' => $id]);
        $DB->update('glpi_tickets', ['users_id_recipient' => 0], ['id' => $id]);

        return $id;
    }

    /**
     * @param array<string, mixed> $input
     */
    private function cost(int $ticket, array $input): int
    {
        return $this->make(TicketCost::class, $input + ['tickets_id' => $ticket, 'name' => 'Coût fictif']);
    }

    /**
     * Tâche écrite telle quelle (auteur et technicien choisis, sans effet sur les acteurs du ticket).
     *
     * @param array<string, mixed> $input
     */
    private function task(int $ticket, int $minutes, ?string $date, array $input = []): int
    {
        global $DB;

        $id = $this->make(TicketTask::class, [
            'tickets_id' => $ticket, 'content' => 'Intervention fictive', 'date' => $date ?? '2025-01-01 08:00:00',
        ]);
        $DB->update('glpi_tickettasks', $input + [
            'actiontime' => $minutes * 60, 'date' => $date, 'users_id' => 0, 'users_id_tech' => 0,
        ], ['id' => $id]);

        return $id;
    }

    private function actor(int $ticket, int $user, int $type): void
    {
        global $DB;

        $DB->insert('glpi_tickets_users', ['tickets_id' => $ticket, 'users_id' => $user, 'type' => $type]);
    }

    private function userId(string $login): int
    {
        global $DB;

        return (int) $DB->request(['FROM' => 'glpi_users', 'WHERE' => ['name' => $login]])->current()['id'];
    }
}
