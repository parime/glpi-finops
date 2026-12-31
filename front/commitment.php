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
use GlpiPlugin\Finops\CommitmentContract;
use GlpiPlugin\Finops\CommitmentReport;
use GlpiPlugin\Finops\Menu;
use GlpiPlugin\Finops\PageTitle;

// Engagements (issue #20), Gestion > FinOps > Optimisation > Engagements. Lecture : droit READ du plugin,
// entités de la session. Contrat proposé : créé sur un clic seulement, avec le droit de créer un contrat dans
// l'entité de l'engagement. CSRF contrôlé par GLPI sur chaque POST.
Session::checkRight(Menu::RIGHTNAME, READ);

$pageUrl = Menu::url(Menu::TAB_COMMITMENTS);
if (isset($_POST['create_contract'])) {
    $entity = (int) ($_POST['entities_id'] ?? -1);
    if (!Session::haveAccessToEntity($entity) || !CommitmentContract::canCreateIn($entity)) {
        throw new AccessDeniedHttpException();
    }
    $result = CommitmentContract::create(
        $entity,
        is_string($_POST['provider'] ?? null) ? $_POST['provider'] : '',
        is_string($_POST['commitment'] ?? null) ? $_POST['commitment'] : ''
    );
    if ($result['id'] === 0) {
        $message = __('No contract created: the end date of this commitment is not known.', 'finops');
        Session::addMessageAfterRedirect(htmlescape($message), false, WARNING);
        Html::redirect($pageUrl);
    }
    if (!$result['created']) {
        $message = __('A contract already exists for this commitment.', 'finops');
        Session::addMessageAfterRedirect(htmlescape($message), false, INFO);
        Html::redirect($pageUrl);
    }
    Html::redirect(Contract::getFormURLWithID($result['id']));
}

$months = CommitmentReport::months();
$month = in_array($_GET['month'] ?? null, $months, true) ? (string) $_GET['month'] : ($months[0] ?? '');
$utilization = $month === '' ? [] : CommitmentReport::utilization($month);
$coverage = $month === '' ? [] : CommitmentReport::coverage($month);

Html::header(PageTitle::of('commitment'), '', 'management', Menu::class, Menu::TAB_OPTIMIZATION);
TemplateRenderer::getInstance()->display('@finops/commitments.html.twig', [
    'tabs'              => Menu::tabs(Menu::TAB_OPTIMIZATION),
    'page_url'          => $pageUrl,
    'optimization_url'  => Menu::url(Menu::TAB_OPTIMIZATION),
    'import_url'        => Session::haveRight(Menu::RIGHTNAME, CREATE) ? Menu::url(Menu::TAB_IMPORT) : '',
    'months'            => $months,
    'month'             => $month,
    'utilization'       => array_slice($utilization, 0, CommitmentReport::MAX_ROWS),
    'utilization_count' => count($utilization),
    'coverage'          => array_slice($coverage, 0, CommitmentReport::MAX_ROWS),
    'coverage_count'    => count($coverage),
    'ends'              => array_slice(CommitmentReport::ends(date('Y-m-d')), 0, CommitmentReport::MAX_ROWS),
    'max_rows'          => CommitmentReport::MAX_ROWS,
    'soon_days'         => CommitmentReport::SOON_DAYS,
]);
Html::footer();
