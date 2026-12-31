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
use GlpiPlugin\Finops\Menu;
use GlpiPlugin\Finops\OpenCostCluster;
use GlpiPlugin\Finops\OpenCostReport;
use GlpiPlugin\Finops\PageTitle;
use GlpiPlugin\Finops\Resource;

// Clusters Kubernetes lus par OpenCost (issue #131) :
// - ajout, modification, suppression depuis l'onglet « Sources de coûts » de la configuration (droit de
//   configuration de GLPI et entité du cluster) ;
// - lecture sur clic depuis la page d'import (droit d'import du plugin et entité) ;
// - coûts par namespace (GET ?id=) : droit de lecture du plugin et entité ; rattacher un namespace à une
//   application : droit de modifier les ressources et de lire l'application (Resource::link).
// CSRF contrôlé par GLPI sur chaque POST (jeton sous GLPI 11, en-têtes Origin et Sec-Fetch-Site sous GLPI 12).
Session::checkLoginUser();

$cluster = new OpenCostCluster();
$id = (int) ($_POST['id'] ?? $_GET['id'] ?? 0);
// Saisie sans les clés « add » et « update » : GLPI garderait sinon le formulaire, jeton en clair
// compris, dans la session (saveInput).
$input = array_diff_key($_POST, ['add' => true, 'update' => true]);
$configUrl = ConfigPage::url(ConfigPage::TAB_SOURCES);
$saved = __('Kubernetes cluster saved.', 'finops');

if (isset($_POST['add'])) {
    Session::checkRight('config', UPDATE);
    $cluster->check(-1, CREATE, $input);
    if ($cluster->add($input) !== false) {
        Session::addMessageAfterRedirect(htmlescape($saved), false, INFO);
    }
    Html::redirect($configUrl);
}

// Toute autre action porte sur un cluster existant.
if ($id <= 0) {
    Html::redirect(Menu::url(Menu::TAB_ALLOCATION));
}

if (isset($_POST['update'])) {
    Session::checkRight('config', UPDATE);
    $cluster->check($id, UPDATE);
    $input = ['id' => $id] + $input;
    if (isset($input['entities_id']) && !Session::haveAccessToEntity((int) $input['entities_id'])) {
        unset($input['entities_id']);
    }
    if ($cluster->update($input)) {
        Session::addMessageAfterRedirect(htmlescape($saved), false, INFO);
    }
    Html::redirect($configUrl);
} elseif (isset($_POST['purge'])) {
    Session::checkRight('config', UPDATE);
    if ($cluster->can($id, UPDATE) && $cluster->hasClosedMonth()) {
        $message = __('This cluster has costs in a closed month: reopen the month before deleting it.', 'finops');
        Session::addMessageAfterRedirect(htmlescape($message), false, ERROR);
        Html::redirect($configUrl);
    }
    $cluster->check($id, PURGE);
    $cluster->delete(['id' => $id], true);
    $message = __('Kubernetes cluster deleted; the cost lines already created are kept.', 'finops');
    Session::addMessageAfterRedirect(htmlescape($message), false, INFO);
    Html::redirect($configUrl);
} elseif (isset($_POST['read'])) {
    Session::checkRight(Menu::RIGHTNAME, CREATE);
    $cluster->check($id, READ);
    $result = $cluster->readCosts();
    $message = OpenCostCluster::readSummary($result);
    Session::addMessageAfterRedirect(htmlescape($message), false, $result['ok'] ? INFO : ERROR);
    Html::redirect($result['ok'] ? Menu::url('opencost', ['id' => $id]) : Menu::url(Menu::TAB_IMPORT));
} elseif (isset($_POST['link']) || isset($_POST['link_all'])) {
    Session::checkRight(Menu::RIGHTNAME, UPDATE);
    $cluster->check($id, READ);
    $resourceId = (int) ($_POST['resource'] ?? 0);
    $linked = isset($_POST['link_all']) || $resourceId > 0
        ? OpenCostReport::linkProposals($cluster, isset($_POST['link_all']) ? 0 : $resourceId)
        : 0;
    $message = sprintf(_n('%d namespace linked.', '%d namespaces linked.', $linked, 'finops'), $linked);
    Session::addMessageAfterRedirect(htmlescape($message), false, $linked > 0 ? INFO : WARNING);
    Html::redirect(Menu::url('opencost', ['id' => $id]));
}

Session::checkRight(Menu::RIGHTNAME, READ);
// Droit de lecture du plugin et entité du cluster.
$cluster->check($id, READ);
$summary = null;
foreach (OpenCostCluster::listing() as $row) {
    if ($row['id'] === $id) {
        $summary = $row;
    }
}
$options = OpenCostCluster::options();

Html::header(PageTitle::of('opencost'), '', 'management', Menu::class, Menu::TAB_ALLOCATION);
TemplateRenderer::getInstance()->display('@finops/opencost_costs.html.twig', [
    'tabs'           => Menu::tabs(Menu::TAB_ALLOCATION),
    'cluster'        => $summary,
    'scopes'         => $options['scopes'],
    'report'         => OpenCostReport::month($cluster, (string) ($_GET['month'] ?? '')),
    'page_url'       => Menu::url('opencost'),
    'allocation_url' => Menu::url(Menu::TAB_ALLOCATION),
    'resource_url'   => Menu::url(Menu::TAB_RESOURCES),
    'config_url'     => OpenCostCluster::canUpdate() ? $configUrl : '',
    'can_link'       => Resource::canUpdate(),
    'can_read'       => OpenCostCluster::canLaunchRead(),
]);
Html::footer();
