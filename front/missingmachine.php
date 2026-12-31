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
use GlpiPlugin\Finops\Menu;
use GlpiPlugin\Finops\MissingMachines;
use GlpiPlugin\Finops\PageTitle;

// Machines virtuelles facturées absentes du parc (issue #261), sous-page de Gestion > FinOps > Ressources.
// Lecture : droit READ du plugin, entités de la session. Créer : droit UPDATE du plugin et droit de créer un
// ordinateur, revérifiés pour chaque machine. CSRF contrôlé par GLPI sur chaque POST.
Session::checkRight(Menu::RIGHTNAME, READ);

$pageUrl = Menu::url('missingmachine');

if (isset($_POST['create'])) {
    Session::checkRight(Menu::RIGHTNAME, UPDATE);
    Session::checkRight(Computer::$rightname, CREATE);
    $result = MissingMachines::create(
        is_array($_POST['machines'] ?? null) ? $_POST['machines'] : [],
        (int) ($_POST['states_id'] ?? 0),
        (int) ($_POST['computertypes_id'] ?? 0)
    );
    if ($result['created'] > 0) {
        Session::addMessageAfterRedirect(htmlescape(sprintf(
            __('Computers created in GLPI and linked to their costs: %d.', 'finops'),
            $result['created']
        )), false, INFO);
    }
    if ($result['skipped'] > 0) {
        Session::addMessageAfterRedirect(htmlescape(sprintf(
            __('Machines left aside: %d. They are already linked, look like an existing asset, or are outside '
                . 'your rights.', 'finops'),
            $result['skipped']
        )), false, WARNING);
    }
    if ($result['created'] + $result['skipped'] === 0) {
        Session::addMessageAfterRedirect(htmlescape(__('Check at least one machine.', 'finops')), false, WARNING);
    }
    Html::redirect($pageUrl);
}

Html::header(PageTitle::of('missingmachine'), '', 'management', Menu::class, Menu::TAB_RESOURCES);
TemplateRenderer::getInstance()->display('@finops/missingmachines.html.twig', MissingMachines::listing() + [
    'tabs'          => Menu::tabs(Menu::TAB_RESOURCES),
    'page_url'      => $pageUrl,
    'resources_url' => Menu::url(Menu::TAB_RESOURCES),
    'recent_days'   => MissingMachines::RECENT_DAYS,
    'can_create'    => MissingMachines::canCreate(),
    'entity'        => (int) Session::getActiveEntity(),
]);
Html::footer();
