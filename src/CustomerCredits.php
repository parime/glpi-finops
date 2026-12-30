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

namespace GlpiPlugin\Finops;

use CommonGLPI;
use Dropdown;
use GlpiPlugin\Finops\Install\TimeCreditTables;
use Session;
use Ticket;
use TicketTask;

/**
 * Vue client des forfaits de temps (issue #156), en lecture seule, dans l'interface simplifiée :
 * forfaits actifs des contrats de l'entité active, avec leur solde, leurs mois clos et les tâches que
 * la personne peut lire dans GLPI. Droit à part, donné à aucun profil à l'installation.
 *
 * Seule l'entité active compte, ni ses parentes ni ses sous-entités. Les tableaux renvoyés ne
 * contiennent que ce que le client peut voir : ni tarif, ni montant, ni commentaire, ni responsable, ni
 * technicien, ni motif d'une tâche non décomptée. Le temps des tâches illisibles est donné en un total,
 * sans quoi le détail ne correspondrait pas au solde.
 */
class CustomerCredits extends CommonGLPI
{
    public const RIGHTNAME = 'plugin_finops_customer';

    /** Page de la vue client. */
    public const PAGE = 'customercredit';

    public static function getTypeName($nb = 0)
    {
        return TimeCredit::getTypeName($nb);
    }

    public static function canView(): bool
    {
        return (bool) Session::haveRight(self::RIGHTNAME, READ);
    }

    /**
     * Lignes des forfaits de l'entité active, le plus récent d'abord.
     *
     * @return array<int, array<string, mixed>> Par identifiant.
     */
    private static function rows(): array
    {
        global $DB;

        $rows = [];
        $entity = (int) Session::getActiveEntity();
        if (!self::canView() || !Session::haveAccessToEntity($entity)) {
            return [];
        }
        $iterator = $DB->request([
            'FROM'  => TimeCreditTables::CREDITS,
            'WHERE' => ['entities_id' => $entity, 'is_active' => 1],
            'ORDER' => ['begin_date DESC', 'id DESC'],
        ]);
        foreach ($iterator as $row) {
            $rows[(int) $row['id']] = $row;
        }

        return $rows;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function listing(?string $today = null): array
    {
        $shown = [];
        foreach (self::rows() as $id => $row) {
            $value = TimeCreditMonitor::evaluate($row, $today);
            $shown[] = [
                'id'           => $id,
                'name'         => (string) $row['name'],
                'begin_date'   => (string) $row['begin_date'],
                'end_date'     => (string) $row['end_date'],
                'unit_suffix'  => TimeCredit::unitSuffixes()[(string) $row['unit']] ?? '',
                'is_active'    => true,
                'carried'      => $value['carried'],
                'available'    => $value['available'],
                'consumed'     => $value['consumed'],
                'remaining'    => $value['remaining'],
                'ratio'        => $value['ratio'],
                'status'       => $value['status'],
                'period_state' => $value['period_state'],
            ];
        }

        return $shown;
    }

    /**
     * Détail d'un forfait pour un mois : tâches lisibles, temps des autres, mois clos. null si le
     * forfait n'est pas à l'entité active.
     *
     * @return array{month: string, months: list<string>, tasks: list<array<string, mixed>>, other: float,
     *     closed: list<array<string, mixed>>}|null
     */
    public static function detail(int $creditId, string $month = '', ?string $today = null): ?array
    {
        $row = self::rows()[$creditId] ?? null;
        if ($row === null) {
            return null;
        }
        $months = SupportMath::months(
            substr((string) $row['begin_date'], 0, 7),
            substr((string) $row['end_date'], 0, 7)
        );
        if (!in_array($month, $months, true)) {
            // Mois en cours, ramené dans la période du forfait.
            $month = max($months[0], min(end($months), substr($today ?? date('Y-m-d'), 0, 7)));
        }
        $tasks = [];
        $other = 0;
        $tickets = [];
        foreach (TimeCreditMonitor::tasks($row, 0, SupportMath::lastDay($month)) as $task) {
            if (!str_starts_with($task['date'], $month)) {
                continue;
            }
            $ticketId = $task['tickets_id'];
            $tickets[$ticketId] ??= (new Ticket())->can($ticketId, READ);
            if (!$tickets[$ticketId] || !(new TicketTask())->can($task['id'], READ)) {
                $other += $task['counted'];
                continue;
            }
            $tasks[] = [
                'tickets_id' => $ticketId,
                'ticket'     => $task['ticket'],
                'ticket_url' => Ticket::getFormURLWithID($ticketId),
                'date'       => $task['date'],
                'category'   => $task['taskcategories_id'] > 0
                    ? (string) Dropdown::getDropdownName('glpi_taskcategories', $task['taskcategories_id'])
                    : '',
                'hours'      => SupportMath::hours($task['seconds']),
                'counted'    => SupportMath::hours($task['counted']),
                'excluded'   => $task['excluded'],
            ];
        }

        return [
            'month'  => $month,
            'months' => array_reverse($months),
            'tasks'  => $tasks,
            'other'  => SupportMath::hours($other),
            'closed' => SupportCredits::closedMonths($creditId, (int) $row['entities_id']),
        ];
    }
}
