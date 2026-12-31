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
use GlpiPlugin\Finops\Import\UploadedCsv;
use GlpiPlugin\Finops\Menu;
use GlpiPlugin\Finops\PageTitle;
use GlpiPlugin\Finops\Resource;
use GlpiPlugin\Finops\VirtPlatform;

// Plateformes de virtualisation sur site (issue #10) :
// - ajout, modification, suppression, prix et test depuis l'onglet « Sources de coûts » de la configuration
//   (droit de configuration de GLPI et entité de la plateforme) ;
// - lecture sur clic depuis la page d'import (droit d'import du plugin et entité) ;
// - import d'un inventaire CSV depuis la page d'import (mêmes droits) ;
// - inventaire (GET ?id=) : droit de lecture du plugin et entité ; rattacher une machine à un ordinateur :
//   droit de modifier les ressources et de lire l'ordinateur (Resource::link).
// CSRF contrôlé par GLPI sur chaque POST (jeton sous GLPI 11, en-têtes Origin et Sec-Fetch-Site sous GLPI 12).
Session::checkLoginUser();

$platform = new VirtPlatform();
$id = (int) ($_POST['id'] ?? $_GET['id'] ?? 0);
// Saisie sans les clés « add » et « update » : GLPI garderait sinon le formulaire, secret en clair compris,
// dans la session (saveInput).
$input = array_diff_key($_POST, ['add' => true, 'update' => true]);
$configUrl = ConfigPage::url(ConfigPage::TAB_SOURCES);
$saved = __('Virtualization platform saved.', 'finops');
$configActions = ['add', 'update', 'purge', 'test', 'price_save', 'price_delete'];

/**
 * Résultat d'une lecture ou d'un import : inventaire si elle a réussi, sinon page d'import.
 *
 * @param array<string, mixed> $result
 */
$showResult = static function (array $result) use ($platform): void {
    if ($result['ok']) {
        $complete = $result['unpriced'] + $result['unread'] + $result['frozen'] + $result['rejected'] === 0;
        Session::addMessageAfterRedirect(
            htmlescape(VirtPlatform::summary($result)),
            false,
            $complete ? INFO : WARNING
        );
        Html::redirect(Menu::url('virtualization', ['id' => (int) $platform->getID()]));
    }
    $message = sprintf(
        __('The platform was not read, the inventory and the costs already read are kept: %s', 'finops'),
        $result['message']
    );
    Session::addMessageAfterRedirect(htmlescape($message), false, ERROR);
    Html::redirect(Menu::url(Menu::TAB_IMPORT));
};

if (array_intersect($configActions, array_keys($_POST)) !== []) {
    Session::checkRight('config', UPDATE);
    if (isset($_POST['add'])) {
        $platform->check(-1, CREATE, $input);
        if ($platform->add($input) !== false) {
            Session::addMessageAfterRedirect(htmlescape($saved), false, INFO);
        }
        Html::redirect($configUrl);
    }
    $platform->check($id, isset($_POST['purge']) ? PURGE : UPDATE);
    if (isset($_POST['update'])) {
        $input = ['id' => $id] + $input;
        if (isset($input['entities_id']) && !Session::haveAccessToEntity((int) $input['entities_id'])) {
            unset($input['entities_id']);
        }
        if ($platform->update($input)) {
            Session::addMessageAfterRedirect(htmlescape($saved), false, INFO);
        }
    } elseif (isset($_POST['purge'])) {
        $platform->delete(['id' => $id], true);
        $message = __('Virtualization platform deleted; the costs already read are kept.', 'finops');
        Session::addMessageAfterRedirect(htmlescape($message), false, INFO);
    } elseif (isset($_POST['test'])) {
        $result = $platform->test();
        $message = $result['ok']
            ? sprintf(__('The connection works: %d machines are visible.', 'finops'), $result['vms'])
            : sprintf(__('The connection failed: %s', 'finops'), $result['message']);
        Session::addMessageAfterRedirect(htmlescape($message), false, $result['ok'] ? INFO : ERROR);
    } elseif (isset($_POST['price_save'])) {
        if ($platform->savePrice($input)) {
            Session::addMessageAfterRedirect(htmlescape(__('Prices saved.', 'finops')), false, INFO);
        }
    } else {
        $platform->deletePrice((int) ($_POST['price'] ?? 0));
        Session::addMessageAfterRedirect(htmlescape(__('Prices deleted.', 'finops')), false, INFO);
    }
    Html::redirect($configUrl);
} elseif (isset($_POST['read'])) {
    Session::checkRight(Menu::RIGHTNAME, CREATE);
    $platform->check($id, READ);
    // Une requête par machine : la lecture d'une grande plateforme dépasse le délai habituel d'une page.
    set_time_limit(900);
    $result = $platform->read();
    $showResult($result);
} elseif (isset($_POST['import'])) {
    // Inventaire CSV d'une plateforme (Hyper-V) : droit d'import du plugin et entité, comme la lecture.
    Session::checkRight(Menu::RIGHTNAME, CREATE);
    $platform->check($id, READ);
    $error = UploadedCsv::error($_FILES['vm_file'] ?? null);
    if ($error !== '') {
        Session::addMessageAfterRedirect(htmlescape($error), false, ERROR);
        Html::redirect(Menu::url(Menu::TAB_IMPORT));
    }
    $showResult($platform->importFile(
        (string) $_FILES['vm_file']['tmp_name'],
        basename((string) $_FILES['vm_file']['name'])
    ));
} elseif (isset($_POST['link'])) {
    Session::checkRight(Menu::RIGHTNAME, UPDATE);
    $platform->check($id, READ);
    if (VirtPlatform::linkVm((int) ($_POST['vm'] ?? 0), (int) ($_POST['items_id'] ?? 0))) {
        Session::addMessageAfterRedirect(htmlescape(__('Resource linked to the asset.', 'finops')), false, INFO);
    } else {
        Session::addMessageAfterRedirect(htmlescape(__('Choose an asset you can see.', 'finops')), false, ERROR);
    }
    Html::redirect(Menu::url('virtualization', ['id' => $id]));
}

if ($id <= 0) {
    Html::redirect(Menu::url(Menu::TAB_IMPORT));
}
Session::checkRight(Menu::RIGHTNAME, READ);
// Droit de lecture du plugin et entité de la plateforme.
$platform->check($id, READ);

Html::header(PageTitle::of('virtualization'), '', 'management', Menu::class, Menu::TAB_IMPORT);
TemplateRenderer::getInstance()->display('@finops/virtualization_inventory.html.twig', [
    'tabs'         => Menu::tabs(Menu::TAB_IMPORT),
    'platform'     => $platform->present(),
    'inventory'    => $platform->inventory(),
    'page_url'     => Menu::url('virtualization'),
    'config_url'   => VirtPlatform::canCreate() ? $configUrl : '',
    'resource_url' => Menu::url(Menu::TAB_RESOURCES),
    'can_link'     => Resource::canUpdate(),
    'can_read'     => VirtPlatform::canLaunchRead(),
]);
Html::footer();
