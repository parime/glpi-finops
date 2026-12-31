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

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Finops\AccountingExport;
use GlpiPlugin\Finops\AiAccount;
use GlpiPlugin\Finops\AssetMatcher;
use GlpiPlugin\Finops\AwsAccount;
use GlpiPlugin\Finops\AzureSubscription;
use GlpiPlugin\Finops\Carbon\FactorCsv;
use GlpiPlugin\Finops\Carbon\FactorSets;
use GlpiPlugin\Finops\ChargebackRule;
use GlpiPlugin\Finops\Config;
use GlpiPlugin\Finops\ConfigPage;
use GlpiPlugin\Finops\Files\AllowedFolders;
use GlpiPlugin\Finops\GcpAccount;
use GlpiPlugin\Finops\ImportSource;
use GlpiPlugin\Finops\M365Tenant;
use GlpiPlugin\Finops\Menu;
use GlpiPlugin\Finops\OpenCostCluster;
use GlpiPlugin\Finops\OutscaleAccount;
use GlpiPlugin\Finops\OvhAccount;
use GlpiPlugin\Finops\PageTitle;
use GlpiPlugin\Finops\PluginVersion;
use GlpiPlugin\Finops\SangforAccount;
use GlpiPlugin\Finops\ScalewayAccount;
use GlpiPlugin\Finops\SetupWizard;
use GlpiPlugin\Finops\Source\SourceRegistry;
use GlpiPlugin\Finops\SupportRates;
use GlpiPlugin\Finops\VirtPlatform;

// Page de configuration du plugin (Configuration > Plugins > FinOps) : le seul endroit où le plugin
// se règle (charte commune, section 9), en onglets. Droit de configuration de GLPI.
Session::checkRight('config', UPDATE);

if (isset($_POST['update'])) {
    // CSRF contrôlé par GLPI avant cette page : jeton _glpi_csrf_token sous GLPI 11, en-têtes
    // Origin et Sec-Fetch-Site sous GLPI 12. Valeurs validées et bornées par Config::save().
    Config::save($_POST);
    Session::addMessageAfterRedirect(htmlescape(__('Settings saved.', 'finops')), false, INFO);
    Html::redirect(ConfigPage::url());
}

// Relevé du temps passé (issue #166), onglet Support : tarif par défaut et catégories non facturables,
// tarif propre à un technicien. Valeurs validées par Config::saveSupport() et SupportRates::save().
if (isset($_POST['update_support'])) {
    Config::saveSupport($_POST);
    Session::addMessageAfterRedirect(htmlescape(__('Settings saved.', 'finops')), false, INFO);
    Html::redirect(ConfigPage::url(ConfigPage::TAB_SUPPORT));
} elseif (isset($_POST['save_rate'])) {
    $saved = SupportRates::save(
        (int) ($_POST['users_id'] ?? 0),
        $_POST['hourly_rate'] ?? '',
        (string) ($_POST['currency'] ?? '')
    );
    Session::addMessageAfterRedirect(htmlescape($saved
        ? __('Rate saved.', 'finops')
        : __('Choose a technician and give an hourly rate of zero or more.', 'finops')), false, $saved ? INFO : ERROR);
    Html::redirect(ConfigPage::url(ConfigPage::TAB_SUPPORT));
} elseif (isset($_POST['delete_rate'])) {
    SupportRates::delete((int) ($_POST['users_id'] ?? 0));
    Session::addMessageAfterRedirect(htmlescape(__('Rate deleted.', 'finops')), false, INFO);
    Html::redirect(ConfigPage::url(ConfigPage::TAB_SUPPORT));
}

// Coûts des contrats et des licences de GLPI (issue #15), onglet Contrats et licences.
if (isset($_POST['update_native'])) {
    $saved = Config::saveNative($_POST);
    Session::addMessageAfterRedirect(htmlescape($saved
        ? __('Settings saved.', 'finops')
        : __('Give the currency as a three-letter code (EUR, USD...).', 'finops')), false, $saved ? INFO : ERROR);
    Html::redirect(ConfigPage::url(ConfigPage::TAB_NATIVE));
}

// Commandes imputées aux budgets (issue #140), onglet Commandes.
if (isset($_POST['update_purchases'])) {
    Config::savePurchases($_POST);
    Session::addMessageAfterRedirect(htmlescape(__('Settings saved.', 'finops')), false, INFO);
    Html::redirect(ConfigPage::url(ConfigPage::TAB_PURCHASES));
}

// Estimations avant déploiement (issue #170), même onglet.
if (isset($_POST['update_estimates'])) {
    Config::saveEstimates($_POST);
    Session::addMessageAfterRedirect(htmlescape(__('Settings saved.', 'finops')), false, INFO);
    Html::redirect(ConfigPage::url(ConfigPage::TAB_PURCHASES));
}

// Assistant de première configuration (issue #128) : il ne garde que son propre état (étapes
// passées, assistant terminé), jamais un réglage du plugin.
$wizard = SetupWizard::forPlugin();
if (isset($_POST['wizard_action'])) {
    // Jeton CSRF vérifié par GLPI (csrf_compliant) ; action et étape validées par handle().
    $action = (string) $_POST['wizard_action'];
    try {
        $wizard->handle($action, (string) ($_POST['step'] ?? ''));
    } catch (InvalidArgumentException) {
        Session::addMessageAfterRedirect(htmlescape(__('Unknown action.', 'finops')), false, ERROR);
        Html::redirect(ConfigPage::url(ConfigPage::TAB_SETUP));
    }
    // « Passer l'assistant » et « Terminer » ramènent aux réglages, qui gardent un bouton pour le
    // rouvrir ; les autres actions restent dans l'assistant.
    Html::redirect(ConfigPage::url($action === 'finish' ? ConfigPage::TAB_GENERAL : ConfigPage::TAB_SETUP));
}

$tab = ConfigPage::tab((string) ($_GET['tab'] ?? ''));
// À la première visite de la page dans la session, l'assistant s'affiche à la place de l'onglet
// Général tant qu'une étape reste à faire (jamais après « Passer l'assistant » ou « Terminer »).
// Un onglet demandé explicitement (lien, retour depuis l'assistant) n'est jamais remplacé.
if ($tab === ConfigPage::TAB_SETUP) {
    $_SESSION[SetupWizard::SESSION_OPENED] = true;
} elseif (!isset($_GET['tab']) && $wizard->shouldOpenAutomatically($_SESSION)) {
    $tab = ConfigPage::TAB_SETUP;
}
$wizardSteps = $wizard->steps();
$values = Config::load();
// Encadré « Version du plugin » (charte section 9 bis), onglet Général seulement : pas d'appel à
// GitHub depuis les autres onglets.
$pluginVersion = $tab === ConfigPage::TAB_GENERAL
    ? (new PluginVersion('finops', 'parime/glpi-finops', PLUGIN_FINOPS_VERSION))
        ->status($values['version_check'] === '1')
    : null;
Html::header(PageTitle::of('config'), '', 'config', 'plugin');
TemplateRenderer::getInstance()->display('@finops/config.html.twig', [
    'tab'       => $tab,
    'tabs'      => ConfigPage::tabs($tab),
    'values'    => $values,
    'match_rules' => AssetMatcher::labels(),
    // Répartition (issue #7) : règle par défaut des coûts partagés.
    'allocation_methods' => ChargebackRule::methods(),
    // Export comptable (issue #22) : séparateur, décimale, encodage.
    'csv_options' => AccountingExport::formatOptions(),
    'min_mb'    => Config::MIN_UPLOAD_MB,
    'max_mb'    => Config::MAX_UPLOAD_MB,
    'sources'   => SourceRegistry::describe(),
    'version'   => PLUGIN_FINOPS_VERSION,
    // Encadré « Version du plugin » (issue #38), null hors de l'onglet Général.
    'plugin_version' => $pluginVersion,
    // Fournisseurs d'IA générative (issue #171), sans leur clé.
    'ai_accounts'  => $tab === ConfigPage::TAB_SOURCES ? AiAccount::listing() : [],
    'ai_action'    => Menu::url('aiprovider'),
    'ai_providers' => AiAccount::providerNames(),
    // Comptes AWS lus par Cost Explorer (issue #3), sans leurs clés.
    'aws_accounts' => $tab === ConfigPage::TAB_SOURCES ? AwsAccount::listing() : [],
    'aws_action'   => Menu::url('aws'),
    'aws_limits'   => AwsAccount::limits(),
    // Abonnements Azure lus par l'API Cost Details (issue #4), sans leur secret.
    'azure_subscriptions' => $tab === ConfigPage::TAB_SOURCES ? AzureSubscription::listing() : [],
    'azure_action'        => Menu::url('azure'),
    'azure_limits'        => AzureSubscription::limits(),
    // Locataires Microsoft 365 (issue #172), sans leur secret.
    'm365_tenants' => $tab === ConfigPage::TAB_SOURCES ? M365Tenant::listing() : [],
    'm365_action'  => Menu::url(Menu::TAB_M365),
    // Exports de facturation Google Cloud (issue #5), sans leur clé.
    'gcp_accounts' => $tab === ConfigPage::TAB_SOURCES ? GcpAccount::listing() : [],
    'gcp_action'   => Menu::url('gcp'),
    'gcp_limits'   => GcpAccount::limits(),
    // Fichiers lus automatiquement (issue #24), sans leurs secrets.
    'file_sources' => $tab === ConfigPage::TAB_SOURCES ? ImportSource::listing() : [],
    'file_action'  => Menu::url('importsource'),
    'file_folders' => AllowedFolders::all(),
    'file_task_on' => ImportSource::taskIsOn(),
    // Organisations Scaleway (issue #27), sans leur clé.
    'scaleway_accounts' => $tab === ConfigPage::TAB_SOURCES ? ScalewayAccount::listing() : [],
    'scaleway_action'   => Menu::url('scaleway'),
    // Comptes OUTSCALE (issue #28), sans leurs clés.
    'outscale_accounts' => $tab === ConfigPage::TAB_SOURCES ? OutscaleAccount::listing() : [],
    'outscale_action'   => Menu::url('outscale'),
    'outscale_regions'  => OutscaleAccount::regions(),
    // Comptes OVHcloud (issue #26), sans leurs clés.
    'ovh_accounts' => $tab === ConfigPage::TAB_SOURCES ? OvhAccount::listing() : [],
    'ovh_action'   => Menu::url('ovh'),
    'regions'      => OvhAccount::regions(),
    'max_projects' => OvhAccount::MAX_PROJECTS,
    'entity'       => (int) Session::getActiveEntity(),
    // Plateformes Sangfor SCP (issue #11), sans identifiant ni mot de passe.
    'sangfor_accounts' => $tab === ConfigPage::TAB_SOURCES ? SangforAccount::listing() : [],
    'sangfor_action'   => Menu::url('sangfor'),
    'currency'         => Config::defaultCurrency(),
    // Plateformes de virtualisation sur site (issue #10), sans identifiant ni secret.
    'virt_platforms' => $tab === ConfigPage::TAB_SOURCES ? VirtPlatform::listing() : [],
    'virt_action'    => Menu::url('virtualization'),
    'virt_kinds'     => VirtPlatform::kinds(),
    // Clusters Kubernetes lus par OpenCost (issue #131), sans leur jeton.
    'opencost_clusters' => $tab === ConfigPage::TAB_SOURCES ? OpenCostCluster::listing() : [],
    'opencost_action'   => Menu::url('opencost'),
    'opencost_options'  => OpenCostCluster::options(),
    // Coûts des contrats et des licences de GLPI (issue #15).
    'native_currency' => Config::nativeCurrency(),
    'native_url'      => Menu::url(Menu::TAB_NATIVE),
    // Empreinte carbone (issue #21), onglet Général : jeux de facteurs disponibles.
    'carbon_sets'    => $tab === ConfigPage::TAB_GENERAL ? FactorSets::all() : [],
    'carbon_action'  => Menu::url('carbonfactor'),
    'carbon_columns' => FactorCsv::COLUMNS,
    // Commandes imputées aux budgets (issue #140).
    'purchases_url'   => Menu::url(Menu::TAB_PURCHASES),
    // Relevé du temps passé (issue #166).
    'support_rates'      => $tab === ConfigPage::TAB_SUPPORT ? SupportRates::listing() : [],
    'support_categories' => SupportRates::freeCategories(),
    // Assistant de première configuration (issue #128) : étapes dans son onglet, avancement en tête
    // de l'onglet Général, bouton de retour quand l'onglet a été ouvert depuis une étape.
    'wizard' => [
        'steps'       => $tab === ConfigPage::TAB_SETUP ? $wizardSteps : [],
        'progress'    => $wizard->progress($wizardSteps),
        'finished'    => $wizard->isFinished(),
        'from_wizard' => isset($_GET['wizard']),
        'url'         => ConfigPage::url(ConfigPage::TAB_SETUP),
    ],
]);
Html::footer();
