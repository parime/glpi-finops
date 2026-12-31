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

use DbUtils;
use Dropdown;
use GlpiPlugin\Finops\Carbon\FactorSets;
use GlpiPlugin\Finops\Install\AccountingExportTables;
use GlpiPlugin\Finops\Install\CostTables;

/**
 * Mois clos (issue #22) : après un export comptable qui clôt le mois, les coûts de ce mois sont
 * figés dans chaque entité exportée. L'import n'y ajoute plus de ligne (Import\CostImporter) et un
 * import qui en contient ne se supprime plus (CostImport::canPurgeItem) tant que le mois n'est pas
 * rouvert (droit PURGE). Les lignes de coût ne sont jamais modifiées par ailleurs.
 */
final class ClosedMonth
{
    /**
     * Mois clos d'une entité.
     *
     * @return array<string, true> Mois (AAAA-MM) => true.
     */
    public static function months(int $entity): array
    {
        global $DB;

        $months = [];
        $iterator = $DB->request([
            'SELECT' => ['usage_month'],
            'FROM'   => AccountingExportTables::CLOSED_MONTHS,
            'WHERE'  => ['entities_id' => $entity],
        ]);
        foreach ($iterator as $row) {
            $months[(string) $row['usage_month']] = true;
        }

        return $months;
    }

    public static function isClosed(int $entity, string $month): bool
    {
        return isset(self::months($entity)[$month]);
    }

    /**
     * Un import contient-il des lignes d'un mois clos de son entité ?
     */
    public static function importIsFrozen(int $importId, int $entity): bool
    {
        $months = array_keys(self::months($entity));
        if ($months === []) {
            return false;
        }

        return countElementsInTable(CostTables::LINES, [
            'plugin_finops_costimports_id' => $importId,
            'usage_month'                  => $months,
        ]) > 0;
    }

    /**
     * Clôt un mois dans les entités données (celles déjà closes le restent, avec leur export).
     *
     * @param list<int> $entities
     * @return int Nombre d'entités nouvellement closes.
     */
    public static function close(array $entities, string $month, int $exportId, int $userId, string $now): int
    {
        global $DB;

        $open = array_values(array_filter(
            array_unique($entities),
            static fn (int $entity): bool => !self::isClosed($entity, $month)
        ));
        // Étiquettes virtuelles (issue #168) : règles du moment gardées avec le mois, avant de le clore.
        VirtualTagResolver::freeze($open, $month, $now);
        // Contrats et licences de GLPI (issue #15) : totaux du moment, eux aussi gardés avec le mois.
        NativeCostMonths::freeze($open, $month, $now);
        // Empreinte carbone (issue #21) : jeu de facteurs du moment.
        FactorSets::freeze($open, $month, $now);
        $closed = 0;
        foreach ($open as $entity) {
            $DB->insert(AccountingExportTables::CLOSED_MONTHS, [
                'entities_id'                        => $entity,
                'usage_month'                        => $month,
                'plugin_finops_accountingexports_id' => $exportId,
                'users_id'                           => $userId,
                'date_creation'                      => $now,
            ]);
            $closed++;
        }

        return $closed;
    }

    /**
     * Rouvre un mois dans les entités données.
     *
     * @param list<int> $entities
     * @return int Nombre d'entités rouvertes.
     */
    public static function reopen(array $entities, string $month): int
    {
        global $DB;

        if ($entities === []) {
            return 0;
        }
        $where = ['entities_id' => array_values(array_unique($entities)), 'usage_month' => $month];
        $count = countElementsInTable(AccountingExportTables::CLOSED_MONTHS, $where);
        $DB->delete(AccountingExportTables::CLOSED_MONTHS, $where);
        VirtualTagResolver::release($where['entities_id'], $month);
        NativeCostMonths::release($where['entities_id'], $month);
        FactorSets::release($where['entities_id'], $month);

        return $count;
    }

    /**
     * Mois clos des entités de la session, du plus récent au plus ancien, avec les entités closes,
     * l'auteur et la date de la clôture la plus récente.
     *
     * @return list<array{month: string, entities: list<string>, user: string, date: string}>
     */
    public static function listing(int $limit = 24): array
    {
        global $DB;

        $table = AccountingExportTables::CLOSED_MONTHS;
        $iterator = $DB->request([
            'FROM'  => $table,
            'WHERE' => (new DbUtils())->getEntitiesRestrictCriteria($table, '', '', false),
            'ORDER' => ['usage_month DESC', 'date_creation DESC'],
        ]);
        $months = [];
        foreach ($iterator as $row) {
            $month = (string) $row['usage_month'];
            if (!isset($months[$month])) {
                if (count($months) >= $limit) {
                    break;
                }
                $months[$month] = [
                    'month'    => $month,
                    'entities' => [],
                    'user'     => getUserName((int) $row['users_id']),
                    'date'     => (string) $row['date_creation'],
                ];
            }
            $months[$month]['entities'][] = Dropdown::getDropdownName('glpi_entities', (int) $row['entities_id']);
        }
        foreach ($months as &$entry) {
            sort($entry['entities'], SORT_NATURAL | SORT_FLAG_CASE);
        }
        unset($entry);

        return array_values($months);
    }
}
