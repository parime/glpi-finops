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

use Dropdown;
use GlpiPlugin\Finops\Install\TimeCreditTables;
use Session;
use TaskCategory;

/**
 * Tarifs d'un forfait de temps par catégorie de tâche (issue #156), chacun à partir d'une date : une
 * tâche est valorisée au tarif en vigueur le jour où elle est faite, un nouveau tarif ne change donc
 * pas les tâches précédentes. Une sous-catégorie sans tarif suit sa catégorie parente ; sans aucun
 * tarif, le taux horaire du forfait s'applique. Devise : celle du forfait. Les droits sont vérifiés par
 * l'appelant (front/timecredit.php).
 */
final class TimeCreditRates
{
    /**
     * Tarifs d'un forfait, par catégorie puis par date de début.
     *
     * @return array<int, array<string, float>>
     */
    public static function byCategory(int $creditId): array
    {
        global $DB;

        $rates = [];
        $rows = $DB->request([
            'FROM'  => TimeCreditTables::RATES,
            'WHERE' => ['plugin_finops_timecredits_id' => $creditId],
        ]);
        foreach ($rows as $row) {
            $rates[(int) $row['taskcategories_id']][(string) $row['begin_date']] = (float) $row['hourly_rate'];
        }

        return $rates;
    }

    /**
     * Tarifs pour l'écran, par catégorie, le plus récent d'abord ; « current » : en vigueur ce jour.
     *
     * @return list<array{id: int, category: string, begin_date: string, rate: float, current: bool}>
     */
    public static function listing(int $creditId, ?string $today = null): array
    {
        global $DB;

        $today ??= date('Y-m-d');
        $rows = [];
        $found = [];
        $iterator = $DB->request([
            'FROM'  => TimeCreditTables::RATES,
            'WHERE' => ['plugin_finops_timecredits_id' => $creditId],
            'ORDER' => ['begin_date DESC'],
        ]);
        foreach ($iterator as $row) {
            $category = (int) $row['taskcategories_id'];
            $begin = (string) $row['begin_date'];
            $current = $begin <= $today && !isset($found[$category]);
            if ($current) {
                $found[$category] = true;
            }
            $rows[] = [
                'id'         => (int) $row['id'],
                'category'   => $category > 0
                    ? (string) Dropdown::getDropdownName('glpi_taskcategories', $category)
                    : '',
                'begin_date' => $begin,
                'rate'       => (float) $row['hourly_rate'],
                'current'    => $current,
            ];
        }
        usort($rows, static fn (array $a, array $b): int => strnatcasecmp($a['category'], $b['category']));

        return $rows;
    }

    /**
     * Enregistre un tarif ; même catégorie et même date : il est remplacé. Refusé si le tarif ou la
     * date est illisible, ou si la catégorie n'existe pas ou n'est pas visible dans la session.
     */
    public static function save(int $creditId, int $categoryId, mixed $rate, mixed $begin): bool
    {
        global $DB;

        $rate = SupportMath::rate($rate);
        $begin = TimeCreditMath::date($begin);
        if ($creditId <= 0 || $rate === null || $begin === null || !self::isUsable($categoryId)) {
            return false;
        }

        return (bool) $DB->updateOrInsert(TimeCreditTables::RATES, [
            'hourly_rate' => $rate,
            'date_mod'    => $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s'),
        ], [
            'plugin_finops_timecredits_id' => $creditId,
            'taskcategories_id'            => $categoryId,
            'begin_date'                   => $begin,
        ]);
    }

    /** Supprime un tarif de ce forfait ; le tarif d'un autre forfait n'est pas touché. */
    public static function delete(int $creditId, int $rateId): void
    {
        global $DB;

        $DB->delete(TimeCreditTables::RATES, ['id' => $rateId, 'plugin_finops_timecredits_id' => $creditId]);
    }

    private static function isUsable(int $categoryId): bool
    {
        if ($categoryId === 0) {
            return true;
        }
        $category = new TaskCategory();

        return $categoryId > 0 && $category->getFromDB($categoryId) && Session::haveAccessToEntity(
            (int) $category->fields['entities_id'],
            (bool) $category->fields['is_recursive']
        );
    }

    /**
     * Valeur des tâches décomptées d'un forfait (TimeCreditMath::valuation()), null si le forfait n'a
     * aucun tarif : seuls les temps s'affichent.
     *
     * @param array<string, mixed> $credit Ligne de la table des forfaits.
     * @param list<array<string, mixed>> $tasks Tâches de TimeCreditMonitor::tasks(), dans l'ordre.
     * @return array{rates: list<array{rate: float, hours: float, amount: float}>, total: float,
     *     overrun: float, unrated: float}|null
     */
    public static function value(array $credit, array $tasks, float $availableHours): ?array
    {
        $rates = self::ofTasks($credit, $tasks);
        if ($rates === null) {
            return null;
        }
        $rated = [];
        foreach ($tasks as $index => $task) {
            $rated[] = ['seconds' => (int) $task['counted'], 'rate' => $rates[$index]];
        }

        return TimeCreditMath::valuation($rated, $availableHours);
    }

    /**
     * Tarif de chaque tâche, dans le même ordre ; null si le forfait n'a aucun tarif.
     *
     * @param array<string, mixed> $credit Ligne de la table des forfaits.
     * @param list<array<string, mixed>> $tasks Tâches de TimeCreditMonitor::tasks().
     * @return list<float|null>|null
     */
    public static function ofTasks(array $credit, array $tasks): ?array
    {
        $rates = self::byCategory((int) ($credit['id'] ?? 0));
        $default = (float) $credit['hourly_rate'] > 0 ? (float) $credit['hourly_rate'] : null;
        if ($rates === [] && $default === null) {
            return null;
        }
        $parents = $rates === [] ? [] : self::parents();

        return array_map(static fn (array $task): ?float => TimeCreditMath::rateAt(
            $rates,
            TimeCreditMath::lineage((int) $task['taskcategories_id'], $parents),
            substr((string) $task['date'], 0, 10),
            $default
        ), $tasks);
    }

    /**
     * @return array<int, int> Catégorie parente, par catégorie.
     */
    private static function parents(): array
    {
        global $DB;

        $parents = [];
        $rows = $DB->request(['SELECT' => ['id', 'taskcategories_id'], 'FROM' => TaskCategory::getTable()]);
        foreach ($rows as $row) {
            $parents[(int) $row['id']] = (int) $row['taskcategories_id'];
        }

        return $parents;
    }
}
