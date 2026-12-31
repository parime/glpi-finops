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
use GlpiPlugin\Finops\ConfigPage;
use GlpiPlugin\Finops\M365License;
use GlpiPlugin\Finops\M365Savings;
use GlpiPlugin\Finops\M365Tenant;
use GlpiPlugin\Finops\Menu;
use GlpiPlugin\Finops\PageTitle;
use GlpiPlugin\Finops\ProviderRecommendation;

// Licences Microsoft 365 (issue #172), Gestion > FinOps > Optimisation > Licences Microsoft 365 :
// - ajout, modification, suppression et test de connexion d'un locataire depuis l'onglet « Sources de
//   coûts » de la configuration (droit de configuration de GLPI et entité du locataire) ;
// - lecture sur clic : droit d'import du plugin et entité du locataire ;
// - prix d'une licence : droit UPDATE du plugin, entité du locataire et lecture du contrat choisi ;
// - consultation : droit READ du plugin, entités de la session. Le ticket proposé est créé par
//   front/recommendation.php. Rien n'est modifié chez Microsoft.
// CSRF contrôlé par GLPI sur chaque POST (jeton sous GLPI 11, en-têtes Origin et Sec-Fetch-Site sous GLPI 12).
Session::checkLoginUser();

$tenant = new M365Tenant();
$id = (int) ($_POST['id'] ?? 0);
// Saisie sans les clés « add » et « update » : GLPI garderait sinon le formulaire, secret client en
// clair compris, dans la session (saveInput).
$input = array_diff_key($_POST, ['add' => true, 'update' => true]);
$pageUrl = Menu::url(Menu::TAB_M365);
$configUrl = ConfigPage::url(ConfigPage::TAB_SOURCES);
$saved = __('Microsoft 365 tenant saved.', 'finops');

if (isset($_POST['add'])) {
    Session::checkRight('config', UPDATE);
    $tenant->check(-1, CREATE, $input);
    if ($tenant->add($input) !== false) {
        Session::addMessageAfterRedirect(htmlescape($saved), false, INFO);
    }
    Html::redirect($configUrl);
} elseif (isset($_POST['update'])) {
    Session::checkRight('config', UPDATE);
    $tenant->check($id, UPDATE);
    $input = ['id' => $id] + $input;
    if (isset($input['entities_id']) && !Session::haveAccessToEntity((int) $input['entities_id'])) {
        unset($input['entities_id']);
    }
    if ($tenant->update($input)) {
        Session::addMessageAfterRedirect(htmlescape($saved), false, INFO);
    }
    Html::redirect($configUrl);
} elseif (isset($_POST['purge'])) {
    Session::checkRight('config', UPDATE);
    $tenant->check($id, PURGE);
    $tenant->delete(['id' => $id], true);
    Session::addMessageAfterRedirect(htmlescape(__('Microsoft 365 tenant deleted.', 'finops')), false, INFO);
    Html::redirect($configUrl);
} elseif (isset($_POST['test'])) {
    Session::checkRight('config', UPDATE);
    $tenant->check($id, UPDATE);
    $result = $tenant->testConnection();
    $message = $result['ok']
        ? __('Connection to Microsoft Graph works: the licenses can be read.', 'finops')
        : sprintf(__('Connection to Microsoft Graph failed: %s', 'finops'), $result['message']);
    Session::addMessageAfterRedirect(htmlescape($message), false, $result['ok'] ? INFO : ERROR);
    Html::redirect($configUrl);
} elseif (isset($_POST['read'])) {
    Session::checkRight(Menu::RIGHTNAME, CREATE);
    $tenant->check($id, READ);
    $result = $tenant->readLicenses();
    $message = $result['ok']
        ? M365Tenant::readSummary($result)
        : sprintf(__('Reading failed, the previous figures are kept: %s', 'finops'), $result['message']);
    $level = $result['disabled'] === '' ? INFO : WARNING;
    Session::addMessageAfterRedirect(htmlescape($message), false, $result['ok'] ? $level : ERROR);
    Html::redirect($pageUrl);
} elseif (isset($_POST['save_price'])) {
    Session::checkRight(Menu::RIGHTNAME, UPDATE);
    (new M365License())->check($id, UPDATE);
    $error = M365License::savePrice($id, $input);
    $message = $error === '' ? __('Price saved.', 'finops') : $error;
    Session::addMessageAfterRedirect(htmlescape($message), false, $error === '' ? INFO : ERROR);
    Html::redirect($error === '' ? $pageUrl : Menu::url(Menu::TAB_M365, ['price' => $id]));
}

Session::checkRight(Menu::RIGHTNAME, READ);
$edited = null;
$price = (int) ($_GET['price'] ?? 0);
if ($price > 0) {
    // Formulaire du prix d'un produit : mêmes droits que son enregistrement.
    $license = new M365License();
    $license->check($price, UPDATE);
    $edited = M365License::present($license->fields);
}
$rows = M365License::listing();

Html::header(PageTitle::of('m365'), '', 'management', Menu::class, Menu::TAB_OPTIMIZATION);
TemplateRenderer::getInstance()->display('@finops/m365_licenses.html.twig', [
    'tabs'             => Menu::tabs(Menu::TAB_OPTIMIZATION),
    'page_url'         => $pageUrl,
    'optimization_url' => Menu::url(Menu::TAB_OPTIMIZATION),
    'reco_url'         => Menu::url(Menu::TAB_RECOMMENDATIONS),
    'tenants'          => M365Tenant::listing(),
    'rows'             => $rows,
    'summary'          => M365License::summary($rows),
    'edited'           => $edited,
    'recommendations'  => M365Savings::byLicense(),
    'states'           => ProviderRecommendation::states(),
    'can_read'         => M365Tenant::canLaunchRead(),
    'can_update'       => M365License::canUpdate(),
    'can_ticket'       => ProviderRecommendation::canPropose(),
    'config_url'       => M365Tenant::canUpdate() ? $configUrl : '',
]);
Html::footer();
