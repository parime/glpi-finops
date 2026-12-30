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

use GlpiPlugin\Finops\ConfigPage;
use GlpiPlugin\Finops\GcpAccount;
use GlpiPlugin\Finops\Menu;

// Exports de facturation Google Cloud (issue #5), formulaires seulement : ajout, modification, suppression
// et test depuis l'onglet « Sources de coûts » de la configuration (droit de configuration de GLPI et entité
// de la connexion) ; estimation du volume puis lecture depuis la page d'import (droit d'import du plugin et
// entité de la connexion). CSRF contrôlé par GLPI sur chaque POST.
Session::checkLoginUser();

$account = new GcpAccount();
$id = (int) ($_POST['id'] ?? 0);
// Saisie sans les clés « add » et « update » : GLPI garderait sinon le formulaire, clé en clair
// comprise, dans la session (saveInput).
$input = array_diff_key($_POST, ['add' => true, 'update' => true]);
$configUrl = ConfigPage::url(ConfigPage::TAB_SOURCES);

if (isset($_POST['add'])) {
    Session::checkRight('config', UPDATE);
    $account->check(-1, CREATE, $input);
    if ($account->add($input) !== false) {
        Session::addMessageAfterRedirect(htmlescape(__('Google Cloud connection saved.', 'finops')), false, INFO);
    }
    Html::redirect($configUrl);
} elseif (isset($_POST['update'])) {
    Session::checkRight('config', UPDATE);
    $account->check($id, UPDATE);
    $input = ['id' => $id] + $input;
    if (isset($input['entities_id']) && !Session::haveAccessToEntity((int) $input['entities_id'])) {
        unset($input['entities_id']);
    }
    if ($account->update($input)) {
        Session::addMessageAfterRedirect(htmlescape(__('Google Cloud connection saved.', 'finops')), false, INFO);
    }
    Html::redirect($configUrl);
} elseif (isset($_POST['purge'])) {
    Session::checkRight('config', UPDATE);
    $account->check($id, PURGE);
    $account->delete(['id' => $id], true);
    $message = __('Google Cloud connection deleted; the costs already read are kept.', 'finops');
    Session::addMessageAfterRedirect(htmlescape($message), false, INFO);
    Html::redirect($configUrl);
} elseif (isset($_POST['test'])) {
    Session::checkRight('config', UPDATE);
    $account->check($id, UPDATE);
    $result = $account->estimate();
    if ($result['ok']) {
        $message = sprintf(__('Connection to Google Cloud works. %s', 'finops'), GcpAccount::estimateSummary($result));
        Session::addMessageAfterRedirect(htmlescape($message), false, $result['over'] ? WARNING : INFO);
    } else {
        $message = sprintf(__('Connection to Google Cloud failed: %s', 'finops'), $result['message']);
        Session::addMessageAfterRedirect(htmlescape($message), false, ERROR);
    }
    Html::redirect($configUrl);
} elseif (isset($_POST['estimate'])) {
    Session::checkRight(Menu::RIGHTNAME, CREATE);
    $account->check($id, READ);
    $result = $account->estimate();
    if ($result['ok']) {
        $message = GcpAccount::estimateSummary($result);
        Session::addMessageAfterRedirect(htmlescape($message), false, $result['over'] ? WARNING : INFO);
    } else {
        $message = sprintf(__('Google Cloud estimate failed: %s', 'finops'), $result['message']);
        Session::addMessageAfterRedirect(htmlescape($message), false, ERROR);
    }
} elseif (isset($_POST['read'])) {
    Session::checkRight(Menu::RIGHTNAME, CREATE);
    $account->check($id, READ);
    if ($account->fields['estimated_bytes'] === null) {
        // Requête facturée au volume lu : l'estimation, gratuite, est toujours vue avant.
        $message = __('Estimate the volume first: a BigQuery query is billed by the volume it reads.', 'finops');
        Session::addMessageAfterRedirect(htmlescape($message), false, WARNING);
        Html::redirect(Menu::url(Menu::TAB_IMPORT));
    }
    $result = $account->readCosts();
    if ($result['ok']) {
        Session::addMessageAfterRedirect(htmlescape(GcpAccount::readSummary($result)), false, INFO);
        Html::redirect(Menu::url(Menu::TAB_OVERVIEW));
    }
    $message = sprintf(
        __('Google Cloud read failed, the costs already read are kept: %s', 'finops'),
        $result['message']
    );
    Session::addMessageAfterRedirect(htmlescape($message), false, ERROR);
}

Html::redirect(Menu::url(Menu::TAB_IMPORT));
