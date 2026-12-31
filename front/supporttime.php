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
use GlpiPlugin\Finops\Config;
use GlpiPlugin\Finops\ConfigPage;
use GlpiPlugin\Finops\Menu;
use GlpiPlugin\Finops\PageTitle;
use GlpiPlugin\Finops\SupportCredits;
use GlpiPlugin\Finops\SupportFees;
use GlpiPlugin\Finops\SupportPdf;
use GlpiPlugin\Finops\SupportStatement;

// Relevé mensuel du temps passé par client (issue #166), Gestion > FinOps > Coûts > Coûts du support >
// Temps passé par client. Lecture seule : droit READ du plugin, entité de la session, puis droits de
// GLPI sur les tickets et leurs tâches (SupportAccess). Clôture : front/supporttime.form.php.
Session::checkRight(Menu::RIGHTNAME, READ);

$filters = SupportStatement::filters($_GET, (int) Session::getActiveEntity());
$statement = SupportStatement::build($filters['entity'], $filters['recursive'], $filters['month']);
if ($statement === null) {
    throw new AccessDeniedHttpException();
}

Html::header(PageTitle::of('supporttime'), '', 'management', Menu::class, Menu::TAB_SUPPORT_TIME);
TemplateRenderer::getInstance()->display('@finops/supporttime.html.twig', [
    'tabs'          => Menu::tabs(Menu::TAB_OVERVIEW),
    'page_url'      => Menu::url(Menu::TAB_SUPPORT_TIME),
    'costs_url'     => Menu::url(Menu::TAB_SUPPORT),
    'time_url'      => Menu::url(Menu::TAB_SUPPORT_TIME),
    'uncovered_url' => Menu::url(Menu::TAB_SUPPORT_UNCOVERED),
    'export_url'    => Menu::url('supporttime.export'),
    'form_url'      => Menu::url('supporttime.form'),
    'filters'       => $filters,
    'statement'     => $statement,
    'credits'       => SupportCredits::rows($statement['open'], $statement['closed'], $filters['month']),
    'entities'      => SupportStatement::names($statement),
    'fee_types'     => SupportFees::types(),
    'currency'      => Config::defaultCurrency(),
    'pdf_refusal'   => SupportPdf::refusal($statement),
    'statuses'      => SupportStatement::statuses(),
    'max_lines'     => SupportStatement::MAX_LINES,
    'can_manage'    => (bool) Session::haveRight(Menu::RIGHTNAME, UPDATE),
    'can_reopen'    => (bool) Session::haveRight(Menu::RIGHTNAME, PURGE),
    'close_refusal' => SupportStatement::closeRefusal($filters['month']),
    'config_url'    => Session::haveRight('config', UPDATE) ? ConfigPage::url(ConfigPage::TAB_SUPPORT) : '',
]);
Html::footer();
