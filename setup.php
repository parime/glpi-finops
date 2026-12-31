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

use Glpi\Plugin\Hooks;
use GlpiPlugin\Finops\ApplianceCost;
use GlpiPlugin\Finops\BudgetTicket;
use GlpiPlugin\Finops\BusinessMetric;
use GlpiPlugin\Finops\CostAnomaly;
use GlpiPlugin\Finops\CostBudget;
use GlpiPlugin\Finops\CostImport;
use GlpiPlugin\Finops\CostLine;
use GlpiPlugin\Finops\CostView;
use GlpiPlugin\Finops\CustomerCredits;
use GlpiPlugin\Finops\DashboardCards;
use GlpiPlugin\Finops\Estimate;
use GlpiPlugin\Finops\EstimateStore;
use GlpiPlugin\Finops\Menu;
use GlpiPlugin\Finops\Profile;
use GlpiPlugin\Finops\ProviderSupplier;
use GlpiPlugin\Finops\PurchaseOrder;
use GlpiPlugin\Finops\Resource;
use GlpiPlugin\Finops\TimeCredit;
use GlpiPlugin\Finops\UnderusedAlert;
use GlpiPlugin\Finops\UnderusedTicket;

define('PLUGIN_FINOPS_VERSION', '0.29.0');
define('PLUGIN_FINOPS_MIN_GLPI', '11.0.0');
// GLPI 11 et 12 depuis un seul code source (voir src/Compat/).
define('PLUGIN_FINOPS_MAX_GLPI', '12.99.99');
define('PLUGIN_FINOPS_MIN_PHP', '8.2.0');

function plugin_init_finops(): void
{
    global $PLUGIN_HOOKS;

    // Version majeure de GLPI non vérifiée : rien n'est déclaré (les classes pourraient ne pas
    // se charger). Comparaison de version et non isPluginActive() : cette fonction sert aussi
    // pendant l'installation, avant l'activation.
    if (version_compare(GLPI_VERSION, PLUGIN_FINOPS_MAX_GLPI, '>')) {
        return;
    }

    // Onglet « FinOps » des profils (droits du plugin) et des actifs rattachés à une ressource.
    Plugin::registerClass(Profile::class, ['addtabon' => ['Profile']]);
    Plugin::registerClass(Resource::class, ['addtabon' => Resource::ASSET_TYPES]);
    // Coût complet d'une application (issue #16) : onglet « Coût ».
    Plugin::registerClass(ApplianceCost::class, ['addtabon' => ['Appliance']]);
    Plugin::registerClass(CostLine::class);
    Plugin::registerClass(CostImport::class);
    // Budgets (issue #9) : onglet FinOps des budgets natifs de GLPI, et modèle de notification
    // réglable dans Configuration > Notifications.
    Plugin::registerClass(CostBudget::class, ['addtabon' => ['Budget'], 'notificationtemplates_types' => true]);
    // Tickets proposés pour un budget en dépassement : onglet FinOps du ticket relié.
    Plugin::registerClass(BudgetTicket::class, ['addtabon' => ['Ticket']]);
    // Tickets proposés pour une ressource sous-utilisée (issue #8) : onglet du ticket relié.
    Plugin::registerClass(UnderusedTicket::class, ['addtabon' => ['Ticket']]);
    // Alerte sur les ressources sous-utilisées (issue #262) : modèle de notification réglable.
    Plugin::registerClass(UnderusedAlert::class, ['notificationtemplates_types' => true]);
    // Anomalies de coût (issue #18) : modèle de notification réglable dans Configuration >
    // Notifications (notification envoyée seulement si activée dans la configuration du plugin).
    Plugin::registerClass(CostAnomaly::class, ['notificationtemplates_types' => true]);
    // Métriques métier des coûts unitaires (issue #167) : modèle de notification réglable.
    Plugin::registerClass(BusinessMetric::class, ['notificationtemplates_types' => true]);
    // Vues de coûts enregistrées (issue #169) : modèle de notification réglable.
    Plugin::registerClass(CostView::class, ['notificationtemplates_types' => true]);
    // Commandes imputées aux budgets (issue #140) : documents joints de GLPI, onglet des fournisseurs.
    Plugin::registerClass(PurchaseOrder::class, ['document_types' => true, 'addtabon' => ['Supplier']]);
    // Estimation avant déploiement (issue #170), si elle est activée : onglet des tickets, changements et projets.
    Plugin::registerClass(Estimate::class, ['addtabon' => Estimate::ITEMTYPES]);
    // Forfaits de temps (issue #138) : onglet des contrats (périodes de crédit) et des tickets liés
    // à un contrat qui a un forfait (solde, tâches décomptées), modèle de notification réglable.
    Plugin::registerClass(TimeCredit::class, [
        'addtabon'                    => ['Contract', 'Ticket'],
        'notificationtemplates_types' => true,
    ]);

    // Charte commune, section 9 : une seule entrée de menu d'usage (Gestion > FinOps, écrans en
    // onglets) et tous les réglages dans la page de configuration du plugin (Configuration > Plugins).
    $PLUGIN_HOOKS[Hooks::MENU_TOADD]['finops'] = ['management' => [Menu::class]];
    $PLUGIN_HOOKS[Hooks::CONFIG_PAGE]['finops'] = 'front/config.php';

    // Contraste des textes (palettes sombres comprises) : écrans et onglets du plugin seulement.
    $PLUGIN_HOOKS[Hooks::ADD_CSS]['finops'][] = 'css/finops-screens.css';
    // Accessibilité (issue #272) : focus, écrans étroits, erreurs et aides reliées aux champs.
    $PLUGIN_HOOKS[Hooks::ADD_CSS]['finops'][] = 'css/finops-a11y.css';
    $PLUGIN_HOOKS[Hooks::ADD_JAVASCRIPT]['finops'][] = 'js/finops-a11y.js';
    if (str_contains((string) ($_SERVER['REQUEST_URI'] ?? ''), '/finops/front/')) {
        $PLUGIN_HOOKS[Hooks::ADD_CSS]['finops'][] = 'css/finops-page.css';
    }

    // Vue client des forfaits de temps (issue #156), interface simplifiée : le cœur ne garde sur un
    // profil simplifié que les droits de cette liste. Entrée de menu seulement avec ce droit.
    if (!in_array(CustomerCredits::RIGHTNAME, \Profile::$helpdesk_rights, true)) {
        \Profile::$helpdesk_rights[] = CustomerCredits::RIGHTNAME;
    }
    if (CustomerCredits::canView()) {
        $PLUGIN_HOOKS[Hooks::HELPDESK_MENU_ENTRY]['finops'] = '/front/' . CustomerCredits::PAGE . '.php';
        $PLUGIN_HOOKS[Hooks::HELPDESK_MENU_ENTRY_ICON]['finops'] = TimeCredit::getIcon();
    }

    // Clés AWS, secret Azure, clé de compte de service Google, clés OVHcloud et OUTSCALE, identifiants Sangfor et
    // des plateformes de virtualisation, jeton OpenCost, chiffrés par GLPIKey : déclarés pour que la
    // commande de changement de clé de GLPI (security:change_key) les rechiffre.
    $PLUGIN_HOOKS[Hooks::SECURED_FIELDS]['finops'] = array_merge(
        \GlpiPlugin\Finops\AiAccount::SECURED_FIELDS,
        \GlpiPlugin\Finops\AwsAccount::SECURED_FIELDS,
        \GlpiPlugin\Finops\AzureSubscription::SECURED_FIELDS,
        \GlpiPlugin\Finops\GcpAccount::SECURED_FIELDS,
        \GlpiPlugin\Finops\ImportSource::SECURED_FIELDS,
        \GlpiPlugin\Finops\OpenCostCluster::SECURED_FIELDS,
        \GlpiPlugin\Finops\M365Tenant::SECURED_FIELDS,
        \GlpiPlugin\Finops\OutscaleAccount::SECURED_FIELDS,
        \GlpiPlugin\Finops\OvhAccount::SECURED_FIELDS,
        \GlpiPlugin\Finops\SangforAccount::SECURED_FIELDS,
        \GlpiPlugin\Finops\ScalewayAccount::SECURED_FIELDS,
        \GlpiPlugin\Finops\VirtPlatform::SECURED_FIELDS
    );

    // Fournisseur de GLPI supprimé : ses liens avec les fournisseurs de coûts aussi (issue #14).
    // Budget de GLPI supprimé : ses commandes et ses estimations restent, sans budget (issues #140 et #170).
    // Ticket, changement ou projet supprimé : son estimation aussi (issue #170).
    $PLUGIN_HOOKS[Hooks::ITEM_PURGE]['finops'] = [
        Supplier::class => [ProviderSupplier::class, 'forget'],
        Budget::class   => [PurchaseOrder::class, 'forgetBudget'],
        Ticket::class   => [EstimateStore::class, 'forget'],
        Change::class   => [EstimateStore::class, 'forget'],
        Project::class  => [EstimateStore::class, 'forget'],
    ];

    // Cartes du tableau de bord natif de GLPI (issue #23), proposées avec le droit de lecture du plugin.
    $PLUGIN_HOOKS[Hooks::DASHBOARD_CARDS]['finops'] = [DashboardCards::class, 'cards'];
}

/**
 * @return array<string, mixed>
 */
function plugin_version_finops(): array
{
    return [
        'name'         => 'FinOps',
        'version'      => PLUGIN_FINOPS_VERSION,
        'author'       => 'Vincent GUILLOTTE',
        'license'      => 'GPL-3.0-or-later',
        'homepage'     => 'https://github.com/parime/glpi-finops',
        'requirements' => [
            'glpi' => [
                'min' => PLUGIN_FINOPS_MIN_GLPI,
                'max' => PLUGIN_FINOPS_MAX_GLPI,
            ],
            'php'  => [
                'min' => PLUGIN_FINOPS_MIN_PHP,
            ],
        ],
    ];
}

function plugin_finops_check_prerequisites(): bool
{
    if (version_compare(PHP_VERSION, PLUGIN_FINOPS_MIN_PHP, '<')) {
        echo sprintf('PHP %s or later is required.', PLUGIN_FINOPS_MIN_PHP);
        return false;
    }

    return true;
}

function plugin_finops_check_config(bool $verbose = false): bool
{
    return true;
}
