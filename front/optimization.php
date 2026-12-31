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
use GlpiPlugin\Finops\Menu;
use GlpiPlugin\Finops\PageTitle;
use GlpiPlugin\Finops\Resource;
use GlpiPlugin\Finops\Underused;
use GlpiPlugin\Finops\UnderusedMath;
use GlpiPlugin\Finops\UnderusedReview;
use GlpiPlugin\Finops\UnderusedTicket;

// Ressources sous-utilisées (issue #8), Gestion > FinOps > Optimisation. Lecture : droit READ du
// plugin, ressources des entités de la session seulement ; ticket proposé : lecture de la ressource
// et droit de créer un ticket ; marquage « justifiée » : droit UPDATE du plugin et entité de la
// ressource. Aucune ressource n'est arrêtée ni supprimée. CSRF contrôlé par GLPI sur chaque
// POST.
Session::checkRight(Menu::RIGHTNAME, READ);

$pageUrl = Menu::url(Menu::TAB_OPTIMIZATION);
$resourceId = (int) ($_POST['id'] ?? 0);
$detection = (string) ($_POST['detection'] ?? '');
$back = $pageUrl . (isset($_POST['view']) && $_POST['view'] === Underused::STATUS_JUSTIFIED ? '?view=justified' : '');

if (isset($_POST['create_ticket'])) {
    // Ticket proposé : créé seulement sur ce clic, prérempli, puis ouvert pour être complété ; un
    // ticket encore ouvert pour la même ressource et le même constat est réutilisé.
    (new Resource())->check($resourceId, READ);
    Session::checkRight(Ticket::$rightname, CREATE);
    $result = UnderusedTicket::propose($resourceId);
    if ($result['id'] > 0) {
        if (!$result['created']) {
            Session::addMessageAfterRedirect(
                htmlescape(__('An open ticket already exists for this resource and this finding.', 'finops')),
                false,
                INFO
            );
        }
        Html::redirect(Ticket::getFormURLWithID($result['id']));
    }
    Session::addMessageAfterRedirect(htmlescape($result['error']), false, WARNING);
    Html::redirect($back);
} elseif (isset($_POST['justify'])) {
    Session::checkRight(Menu::RIGHTNAME, UPDATE);
    (new Resource())->check($resourceId, UPDATE);
    $error = UnderusedReview::justify(
        $resourceId,
        $detection,
        (string) ($_POST['comment'] ?? ''),
        (string) ($_POST['review_date'] ?? '')
    );
    Session::addMessageAfterRedirect(
        htmlescape($error === '' ? __('Finding marked as justified until its review date.', 'finops') : $error),
        false,
        $error === '' ? INFO : WARNING
    );
    Html::redirect($back);
} elseif (isset($_POST['reopen'])) {
    Session::checkRight(Menu::RIGHTNAME, UPDATE);
    (new Resource())->check($resourceId, UPDATE);
    if (UnderusedReview::reopen($resourceId, $detection)) {
        $message = __('Justification removed: the finding is to review again.', 'finops');
        Session::addMessageAfterRedirect(htmlescape($message), false, INFO);
    }
    Html::redirect($back);
}

$view = (string) ($_GET['view'] ?? '') === Underused::STATUS_JUSTIFIED
    ? Underused::STATUS_JUSTIFIED
    : Underused::STATUS_OPEN;
$filter = (string) ($_GET['detection'] ?? '');
if (!in_array($filter, UnderusedMath::DETECTIONS, true)) {
    $filter = '';
}
$scan = Underused::scan();
$rows = Underused::filter($scan['findings'], $view, $filter);

Html::header(PageTitle::of('optimization'), '', 'management', Menu::class, Menu::TAB_OPTIMIZATION);
TemplateRenderer::getInstance()->display('@finops/optimization.html.twig', [
    'tabs'            => Menu::tabs(Menu::TAB_OPTIMIZATION),
    'm365_url'        => Menu::url(Menu::TAB_M365),
    'm365_savings'    => M365License::summary(M365License::listing())['savings'],
    'commitments_url' => Menu::url(Menu::TAB_COMMITMENTS),
    'recommendations_url' => Menu::url(Menu::TAB_RECOMMENDATIONS),
    'page_url'        => $pageUrl,
    'view'            => $view,
    'filter'          => $filter,
    'rows'            => array_slice($rows, 0, Underused::MAX_ROWS),
    'total_rows'      => count($rows),
    'max_rows'        => Underused::MAX_ROWS,
    'summary'         => Underused::summary($scan['findings']),
    'coverage'        => $scan['coverage'],
    'evaluated'       => $scan['evaluated'],
    'settings'        => $scan['settings'],
    'detections'      => Underused::detections(),
    'signal_of'       => UnderusedMath::SIGNAL_OF,
    'signals'         => Underused::signalLabels(),
    'not_measurable'  => Underused::notMeasurable(),
    'recent_days'     => UnderusedMath::RECENT_DAYS,
    'can_ticket'      => UnderusedTicket::canPropose(),
    'can_justify'     => Resource::canUpdate(),
    'review_default'  => UnderusedReview::defaultReviewDate(),
    'tomorrow'        => date('Y-m-d', strtotime('+1 day')),
    'config_url'      => Session::haveRight('config', UPDATE) ? ConfigPage::url() : '',
    'import_url'      => Session::haveRight(Menu::RIGHTNAME, CREATE) ? Menu::url(Menu::TAB_IMPORT) : '',
]);
Html::footer();
