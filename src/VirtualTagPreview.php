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
use GlpiPlugin\Finops\Install\CostTables;

/**
 * Effet d'une étiquette virtuelle (issue #168), enregistrée ou non, sur les coûts importés d'une
 * période : lignes et montant pris par chaque règle, par la valeur par défaut ou l'étiquette du
 * fournisseur, et reste non réparti. Limité aux entités de la session couvertes par l'étiquette.
 * Lecture seule : chaque ligne de coût est comptée une fois et une seule, le total est celui des coûts.
 */
final class VirtualTagPreview
{
    /** Coûts que cette étiquette ne change pas : mois clos, étiquette de même nom plus proche. */
    public const CLOSED = 'closed';
    public const OTHER = 'other';

    /**
     * @param array<string, mixed> $row Ligne de la table des étiquettes ; sans id pour une nouvelle.
     * @return list<array{currency: string, total: float, count: int, rows: array<int|string,
     *     array{amount: float, count: int}>}> Par devise ; clé : numéro de la règle (à partir de 0),
     *     « default », « provider », « none », « closed » ou « other ».
     */
    public static function build(array $row, string $from, string $to): array
    {
        global $DB;

        $entity = (int) $row['entities_id'];
        $entities = empty($row['is_recursive'])
            ? [$entity]
            : array_values(getSonsOf('glpi_entities', $entity));
        $resolver = VirtualTagResolver::withCandidate($row, $from, $to);
        $columns = $resolver->columns(['currency', 'usage_month']);
        $iterator = $DB->request([
            'SELECT'  => [...$columns, 'SUM' => 'cost AS total', 'COUNT' => 'id AS nb'],
            'FROM'    => CostTables::LINES,
            'WHERE'   => [
                ['usage_month' => ['>=', $from]],
                ['usage_month' => ['<=', $to]],
                ['entities_id' => $entities],
                (new DbUtils())->getEntitiesRestrictCriteria(CostTables::LINES, '', '', false),
            ],
            'GROUPBY' => $columns,
        ]);
        $tables = [];
        foreach ($iterator as $line) {
            $source = self::source($resolver, $line);
            $currency = (string) $line['currency'];
            $tables[$currency] ??= ['currency' => $currency, 'total' => 0.0, 'count' => 0, 'rows' => []];
            $tables[$currency]['rows'][$source] ??= ['amount' => 0.0, 'count' => 0];
            $tables[$currency]['rows'][$source]['amount'] += (float) $line['total'];
            $tables[$currency]['rows'][$source]['count'] += (int) $line['nb'];
            $tables[$currency]['total'] += (float) $line['total'];
            $tables[$currency]['count'] += (int) $line['nb'];
        }
        ksort($tables);
        foreach ($tables as &$table) {
            // Les coûts ont 6 décimales : l'arrondi efface seulement l'erreur de calcul flottant.
            $table['total'] = round($table['total'], 6);
            foreach ($table['rows'] as &$entry) {
                $entry['amount'] = round($entry['amount'], 6);
            }
            unset($entry);
        }
        unset($table);

        return array_values($tables);
    }

    /**
     * @param array<string, mixed> $line
     */
    private static function source(VirtualTagResolver $resolver, array $line): int|string
    {
        if ($resolver->isClosed((int) $line['entities_id'], (string) $line['usage_month'])) {
            return self::CLOSED;
        }
        $result = $resolver->resolve($line)[0] ?? null;

        return $result === null || $result['id'] !== VirtualTagResolver::CANDIDATE
            ? self::OTHER
            : $result['source'];
    }
}
