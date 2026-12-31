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

use GlpiPlugin\Finops\Compat\Base\MenuBase;
use Session;

/**
 * Seule entrée de menu d'usage du plugin : Gestion > FinOps (charte commune, section 9). Ses écrans
 * sont des sous-pages reliées par une barre d'onglets commune (templates/_section_nav.html.twig) :
 * coûts par fournisseur et par mois, ressources, budgets, anomalies, répartition, optimisation, import. Les
 * réglages sont dans la page de configuration du plugin (ConfigPage).
 *
 * Droits (un seul droit, plugin_finops) : READ consulte, CREATE importe, UPDATE rattache une
 * ressource à un actif et gère les budgets et les règles de refacturation, PURGE supprime un import et
 * ses lignes, un budget ou une règle.
 */
class Menu extends MenuBase
{
    public const RIGHTNAME = 'plugin_finops';

    public const TAB_OVERVIEW = 'overview';
    public const TAB_RESOURCES = 'resource';
    public const TAB_IMPORT = 'import';
    public const TAB_BUDGETS = 'budget';
    public const TAB_ALLOCATION = 'allocation';
    public const TAB_OPTIMIZATION = 'optimization';
    public const TAB_ANOMALIES = 'anomaly';
    /**
     * Prévisions et tendances (issue #17) : sous-page de l'onglet Coûts, ouverte depuis la page des
     * coûts et les cartes du tableau de bord (la barre d'onglets est limitée à 7 écrans).
     */
    public const TAB_FORECAST = 'forecast';
    /** Coûts unitaires (issue #167) : sous-page de l'onglet Coûts, comme les prévisions. */
    public const TAB_UNITCOSTS = 'unitcost';
    /** Étiquettes virtuelles (issue #168) : sous-page de l'onglet Répartition. */
    public const TAB_VIRTUAL_TAGS = 'virtualtag';
    /** Vues de coûts enregistrées (issue #169) : sous-page de l'onglet Coûts. */
    public const TAB_VIEWS = 'costview';
    /** Coûts du support et relevé du temps passé (issue #166) : sous-pages de l'onglet Coûts. */
    public const TAB_SUPPORT = 'supportcost';
    public const TAB_SUPPORT_TIME = 'supporttime';
    /** Tickets hors contrat (issue #156) : à côté du relevé du temps passé. */
    public const TAB_SUPPORT_UNCOVERED = 'supportuncovered';
    /**
     * Recommandations d'économies des fournisseurs (issue #132) : sous-page de l'onglet
     * Optimisation, ouverte depuis la page d'optimisation et la carte du tableau de bord.
     */
    public const TAB_RECOMMENDATIONS = 'recommendation';
    /** Licences Microsoft 365 (issue #172) : sous-page de l'onglet Optimisation. */
    public const TAB_M365 = 'm365';
    /** Réservations et plans d'économies (issue #20) : sous-page de l'onglet Optimisation. */
    public const TAB_COMMITMENTS = 'commitment';
    /** Contrats et licences de GLPI (issue #15) : sous-page de l'onglet Coûts. */
    public const TAB_NATIVE = 'nativecost';
    /** Dépendance aux fournisseurs et processus de GRC Manager (issue #14) : sous-page de l'onglet Coûts. */
    public const TAB_DEPENDENCY = 'dependency';
    /** Coût des applications de GLPI (issue #16) : sous-page de l'onglet Coûts. */
    public const TAB_SERVICES = 'servicecost';
    /** Coût des services conteneurisés de l'Inventaire Docker (issue #13) : sous-page de l'onglet Coûts. */
    public const TAB_CONTAINERS = 'containercost';
    /** Empreinte carbone (issue #21) : sous-page de l'onglet Coûts, et import de l'onglet Import. */
    public const TAB_CARBON = 'carbon';
    public const TAB_CARBON_IMPORT = 'carbonimport';

    /** Commandes imputées aux budgets (issue #140) : sous-page de l'onglet Budgets. */
    public const TAB_PURCHASES = 'purchaseorder';

    public static function getTypeName($nb = 0)
    {
        return __('FinOps', 'finops');
    }

    /**
     * @return string
     */
    public static function getIcon()
    {
        return 'ti ti-report-money';
    }

    public static function canView(): bool
    {
        return (bool) Session::haveRight(self::RIGHTNAME, READ);
    }

    public static function canCreate(): bool
    {
        return false;
    }

    /**
     * Adresse d'une page du plugin (front/<page>.php), relative à la racine de GLPI ou complète.
     *
     * @param array<string, int|string> $params
     */
    public static function url(string $page, array $params = [], bool $full = true): string
    {
        global $CFG_GLPI;

        $url = ($full ? (string) $CFG_GLPI['root_doc'] : '') . '/plugins/finops/front/' . $page . '.php';

        return $params === [] ? $url : $url . '?' . http_build_query($params);
    }

    /**
     * Entrée Gestion > FinOps, qui ouvre les coûts. Les options donnent le fil d'Ariane des sous-pages.
     *
     * @return array<string, mixed>|false
     */
    public static function getMenuContent()
    {
        if (!self::canView()) {
            return false;
        }
        $options = [];
        foreach (self::screens() as $key => $screen) {
            $options[$key] = ['title' => $screen['label'], 'page' => $screen['url'], 'icon' => $screen['icon']];
        }

        return [
            'title'   => self::getTypeName(2),
            'page'    => self::url(self::TAB_OVERVIEW, [], false),
            'icon'    => self::getIcon(),
            'options' => $options,
        ];
    }

    /**
     * Écrans de l'entrée, dans l'ordre des onglets, selon les droits de la session.
     *
     * @return array<string, array{label: string, icon: string, url: string}>
     */
    private static function screens(): array
    {
        $screens = [
            self::TAB_OVERVIEW => [
                'label' => __('Costs', 'finops'),
                'icon'  => 'ti ti-chart-bar',
                'url'   => self::url(self::TAB_OVERVIEW, [], false),
            ],
            self::TAB_RESOURCES => [
                'label' => Resource::getTypeName(2),
                'icon'  => Resource::getIcon(),
                'url'   => self::url(self::TAB_RESOURCES, [], false),
            ],
            self::TAB_BUDGETS => [
                'label' => CostBudget::getTypeName(2),
                'icon'  => CostBudget::getIcon(),
                'url'   => self::url(self::TAB_BUDGETS, [], false),
            ],
            // Hausses brutales de coût (issue #18).
            self::TAB_ANOMALIES => [
                'label' => __('Anomalies', 'finops'),
                'icon'  => CostAnomaly::getIcon(),
                'url'   => self::url(self::TAB_ANOMALIES, [], false),
            ],
            // Showback et chargeback (issue #7).
            self::TAB_ALLOCATION => [
                'label' => __('Allocation', 'finops'),
                'icon'  => ChargebackRule::getIcon(),
                'url'   => self::url(self::TAB_ALLOCATION, [], false),
            ],
            // Ressources sous-utilisées (issue #8).
            self::TAB_OPTIMIZATION => [
                'label' => __('Optimization', 'finops'),
                'icon'  => 'ti ti-bulb',
                'url'   => self::url(self::TAB_OPTIMIZATION, [], false),
            ],
        ];
        if (CostImport::canCreate()) {
            $screens[self::TAB_IMPORT] = [
                'label' => __('Import', 'finops'),
                'icon'  => CostImport::getIcon(),
                'url'   => self::url(self::TAB_IMPORT, [], false),
            ];
        }

        return $screens;
    }

    /**
     * Onglets des sous-pages, pour templates/_section_nav.html.twig (adresses complètes).
     *
     * @return list<array{label: string, icon: string, url: string, active: bool}>
     */
    public static function tabs(string $active): array
    {
        global $CFG_GLPI;

        $tabs = [];
        foreach (self::screens() as $key => $screen) {
            $tabs[] = [
                'label'  => $screen['label'],
                'icon'   => $screen['icon'],
                'url'    => (string) $CFG_GLPI['root_doc'] . $screen['url'],
                'active' => $key === $active,
            ];
        }

        return $tabs;
    }
}
