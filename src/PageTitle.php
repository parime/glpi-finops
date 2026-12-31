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

/**
 * Titre de chaque page du plugin (issue #272) : son nom, puis celui du plugin. L'onglet du navigateur et le
 * titre lu par un lecteur d'écran (public/js/finops-a11y.js) disent ainsi où l'on est (WCAG 2.4.2).
 */
final class PageTitle
{
    /** @param string $page Nom du fichier de front/, sans extension. */
    public static function of(string $page): string
    {
        $label = self::labels()[$page] ?? '';

        return $label === '' ? Menu::getTypeName() : $label . ' - ' . Menu::getTypeName();
    }

    /** @return array<string, string> */
    private static function labels(): array
    {
        return [
            'overview'         => __('Costs', 'finops'),
            'resource'         => Resource::getTypeName(2),
            'budget'           => CostBudget::getTypeName(2),
            'anomaly'          => __('Anomalies', 'finops'),
            'allocation'       => __('Allocation', 'finops'),
            'optimization'     => __('Optimization', 'finops'),
            'import'           => __('Import', 'finops'),
            'carbon'           => __('Carbon footprint', 'finops'),
            'carbonimport'     => CarbonImport::getTypeName(2),
            'commitment'       => __('Commitments', 'finops'),
            'config'           => __('Setup'),
            'containercost'    => __('Containerized services', 'finops'),
            'costview'         => __('Saved views', 'finops'),
            'dependency'       => __('Provider dependency', 'finops'),
            'forecast'         => __('Forecast and trends', 'finops'),
            'm365'             => __('Microsoft 365 licenses', 'finops'),
            'missingmachine'   => __('Machines missing from GLPI', 'finops'),
            'nativecost'       => __('Contracts and licenses', 'finops'),
            'opencost'         => __('OpenCost (Kubernetes)', 'finops'),
            'purchaseorder'    => PurchaseOrder::getTypeName(2),
            'recommendation'   => __('Provider recommendations', 'finops'),
            'sangfor'          => SangforAccount::getTypeName(2),
            'servicecost'      => __('Application costs', 'finops'),
            'supportcost'      => __('Support costs', 'finops'),
            'supporttime'      => __('Time spent by customer', 'finops'),
            'supportuncovered' => __('Tickets outside any contract', 'finops'),
            'timecredit'       => TimeCredit::getTypeName(2),
            'unitcost'         => __('Unit costs', 'finops'),
            'virtualization'   => VirtPlatform::getTypeName(2),
            'virtualtag'       => __('Virtual tags', 'finops'),
        ];
    }
}
