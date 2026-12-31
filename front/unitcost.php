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
use Glpi\Exception\Http\AccessDeniedHttpException;
use GlpiPlugin\Finops\BusinessMetric;
use GlpiPlugin\Finops\Config;
use GlpiPlugin\Finops\CostBudget;
use GlpiPlugin\Finops\Menu;
use GlpiPlugin\Finops\PageTitle;
use GlpiPlugin\Finops\ScopeValues;
use GlpiPlugin\Finops\UnitCostMath;
use GlpiPlugin\Finops\UnitCostMonitor;
use GlpiPlugin\Finops\UnitCostValues;

// Coûts unitaires (issue #167), Gestion > FinOps > Coûts > Coût unitaire. Lecture : droit READ du
// plugin ; créer, modifier, saisir, importer et compter : droit UPDATE ; supprimer : droit PURGE.
// Les valeurs ne se lisent et ne se modifient qu'en voyant toutes les entités de la métrique.
// CSRF contrôlé par GLPI sur chaque POST.
Session::checkRight(Menu::RIGHTNAME, READ);

$pageUrl = Menu::url(Menu::TAB_UNITCOSTS);
$metric = new BusinessMetric();
$id = (int) ($_POST['id'] ?? 0);
$actions = ['add', 'update', 'purge', 'check', 'save_value', 'delete_value', 'import', 'compute'];
$input = array_diff_key($_POST, array_flip($actions));
$back = static function (string $message = '', int $type = INFO) use ($pageUrl, &$id): never {
    if ($message !== '') {
        Session::addMessageAfterRedirect(htmlescape($message), false, $type);
    }
    Html::redirect($pageUrl . ($id > 0 ? '?' . http_build_query(['id' => $id]) : ''));
};
// Métrique à modifier : droit UPDATE, entité accessible et périmètre entièrement visible.
$writable = static function () use ($metric, &$id): void {
    Session::checkRight(Menu::RIGHTNAME, UPDATE);
    $metric->check($id, UPDATE);
    if (!BusinessMetric::covered($metric->fields)) {
        throw new AccessDeniedHttpException();
    }
};

if (isset($_POST['add'])) {
    Session::checkRight(Menu::RIGHTNAME, UPDATE);
    $id = 0;
    if (!Session::haveAccessToEntity((int) ($input['entities_id'] ?? -1))) {
        $message = __('Choose an entity you have access to.', 'finops');
        Session::addMessageAfterRedirect(htmlescape($message), false, ERROR);
        Html::redirect($pageUrl . '?new=1');
    }
    $metric->check(-1, CREATE, $input);
    $newId = $metric->add($input);
    if ($newId === false) {
        Html::redirect($pageUrl . '?new=1');
    }
    $id = (int) $newId;
    $back(__('Metric saved.', 'finops'));
} elseif (isset($_POST['update'])) {
    $writable();
    $input = ['id' => $id] + $input;
    if (isset($input['entities_id']) && !Session::haveAccessToEntity((int) $input['entities_id'])) {
        unset($input['entities_id']);
    }
    $back($metric->update($input) ? __('Metric saved.', 'finops') : '');
} elseif (isset($_POST['purge'])) {
    Session::checkRight(Menu::RIGHTNAME, PURGE);
    $metric->check($id, PURGE);
    if (!BusinessMetric::covered($metric->fields)) {
        throw new AccessDeniedHttpException();
    }
    $metric->delete(['id' => $id], true);
    $id = 0;
    $back(__('Metric deleted with its values and alert history.', 'finops'));
} elseif (isset($_POST['save_value']) || isset($_POST['delete_value']) || isset($_POST['import'])) {
    $writable();
    if ($metric->fields['source'] !== BusinessMetric::SOURCE_MANUAL) {
        $back(__('The values of this metric are counted in GLPI.', 'finops'), ERROR);
    }
    if (isset($_POST['import'])) {
        $file = $_FILES['file'] ?? null;
        if (
            !is_array($file) || ($file['error'] ?? -1) !== UPLOAD_ERR_OK
            || (int) $file['size'] > Config::maxUploadBytes() || !is_uploaded_file((string) $file['tmp_name'])
        ) {
            $back(__('The file could not be read, or it is too large.', 'finops'), ERROR);
        }
        $parsed = UnitCostMath::parseCsv((string) file_get_contents((string) $file['tmp_name']));
        if ($parsed['errors'] !== []) {
            $back(sprintf(
                __('Nothing imported. Wrong lines: %s', 'finops'),
                implode(', ', array_slice($parsed['errors'], 0, 20))
            ), ERROR);
        }
        foreach ($parsed['values'] as $month => $value) {
            UnitCostValues::set($id, (string) $month, $value, UnitCostValues::ORIGIN_CSV);
        }
        $back(sprintf(__('%d monthly values imported.', 'finops'), count($parsed['values'])));
    }
    $month = (string) ($_POST['month'] ?? '');
    if (!UnitCostMath::isMonth($month)) {
        $back(__('Give the month as YYYY-MM.', 'finops'), ERROR);
    }
    if (isset($_POST['delete_value'])) {
        UnitCostValues::delete($id, $month);
        $back(__('Value deleted.', 'finops'));
    }
    $value = UnitCostMath::number((string) ($_POST['value'] ?? ''));
    if ($value === null) {
        $back(__('Give a value of zero or more.', 'finops'), ERROR);
    }
    UnitCostValues::set($id, $month, $value, UnitCostValues::ORIGIN_MANUAL);
    $back(__('Value saved.', 'finops'));
} elseif (isset($_POST['compute'])) {
    $writable();
    $done = UnitCostValues::compute($metric->fields, date('Y-m-d'), UnitCostMath::MONTHS);
    $back(
        $done > 0 ? sprintf(__('%d monthly values counted in GLPI.', 'finops'), $done)
            : __('Nothing could be counted: check the saved search and your rights.', 'finops'),
        $done > 0 ? INFO : WARNING
    );
} elseif (isset($_POST['check'])) {
    Session::checkRight(Menu::RIGHTNAME, UPDATE);
    // Seulement les métriques des entités de la session dont le périmètre est entièrement visible.
    $ids = array_column(
        array_filter(BusinessMetric::listing(), static fn (array $m): bool => !$m['restricted']),
        'id'
    );
    $result = UnitCostMonitor::check(['id' => $ids ?: [0]]);
    $id = 0;
    $back(sprintf(__('%1$d metrics checked, %2$d new alerts', 'finops'), $result['checked'], $result['alerts']));
}

$selected = null;
$history = [];
if (isset($_GET['id'])) {
    // Métrique d'une autre entité : refusée.
    $metric->check((int) $_GET['id'], READ);
    $selected = BusinessMetric::present($metric->fields);
    $history = $selected['restricted'] ? [] : UnitCostMonitor::history($selected['id']);
}
$config = Config::load();

Html::header(PageTitle::of('unitcost'), '', 'management', Menu::class, Menu::TAB_UNITCOSTS);
TemplateRenderer::getInstance()->display('@finops/unitcosts.html.twig', [
    'tabs'       => Menu::tabs(Menu::TAB_OVERVIEW),
    'page_url'   => $pageUrl,
    'rows'       => BusinessMetric::listing(),
    'selected'   => $selected,
    'history'    => $history,
    'creating'   => $selected === null && !empty($_GET['new']) && BusinessMetric::canCreate(),
    'can_manage' => BusinessMetric::canCreate(),
    'can_purge'  => BusinessMetric::canPurge(),
    'sources'    => BusinessMetric::sources(),
    'scopes'     => CostBudget::scopes(),
    'levels'     => BusinessMetric::levels(),
    'defaults'   => [
        'currency' => $config['default_currency'],
        'increase' => (int) $config['unitcost_increase'],
        'cost_center_tag' => $config['cost_center_tag'],
    ],
    'entity'     => (int) Session::getActiveEntity(),
    // Valeurs proposées dans le formulaire, lu seulement par qui peut l'ouvrir.
    'known'      => BusinessMetric::canCreate() && ($selected !== null || !empty($_GET['new']))
        ? ScopeValues::known()
        : [],
]);
Html::footer();
