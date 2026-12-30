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
use GlpiPlugin\Finops\AwsAccount;
use GlpiPlugin\Finops\AzureSubscription;
use GlpiPlugin\Finops\ConfigPage;
use GlpiPlugin\Finops\M365Savings;
use GlpiPlugin\Finops\Menu;
use GlpiPlugin\Finops\ProviderRecommendation;
use GlpiPlugin\Finops\RecommendationMath;

// Recommandations d'économies des fournisseurs (issue #132), Gestion > FinOps > Optimisation >
// Recommandations des fournisseurs. Lecture : droit READ du plugin, entités de la session ;
// lecture chez le fournisseur : droit d'import du plugin et entité du compte ; statut : droit
// UPDATE du plugin et entité de la recommandation ; ticket proposé : lecture de la recommandation
// et droit de créer un ticket. Rien n'est appliqué chez le fournisseur. CSRF contrôlé par GLPI sur
// chaque POST.
Session::checkRight(Menu::RIGHTNAME, READ);

$pageUrl = Menu::url(Menu::TAB_RECOMMENDATIONS);
$id = (int) ($_POST['id'] ?? 0);
$view = (string) ($_POST['view'] ?? $_GET['view'] ?? '');
if (!in_array($view, RecommendationMath::STATES, true)) {
    $view = RecommendationMath::STATUS_REVIEW;
}
$back = $pageUrl . '?' . http_build_query(['view' => $view]);

if (isset($_POST['read'])) {
    Session::checkRight(Menu::RIGHTNAME, CREATE);
    $source = (string) ($_POST['source'] ?? '');
    $item = $source === ProviderRecommendation::SOURCE_AWS ? new AwsAccount() : new AzureSubscription();
    $item->check($id, READ);
    if (empty($item->fields['read_recommendations'])) {
        Session::addMessageAfterRedirect(
            htmlescape(__('Reading the recommendations is not enabled for this account.', 'finops')),
            false,
            WARNING
        );
        Html::redirect($back);
    }
    $result = $item instanceof AwsAccount
        ? ProviderRecommendation::readAws($item)
        : ProviderRecommendation::readAzure($item);
    Session::addMessageAfterRedirect(
        htmlescape($result['ok']
            ? ProviderRecommendation::readSummary($result)
            : sprintf(__('Reading the recommendations failed: %s', 'finops'), $result['message'])),
        false,
        $result['ok'] ? INFO : ERROR
    );
    Html::redirect($back);
} elseif (isset($_POST['set_status'])) {
    Session::checkRight(Menu::RIGHTNAME, UPDATE);
    (new ProviderRecommendation())->check($id, UPDATE);
    $error = ProviderRecommendation::setStatus(
        $id,
        (string) ($_POST['status'] ?? ''),
        (string) ($_POST['reason'] ?? '')
    );
    Session::addMessageAfterRedirect(
        htmlescape($error === '' ? __('Recommendation status saved.', 'finops') : $error),
        false,
        $error === '' ? INFO : WARNING
    );
    Html::redirect($back);
} elseif (isset($_POST['create_ticket'])) {
    // Ticket proposé : créé seulement sur ce clic, prérempli, puis ouvert pour être complété.
    (new ProviderRecommendation())->check($id, READ);
    Session::checkRight(Ticket::$rightname, CREATE);
    $result = ProviderRecommendation::proposeTicket($id);
    if ($result['id'] > 0) {
        if (!$result['created']) {
            Session::addMessageAfterRedirect(
                htmlescape(__('A ticket already exists for this recommendation.', 'finops')),
                false,
                INFO
            );
        }
        Html::redirect(Ticket::getFormURLWithID($result['id']));
    }
    Session::addMessageAfterRedirect(htmlescape($result['error']), false, WARNING);
    Html::redirect($back);
}

$provider = (string) ($_GET['provider'] ?? '');
if (!in_array($provider, ['aws', 'azure', M365Savings::PROVIDER], true)) {
    $provider = '';
}
$rows = ProviderRecommendation::listing($view, $provider);

Html::header(Menu::getTypeName(), '', 'management', Menu::class, Menu::TAB_OPTIMIZATION);
TemplateRenderer::getInstance()->display('@finops/recommendations.html.twig', [
    'tabs'             => Menu::tabs(Menu::TAB_OPTIMIZATION),
    'page_url'         => $pageUrl,
    'optimization_url' => Menu::url(Menu::TAB_OPTIMIZATION),
    'm365_url'         => Menu::url(Menu::TAB_M365),
    'view'             => $view,
    'provider'         => $provider,
    'rows'             => array_slice($rows, 0, ProviderRecommendation::MAX_ROWS),
    'total_rows'       => count($rows),
    'max_rows'         => ProviderRecommendation::MAX_ROWS,
    'summary'          => ProviderRecommendation::summary(),
    'states'           => ProviderRecommendation::states(),
    'sources'          => ProviderRecommendation::sources(),
    'can_read'         => ProviderRecommendation::canLaunchRead(),
    'can_update'       => ProviderRecommendation::canUpdate(),
    'can_ticket'       => ProviderRecommendation::canPropose(),
    'config_url'       => Session::haveRight('config', UPDATE) ? ConfigPage::url(ConfigPage::TAB_SOURCES) : '',
]);
Html::footer();
