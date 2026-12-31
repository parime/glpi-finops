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
use Glpi\Exception\Http\NotFoundHttpException;
use GlpiPlugin\Finops\CostView;
use GlpiPlugin\Finops\CostViewAccess;
use GlpiPlugin\Finops\CostViewRecipients;
use GlpiPlugin\Finops\CostViewReport;
use GlpiPlugin\Finops\CostViewSender;
use GlpiPlugin\Finops\Menu;
use GlpiPlugin\Finops\PageTitle;

// Vues de coûts enregistrées (issue #169), Gestion > FinOps > Coûts > Vues enregistrées. Lecture du
// plugin : ses vues personnelles ; partage et envoi à d'autres : droit UPDATE. Chaque vue est contrôlée
// par CostView (auteur, groupe, destinataire). CSRF contrôlé par GLPI sur chaque POST.
Session::checkRight(Menu::RIGHTNAME, READ);

$pageUrl = Menu::url(Menu::TAB_VIEWS);
$view = new CostView();
$id = (int) ($_POST['id'] ?? 0);
// Vue existante et droit vérifié : pour GLPI, l'identifiant 0 est un nouvel objet, que check() accepterait.
$load = static function (int $id, int $right) use ($view): void {
    if ($id <= 0) {
        throw new NotFoundHttpException();
    }
    $view->check($id, $right);
};
$back = static function (string $message, int $type = INFO, string $query = '') use ($pageUrl): never {
    if ($message !== '') {
        Session::addMessageAfterRedirect(htmlescape($message), false, $type);
    }
    Html::redirect($pageUrl . $query);
};

if (isset($_POST['add'])) {
    $input = array_diff_key($_POST, ['add' => true, 'id' => true]);
    $view->check(-1, CREATE, $input);
    $newId = $view->add($input);
    if ($newId === false) {
        $back('', INFO, '?new=1');
    }
    $back(__('View saved.', 'finops'), INFO, '?id=' . (int) $newId);
} elseif (isset($_POST['update'])) {
    $load($id, UPDATE);
    $saved = $view->update(['id' => $id] + array_diff_key($_POST, ['update' => true]));
    $back($saved ? __('View saved.', 'finops') : '', INFO, '?id=' . $id);
} elseif (isset($_POST['purge'])) {
    $load($id, PURGE);
    $view->delete(['id' => $id], true);
    $back(__('View deleted.', 'finops'));
} elseif (isset($_POST['add_me']) || isset($_POST['add_user']) || isset($_POST['add_group'])) {
    $load($id, UPDATE);
    $added = match (true) {
        isset($_POST['add_me'])   => CostViewRecipients::add($view, User::class, (int) Session::getLoginUserID()),
        isset($_POST['add_user']) => CostViewRecipients::add($view, User::class, (int) ($_POST['users_id'] ?? 0)),
        default                   => CostViewRecipients::add($view, Group::class, (int) ($_POST['groups_id'] ?? 0)),
    };
    $back(
        $added
            ? __('Recipient added.', 'finops')
            : __('Not added: choose a group, or a person with the right to read these costs.', 'finops'),
        $added ? INFO : ERROR,
        '?id=' . $id
    );
} elseif (isset($_POST['remove_recipient'])) {
    $load($id, UPDATE);
    CostViewRecipients::remove($id, (int) $_POST['remove_recipient']);
    $back(__('Recipient removed.', 'finops'), INFO, '?id=' . $id);
}

$selected = null;
$report = null;
$editable = false;
if (isset($_GET['id'])) {
    // Vue personnelle d'une autre personne ou vue d'une autre entité : refusée.
    $load((int) $_GET['id'], READ);
    $selected = CostView::present($view->fields);
    $report = CostViewReport::build($view->fields, CostViewAccess::forSession($view->fields));
    $editable = $view->can((int) $_GET['id'], UPDATE);
}

Html::header(PageTitle::of('costview'), '', 'management', Menu::class, Menu::TAB_VIEWS);
TemplateRenderer::getInstance()->display('@finops/costviews.html.twig', [
    'tabs'        => Menu::tabs(Menu::TAB_OVERVIEW),
    'page_url'    => $pageUrl,
    'export_url'  => Menu::url('costview.export'),
    'rows'        => CostView::listing(),
    'selected'    => $selected,
    'report'      => $report,
    'editable'    => $editable,
    'creating'    => $selected === null && !empty($_GET['new']),
    'can_share'   => CostView::canShare(),
    'recipients'  => $editable ? CostViewRecipients::listing($view->fields) : [],
    'history'     => $editable ? CostViewSender::history((int) $view->getID()) : [],
    'statuses'    => CostViewSender::statuses(),
    'sending_on'  => CostView::sendingIsOn() && CostViewSender::notificationsAreOn(),
    'entity'      => (int) Session::getActiveEntity(),
    'choices'     => $editable || !empty($_GET['new']) ? CostViewReport::choices() : [],
    'groupings'   => CostView::groupings(),
    'periods'     => CostView::periods(),
    'frequencies' => CostView::frequencies(),
]);
Html::footer();
