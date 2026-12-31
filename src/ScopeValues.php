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

use GlpiPlugin\Finops\Install\CostTables;

/**
 * Valeurs déjà connues pour la portée d'un budget ou d'une métrique : fournisseurs, comptes, centres de coût et
 * étiquettes des coûts importés dans les entités de la session. De simples propositions : toute autre valeur
 * reste acceptée.
 */
final class ScopeValues
{
    /** Ressources lues et étiquettes proposées au plus. */
    private const MAX_RESOURCES = 5000;
    private const MAX_TAGS = 200;
    private const MAX_LENGTH = 255;

    /**
     * @return array<string, list<string>> Portée (CostBudget::SCOPE_*) => valeurs.
     */
    public static function known(): array
    {
        global $DB;

        $columns = CostViewReport::choices();
        $tags = $centers = [];
        $costCenter = Allocation::costCenterTag();
        $iterator = $DB->request([
            'SELECT' => 'tags',
            'FROM'   => CostTables::RESOURCES,
            'WHERE'  => getEntitiesRestrictCriteria(CostTables::RESOURCES) + [['NOT' => ['tags' => '']]],
            'ORDER'  => ['last_seen DESC', 'id DESC'],
            'LIMIT'  => self::MAX_RESOURCES,
        ]);
        foreach ($iterator as $row) {
            $decoded = TagPolicy::decode((string) $row['tags']);
            foreach ($decoded as $key => $value) {
                $pair = $key . '=' . trim($value);
                if (trim($value) !== '' && mb_strlen($pair) <= self::MAX_LENGTH) {
                    $tags[$pair] = ($tags[$pair] ?? 0) + 1;
                }
            }
            $center = TagPolicy::value($decoded, $costCenter);
            if ($center !== '') {
                $centers[$center] = ($centers[$center] ?? 0) + 1;
            }
        }

        return [
            CostBudget::SCOPE_PROVIDER    => array_map('strval', array_values($columns['provider'])),
            CostBudget::SCOPE_ACCOUNT     => array_map('strval', array_values($columns['account'])),
            CostBudget::SCOPE_COST_CENTER => self::common($centers),
            CostBudget::SCOPE_TAG         => self::common($tags),
        ];
    }

    /**
     * Les plus fréquentes, par ordre alphabétique : une étiquette propre à une ressource n'aide pas à choisir.
     *
     * @param array<int|string, int> $counts
     * @return list<string>
     */
    private static function common(array $counts): array
    {
        arsort($counts);
        $values = array_map('strval', array_keys(array_slice($counts, 0, self::MAX_TAGS, true)));
        natcasesort($values);

        return array_values($values);
    }
}
