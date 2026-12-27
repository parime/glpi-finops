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

namespace GlpiPlugin\Finops\Source;

/**
 * API Cost Details d'Azure Cost Management en lecture seule (issue #4, seconde phase) : coûts
 * détaillés d'un abonnement, un rapport par mois terminé, lus sur clic ou par la tâche planifiée
 * facultative, et ramenés aux lignes communes comme l'export Azure déposé en fichier
 * (AzureCostSource). Abonnements et principal de service : onglet « Sources de coûts » de la
 * configuration ; lecture : page d'import.
 */
final class AzureCostApiSource implements CostSource
{
    public const KEY = 'azure-api';

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return __('Azure Cost Management API', 'finops');
    }

    public function description(): string
    {
        return __(
            'Cost details of an Azure subscription (Enterprise Agreement or Microsoft Customer Agreement), '
            . 'read month by month from the Cost Details API with a read-only service principal.',
            'finops'
        );
    }

    public function icon(): string
    {
        return 'ti ti-brand-azure';
    }

    public function kind(): string
    {
        return self::KIND_API;
    }

    public function isAvailable(): bool
    {
        return true;
    }
}
