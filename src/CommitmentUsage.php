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

use GlpiPlugin\Finops\Install\CommitmentTables;

/**
 * Totaux d'un import par mois, service et engagement (issue #20), nourris par les seules lignes que
 * l'import crée : un fichier réimporté ne compte pas deux fois, un mois clos ne bouge pas.
 */
final class CommitmentUsage
{
    /** @var array<string, array<string, float|int|string|null>> */
    private array $totals = [];

    /**
     * @param array<string, string> $row Ligne de CsvCostParser, avec les clés de CommitmentColumns.
     */
    public function add(array $row): void
    {
        $committed = isset($row['c_commitment']);
        if (!$committed && !isset($row['c_usage'])) {
            return;
        }
        $key = [
            'usage_month'   => $row['usage_month'],
            'provider'      => $row['provider'],
            'service'       => $row['service'],
            'currency'      => $row['currency'],
            'is_commitment' => (int) $committed,
            'commitment'    => $row['c_id'] ?? '',
        ];
        $total = $this->totals[implode("\x1F", $key)] ?? $key + [
            'name' => '', 'type' => '', 'begin_date' => null, 'end_date' => null, 'used' => 0.0, 'unused' => 0.0,
            'cost_gaps' => 0, 'list_cost' => 0.0, 'list_covered' => 0.0, 'list_lines' => 0, 'list_gaps' => 0,
        ];
        if ($committed) {
            $total['name'] = $row['c_name'] !== '' ? $row['c_name'] : $total['name'];
            $total['type'] = $row['c_type'] !== '' ? $row['c_type'] : $total['type'];
            $total['begin_date'] = $row['c_begin'] !== '' ? $row['c_begin'] : $total['begin_date'];
            $total['end_date'] = max($total['end_date'], $row['c_end'] !== '' ? $row['c_end'] : null);
            $total['used'] += (float) ($row['c_used'] ?? 0);
            $total['unused'] += (float) ($row['c_unused'] ?? 0);
            $total['cost_gaps'] += isset($row['c_gap']) ? 1 : 0;
        }
        if (isset($row['c_usage'])) {
            $priced = $row['c_list'] !== '';
            $total['list_lines'] += $priced ? 1 : 0;
            $total['list_gaps'] += $priced ? 0 : 1;
            $total['list_cost'] += (float) $row['c_list'];
            $total['list_covered'] += $row['c_covered'] !== '' ? (float) $row['c_list'] : 0.0;
        }
        $this->totals[implode("\x1F", $key)] = $total;
    }

    public function save(int $import, int $entity, string $now): void
    {
        global $DB;

        foreach ($this->totals as $total) {
            $DB->insert(CommitmentTables::USAGES, $total + [
                'entities_id'                  => $entity,
                'plugin_finops_costimports_id' => $import,
                'date_creation'                => $now,
            ]);
        }
    }

    public static function deleteOfImport(int $import): void
    {
        global $DB;

        $DB->delete(CommitmentTables::USAGES, ['plugin_finops_costimports_id' => $import]);
    }
}
