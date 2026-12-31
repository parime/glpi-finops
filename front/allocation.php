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
use GlpiPlugin\Finops\Allocation;
use GlpiPlugin\Finops\AllocationMath;
use GlpiPlugin\Finops\ChargebackRule;
use GlpiPlugin\Finops\ClosedMonth;
use GlpiPlugin\Finops\Config;
use GlpiPlugin\Finops\ConfigPage;
use GlpiPlugin\Finops\Menu;
use GlpiPlugin\Finops\OpenCostCluster;
use GlpiPlugin\Finops\PageTitle;
use GlpiPlugin\Finops\SupportCost;
use GlpiPlugin\Finops\TimeCreditCosts;
use GlpiPlugin\Finops\VirtualTag;

// Showback et chargeback (issue #7), Gestion > FinOps > Répartition. Lecture et export CSV : droit
// READ du plugin, coûts des entités de la session seulement ; créer et modifier une règle de
// refacturation : droit UPDATE et entité de la règle ; supprimer : droit PURGE. Rien n'est écrit en
// comptabilité. CSRF contrôlé par GLPI sur chaque POST.
Session::checkRight(Menu::RIGHTNAME, READ);

$pageUrl = Menu::url(Menu::TAB_ALLOCATION);
$rule = new ChargebackRule();
$id = (int) ($_POST['id'] ?? 0);
$input = array_diff_key($_POST, ['add' => true, 'update' => true, 'purge' => true]);

if (isset($_POST['add'])) {
    Session::checkRight(Menu::RIGHTNAME, UPDATE);
    // Entité de la nouvelle règle : une entité de la session seulement.
    if (!Session::haveAccessToEntity((int) ($input['entities_id'] ?? -1))) {
        $message = __('Choose an entity you have access to.', 'finops');
        Session::addMessageAfterRedirect(htmlescape($message), false, ERROR);
        Html::redirect($pageUrl . '?new=1');
    }
    $rule->check(-1, CREATE, $input);
    $newId = $rule->add($input);
    if ($newId !== false) {
        Session::addMessageAfterRedirect(htmlescape(__('Chargeback rule saved.', 'finops')), false, INFO);
        Html::redirect($pageUrl . '?' . http_build_query(['rule' => $newId]));
    }
    Html::redirect($pageUrl . '?new=1');
} elseif (isset($_POST['update'])) {
    Session::checkRight(Menu::RIGHTNAME, UPDATE);
    $rule->check($id, UPDATE);
    $input = ['id' => $id] + $input;
    if (isset($input['entities_id']) && !Session::haveAccessToEntity((int) $input['entities_id'])) {
        unset($input['entities_id']);
    }
    if ($rule->update($input)) {
        Session::addMessageAfterRedirect(htmlescape(__('Chargeback rule saved.', 'finops')), false, INFO);
    }
    Html::redirect($pageUrl . '?' . http_build_query(['rule' => $id]));
} elseif (isset($_POST['purge'])) {
    Session::checkRight(Menu::RIGHTNAME, PURGE);
    $rule->check($id, PURGE);
    $rule->delete(['id' => $id], true);
    Session::addMessageAfterRedirect(htmlescape(__('Chargeback rule deleted.', 'finops')), false, INFO);
    Html::redirect($pageUrl);
}

// Période (mois de début et de fin) et axe du showback.
$period = Allocation::period($_GET);
$dimension = (string) ($_GET['dimension'] ?? AllocationMath::DIMENSION_COST_CENTER);
if (!in_array($dimension, AllocationMath::DIMENSIONS, true)) {
    $dimension = AllocationMath::DIMENSION_COST_CENTER;
}
$tagKey = mb_substr(trim((string) ($_GET['tag_key'] ?? '')), 0, 100);
$config = Config::load();

// Règle choisie (relevé de chargeback) : règle d'une autre entité refusée.
$selected = null;
$chargeback = [];
if (isset($_GET['rule'])) {
    $rule->check((int) $_GET['rule'], READ);
    $selected = ChargebackRule::present($rule->fields);
    $chargeback = Allocation::chargeback($rule->fields, $period['from'], $period['to']);
}
// Coûts du support (issue #166) : ajoutés au showback sur demande, par entité ou centre de coût.
$support = !empty($_GET['support']) && in_array($dimension, SupportCost::SHOWBACK_DIMENSIONS, true);
$showback = Allocation::showback(
    $period['from'],
    $period['to'],
    $dimension,
    $tagKey,
    $support ? SupportCost::showbackLines($period['from'], $period['to']) : []
);

// Export CSV du relevé affiché : showback, ou chargeback de la règle choisie.
$export = (string) ($_GET['export'] ?? '');
if ($export === 'showback' || ($export === 'chargeback' && $selected !== null)) {
    $isChargeback = $export === 'chargeback';
    $context = [
        __('Report', 'finops') => $isChargeback ? __('Chargeback', 'finops') : __('Showback', 'finops'),
        __('Period', 'finops') => $period['from'] . ' / ' . $period['to'],
        __('Allocated by', 'finops') => $isChargeback
            ? $selected['dimension_label'] . ($selected['tag_key'] !== '' ? ' (' . $selected['tag_key'] . ')' : '')
            : ChargebackRule::dimensions()[$dimension]
                . ($dimension === AllocationMath::DIMENSION_TAG ? ' (' . $tagKey . ')' : ''),
    ];
    if ($support && !$isChargeback) {
        $context[__('Support costs', 'finops')] = __('Included', 'finops');
    }
    if ($isChargeback) {
        $context[__('Chargeback rule', 'finops')] = $selected['name'];
        $context[__('Shared costs', 'finops')] = $selected['shared_label']
            . ($selected['shared_value'] !== '' ? ' ' . $selected['shared_value'] : '');
        $context[__('Allocation key', 'finops')] = $selected['method_label'];
    }
    $filename = sprintf('finops-%s-%s-%s.csv', $export, $period['from'], $period['to']);
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('X-Content-Type-Options: nosniff');
    echo Allocation::csv($isChargeback ? $chargeback : $showback, $isChargeback, $context);

    return;
}

$query = ['from' => $period['from'], 'to' => $period['to'], 'dimension' => $dimension, 'tag_key' => $tagKey];
if ($support) {
    $query['support'] = 1;
}
Html::header(PageTitle::of('allocation'), '', 'management', Menu::class, Menu::TAB_ALLOCATION);
TemplateRenderer::getInstance()->display('@finops/allocation.html.twig', [
    'tabs'        => Menu::tabs(Menu::TAB_ALLOCATION),
    'page_url'    => $pageUrl,
    'period'      => $period,
    'dimension'   => $dimension,
    'tag_key'     => $tagKey,
    'query'       => $query,
    'support'     => $support,
    'credit_costs' => TimeCreditCosts::isEnabled(),
    'showback'    => $showback,
    'rules'       => ChargebackRule::listing(),
    // Étiquettes virtuelles (issue #168) : sous-page, et noms proposés pour l'axe « étiquette ».
    'virtual_url' => Menu::url(Menu::TAB_VIRTUAL_TAGS),
    'virtual_tags' => array_values(array_unique(array_column(VirtualTag::listing(), 'name'))),
    // Clusters Kubernetes (issue #131) : page de chaque cluster.
    'clusters'    => OpenCostCluster::listing(),
    'cluster_url' => Menu::url('opencost'),
    'selected'    => $selected,
    'chargeback'  => $chargeback,
    'creating'    => $selected === null && !empty($_GET['new']) && ChargebackRule::canCreate(),
    'can_manage'  => ChargebackRule::canCreate(),
    'can_purge'   => ChargebackRule::canPurge(),
    'dimensions'  => ChargebackRule::dimensions(),
    'methods'     => ChargebackRule::methods(),
    'shared_scopes' => ChargebackRule::sharedScopes(),
    'defaults'    => [
        'method'          => $config['allocation_method'],
        'cost_center_tag' => $config['cost_center_tag'],
    ],
    'entity'      => (int) Session::getActiveEntity(),
    'import_url'  => Session::haveRight(Menu::RIGHTNAME, CREATE) ? Menu::url(Menu::TAB_IMPORT) : '',
    // Export comptable (issue #22) : formulaire (droit UPDATE), journal et mois clos des entités de
    // la session ; rouvrir un mois : droit PURGE.
    'accounting'  => [
        'url'        => Menu::url('accountingexport'),
        'month'      => $period['to'],
        'in_progress' => date('Y-m'),
        'can_export' => AccountingExport::canCreate(),
        'can_reopen' => AccountingExport::canReopen(),
        'format'     => AccountingExport::formatLabel(implode('|', Config::csvSettings())),
        'config_url' => Session::haveRight('config', UPDATE) ? ConfigPage::url() : '',
        'journal'    => AccountingExport::journal(),
        'closed'     => ClosedMonth::listing(),
    ],
]);
Html::footer();
