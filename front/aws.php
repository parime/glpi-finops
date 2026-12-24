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

use GlpiPlugin\Finops\AwsAccount;
use GlpiPlugin\Finops\ConfigPage;
use GlpiPlugin\Finops\Menu;

// Comptes AWS lus par Cost Explorer (issue #3), formulaires seulement : ajout, modification,
// suppression et test de connexion depuis l'onglet « Sources de coûts » de la configuration (droit
// de configuration de GLPI et entité du compte) ; lecture des coûts depuis la page d'import (droit
// d'import du plugin et entité du compte). Jeton CSRF vérifié par GLPI sur chaque POST
// (csrf_compliant).
Session::checkLoginUser();

$account = new AwsAccount();
$id = (int) ($_POST['id'] ?? 0);
// Saisie sans les clés « add » et « update » : GLPI garderait sinon le formulaire, clés d'accès en
// clair comprises, dans la session (saveInput).
$input = array_diff_key($_POST, ['add' => true, 'update' => true]);
$configUrl = ConfigPage::url(ConfigPage::TAB_SOURCES);

if (isset($_POST['add'])) {
    Session::checkRight('config', UPDATE);
    $account->check(-1, CREATE, $input);
    if ($account->add($input) !== false) {
        Session::addMessageAfterRedirect(htmlescape(__('AWS account saved.', 'finops')), false, INFO);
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
        Session::addMessageAfterRedirect(htmlescape(__('AWS account saved.', 'finops')), false, INFO);
    }
    Html::redirect($configUrl);
} elseif (isset($_POST['purge'])) {
    Session::checkRight('config', UPDATE);
    $account->check($id, PURGE);
    $account->delete(['id' => $id], true);
    $message = __('AWS account deleted; the costs already read are kept.', 'finops');
    Session::addMessageAfterRedirect(htmlescape($message), false, INFO);
    Html::redirect($configUrl);
} elseif (isset($_POST['test'])) {
    Session::checkRight('config', UPDATE);
    $account->check($id, UPDATE);
    $result = $account->testConnection();
    if ($result['ok']) {
        $message = __('Connection to AWS Cost Explorer works: the access key may read the costs.', 'finops');
        Session::addMessageAfterRedirect(htmlescape($message), false, INFO);
    } else {
        $message = sprintf(__('Connection to AWS Cost Explorer failed: %s', 'finops'), $result['message']);
        Session::addMessageAfterRedirect(htmlescape($message), false, ERROR);
    }
    Html::redirect($configUrl);
} elseif (isset($_POST['read'])) {
    Session::checkRight(Menu::RIGHTNAME, CREATE);
    $account->check($id, READ);
    $result = $account->readCosts();
    if ($result['ok'] && $result['calls'] === 0) {
        $message = __(
            'AWS read: nothing new to ask for, no call made. The days of the current month are read once AWS '
            . 'marks them final.',
            'finops'
        );
        Session::addMessageAfterRedirect(htmlescape($message), false, INFO);
        Html::redirect(Menu::url(Menu::TAB_IMPORT));
    }
    if ($result['ok']) {
        $message = sprintf(
            __('AWS read: %1$d new lines, %2$d already known, %3$d paid calls.', 'finops'),
            $result['created'],
            $result['known'],
            $result['calls']
        );
        if ($result['skipped'] > 0) {
            $message .= ' ' . sprintf(
                __(
                    '%d lines left out: their month is already imported from a cost file for the same AWS account.',
                    'finops'
                ),
                $result['skipped']
            );
        }
        if ($result['estimated'] > 0) {
            $message .= ' ' . sprintf(
                __('%d days still estimated by AWS will be read later.', 'finops'),
                $result['estimated']
            );
        }
        Session::addMessageAfterRedirect(htmlescape($message), false, INFO);
        Html::redirect(Menu::url(Menu::TAB_OVERVIEW));
    }
    $message = sprintf(
        __('AWS read failed, the costs already read are kept: %s', 'finops'),
        $result['message']
    );
    Session::addMessageAfterRedirect(htmlescape($message), false, ERROR);
}

Html::redirect(Menu::url(Menu::TAB_IMPORT));
