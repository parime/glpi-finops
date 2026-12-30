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

use GlpiPlugin\Finops\Import\CsvCostParser;
use GlpiPlugin\Finops\Install\SupportTables;
use Session;
use Ticket;

/**
 * Frais forfaitaires d'un client (issue #156) : déplacement, mise en route ou autre, à une date, ajoutés au
 * relevé du temps passé du mois et à son export comptable. Clore le mois rattache chaque frais au relevé,
 * avec le titre du ticket et le centre de coût du moment : il n'est donc facturé qu'une fois, et ne se
 * supprime plus tant que le mois n'est pas rouvert.
 *
 * Droits du plugin (UPDATE pour écrire) vérifiés par front/supporttime.form.php ; entité et ticket ici.
 *
 * @phpstan-type Fee array{id: int, entities_id: int, entity: string, date: string, type: string,
 *     name: string, tickets_id: int, ticket: string, readable: bool, amount: float, currency: string,
 *     cost_center: string, frozen: bool}
 */
final class SupportFees
{
    public const TYPES = ['travel', 'setup', 'other'];

    /**
     * @return array<string, string>
     */
    public static function types(): array
    {
        return [
            'travel' => __('Travel', 'finops'),
            'setup'  => __('Setup fee', 'finops'),
            'other'  => __('Other flat fee', 'finops'),
        ];
    }

    /**
     * Enregistre un frais.
     *
     * @param array<string, mixed> $input fee_entity, fee_date, fee_type, fee_name, fee_ticket, fee_amount,
     *     fee_currency.
     * @return string Raison du refus, vide si le frais est enregistré.
     */
    public static function add(array $input): string
    {
        global $DB;

        $text = static fn (string $key): string => is_scalar($input[$key] ?? null) ? trim((string) $input[$key]) : '';
        $entity = (int) $text('fee_entity');
        $date = TimeCreditMath::date($text('fee_date'));
        $amount = SupportMath::rate($text('fee_amount'));
        $currency = RecommendationMath::currency($text('fee_currency'));
        $ticketId = max(0, (int) $text('fee_ticket'));
        if ($text('fee_entity') === '' || !Session::haveAccessToEntity($entity)) {
            return __('Choose a customer you can see.', 'finops');
        }
        if ($date === null || $amount === null || round($amount, 2) <= 0 || $currency === '') {
            return __('Give the date of the fee, an amount above zero and a three-letter currency.', 'finops');
        }
        if ($ticketId > 0 && !self::isUsable($ticketId, $entity)) {
            return __('The ticket must be one you can read, in the entity of the customer.', 'finops');
        }
        if (self::isClosed($entity, substr($date, 0, 7))) {
            return __('This month is closed for this customer: reopen it to change its fees.', 'finops');
        }
        $type = $text('fee_type');
        $DB->insert(SupportTables::FEES, [
            'entities_id'   => $entity,
            'fee_date'      => $date,
            'type'          => in_array($type, self::TYPES, true) ? $type : 'other',
            'name'          => mb_substr(CsvCostParser::clean($text('fee_name')), 0, 255),
            'tickets_id'    => $ticketId,
            'amount'        => round($amount, 2),
            'currency'      => $currency,
            'users_id'      => (int) Session::getLoginUserID(),
            'date_creation' => $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s'),
        ]);

        return '';
    }

    /** Supprime un frais d'un mois ouvert, dans une entité de la session. */
    public static function delete(int $id): bool
    {
        global $DB;

        $fee = $DB->request(['FROM' => SupportTables::FEES, 'WHERE' => ['id' => $id]])->current();
        if (
            $fee === null
            || (int) $fee['plugin_finops_supportstatements_id'] > 0
            || !Session::haveAccessToEntity((int) $fee['entities_id'])
        ) {
            return false;
        }

        return (bool) $DB->delete(SupportTables::FEES, ['id' => $id, 'plugin_finops_supportstatements_id' => 0]);
    }

    private static function isUsable(int $ticketId, int $entity): bool
    {
        $ticket = new Ticket();

        return $ticket->can($ticketId, READ)
            && (int) $ticket->fields['entities_id'] === $entity
            && (int) $ticket->fields['is_deleted'] === 0;
    }

    private static function isClosed(int $entity, string $month): bool
    {
        return countElementsInTable(SupportTables::STATEMENTS, ['entities_id' => $entity, 'month' => $month]) > 0;
    }

    /**
     * Frais du mois : ceux des entités ouvertes, et ceux figés dans les relevés clos.
     *
     * @param list<int> $open Entités dont le mois est ouvert.
     * @param array<int, int> $closed Relevé clos, par entité.
     * @param array<int, string> $names Nom de chaque entité.
     * @param bool $full La session lit tous les tickets : elle voit aussi le titre d'un ticket supprimé.
     * @return list<Fee>
     */
    public static function rows(array $open, array $closed, string $month, array $names, bool $full): array
    {
        global $DB;

        $where = [];
        if ($open !== []) {
            $where[] = [
                'plugin_finops_supportstatements_id' => 0,
                'entities_id'                        => $open,
                ['fee_date' => ['>=', $month . '-01']],
                ['fee_date' => ['<=', SupportMath::lastDay($month)]],
            ];
        }
        if ($closed !== []) {
            $where[] = ['plugin_finops_supportstatements_id' => array_values($closed)];
        }
        if ($where === []) {
            return [];
        }
        $rows = iterator_to_array($DB->request([
            'FROM' => SupportTables::FEES, 'WHERE' => ['OR' => $where], 'ORDER' => ['fee_date', 'id'],
        ]), false);
        $tickets = array_values(array_unique(array_filter(array_map(
            static fn (array $row): int => (int) $row['tickets_id'],
            $rows
        ))));
        $readable = SupportAccess::readable(Ticket::class, $tickets);
        $titles = self::titles(array_keys($readable));
        $centers = SupportCost::ticketCostCenters($tickets);
        $fees = [];
        foreach ($rows as $row) {
            $ticketId = (int) $row['tickets_id'];
            $frozen = (int) $row['plugin_finops_supportstatements_id'] > 0;
            $shown = isset($readable[$ticketId]);
            $title = $frozen ? (string) $row['ticket'] : ($titles[$ticketId] ?? '');
            $fees[] = [
                'id'          => (int) $row['id'],
                'entities_id' => (int) $row['entities_id'],
                'entity'      => $names[(int) $row['entities_id']] ?? '',
                'date'        => (string) $row['fee_date'],
                'type'        => (string) $row['type'],
                'name'        => (string) $row['name'],
                'tickets_id'  => $ticketId,
                'ticket'      => $shown || $full ? $title : '',
                'readable'    => $shown,
                'amount'      => (float) $row['amount'],
                'currency'    => (string) $row['currency'],
                'cost_center' => $frozen ? (string) $row['cost_center'] : ($centers[$ticketId] ?? ''),
                'frozen'      => $frozen,
            ];
        }

        return $fees;
    }

    /**
     * @param list<int> $tickets
     * @return array<int, string>
     */
    private static function titles(array $tickets): array
    {
        global $DB;

        $titles = [];
        if ($tickets !== []) {
            $rows = $DB->request([
                'SELECT' => ['id', 'name'], 'FROM' => Ticket::getTable(), 'WHERE' => ['id' => $tickets],
            ]);
            foreach ($rows as $row) {
                $titles[(int) $row['id']] = (string) $row['name'];
            }
        }

        return $titles;
    }

    /**
     * Fige les frais du mois dans les relevés que l'on vient de clore.
     *
     * @param list<Fee> $fees
     * @param array<int, int> $statements Relevé clos, par entité.
     */
    public static function freeze(array $fees, array $statements): void
    {
        global $DB;

        foreach ($fees as $fee) {
            if (!$fee['frozen'] && isset($statements[$fee['entities_id']])) {
                $DB->update(SupportTables::FEES, [
                    'plugin_finops_supportstatements_id' => $statements[$fee['entities_id']],
                    'ticket'                             => mb_substr($fee['ticket'], 0, 255),
                    'cost_center'                        => mb_substr($fee['cost_center'], 0, 255),
                ], ['id' => $fee['id']]);
            }
        }
    }

    /**
     * Rend les frais de relevés rouverts de nouveau modifiables.
     *
     * @param list<int> $statements
     */
    public static function release(array $statements): void
    {
        global $DB;

        $DB->update(SupportTables::FEES, [
            'plugin_finops_supportstatements_id' => 0, 'ticket' => '', 'cost_center' => '',
        ], ['plugin_finops_supportstatements_id' => $statements]);
    }

    /**
     * Total par devise.
     *
     * @param list<Fee> $fees
     * @return array<string, float>
     */
    public static function totals(array $fees): array
    {
        $totals = [];
        foreach ($fees as $fee) {
            $totals[$fee['currency']] = round(($totals[$fee['currency']] ?? 0.0) + $fee['amount'], 2);
        }
        ksort($totals);

        return $totals;
    }

    /**
     * Libellé d'un frais : son type, puis son intitulé s'il en a un.
     *
     * @param Fee $fee
     */
    public static function label(array $fee): string
    {
        $type = self::types()[$fee['type']] ?? $fee['type'];

        return $fee['name'] === '' ? $type : sprintf(__('%1$s: %2$s'), $type, $fee['name']);
    }
}
