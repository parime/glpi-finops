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
use Session;

/**
 * Réglages communs des comptes lus mois par mois par une API de coûts (AWS Cost Explorer, Azure
 * Cost Management) : période lue, plafond d'appels par lecture et tâche planifiée facultative.
 * La classe qui l'utilise définit MIN_MONTHS, MAX_MONTHS, MIN_CALLS, MAX_CALLS, DEFAULT_CALLS,
 * RIGHTNAME, validate() et refuse().
 */
trait MonthlyApiSettings
{
    use ConfigManagedRights;

    /** Lancer une lecture : droit d'import du plugin. */
    public static function canLaunchRead(): bool
    {
        return (bool) Session::haveRight(self::RIGHTNAME, CREATE);
    }

    public function prepareInputForAdd($input)
    {
        $input = $this->validate($input, true);

        return $input === false ? false : $input;
    }

    /**
     * Identifiant, entité et nom, contrôlés à la création ou quand ils sont envoyés.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>|false
     */
    private function validateIdentity(array $input, bool $creation, string $nameRequired): array|false
    {
        $clean = [];
        if (isset($input['id'])) {
            $clean['id'] = (int) $input['id'];
        }
        if ($creation || isset($input['entities_id'])) {
            $clean['entities_id'] = (int) ($input['entities_id'] ?? 0);
        }
        if ($creation || isset($input['name'])) {
            $clean['name'] = CsvCostParser::clean((string) ($input['name'] ?? ''));
            if ($clean['name'] === '') {
                return $this->refuse($nameRequired);
            }
        }

        return $clean;
    }

    /**
     * Période, plafond d'appels et tâche planifiée, ramenés dans leurs bornes.
     *
     * @param array<string, mixed> $input
     * @return array<string, int>
     */
    private static function readSettings(array $input, bool $creation): array
    {
        $clean = [];
        if ($creation || isset($input['months'])) {
            $clean['months'] = max(self::MIN_MONTHS, min(self::MAX_MONTHS, (int) ($input['months'] ?? 3)));
        }
        if ($creation || isset($input['max_calls'])) {
            $clean['max_calls'] = max(
                self::MIN_CALLS,
                min(self::MAX_CALLS, (int) ($input['max_calls'] ?? self::DEFAULT_CALLS))
            );
        }
        // Case à cocher : absente du formulaire quand elle n'est pas cochée (champ caché à 0).
        if ($creation || isset($input['is_scheduled'])) {
            $clean['is_scheduled'] = (int) (bool) ($input['is_scheduled'] ?? 0);
        }
        // Recommandations d'économies du fournisseur (issue #132), avec les mêmes identifiants.
        if ($creation || isset($input['read_recommendations'])) {
            $clean['read_recommendations'] = (int) (bool) ($input['read_recommendations'] ?? 0);
        }

        return $clean;
    }
}
