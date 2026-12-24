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
 * API AWS Cost Explorer en lecture seule (issue #3, seconde phase) : coûts quotidiens non mixés
 * par compte et par service, lus sur clic ou par la tâche planifiée facultative, et ramenés aux
 * lignes communes du fournisseur « aws », comme le fichier CUR. Comptes et clés : onglet
 * « Sources de coûts » de la configuration ; lecture : page d'import.
 */
final class AwsCostExplorerSource implements CostSource
{
    public const KEY = 'aws-ce';

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return __('AWS Cost Explorer', 'finops');
    }

    public function description(): string
    {
        return __(
            'Daily unblended costs per AWS account and service, read from the Cost Explorer API '
            . '(each call is billed 0.01 USD by AWS).',
            'finops'
        );
    }

    public function icon(): string
    {
        return 'ti ti-brand-aws';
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
