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

use GlpiPlugin\Finops\AzureSubscription;
use GlpiPlugin\Finops\ConfigPage;
use GlpiPlugin\Finops\Menu;

// Abonnements Azure lus par l'API Cost Details (issue #4), formulaires seulement : ajout,
// modification, suppression et test de connexion depuis l'onglet « Sources de coûts » de la
// configuration (droit de configuration de GLPI et entité de l'abonnement) ; lecture des coûts
// depuis la page d'import (droit d'import du plugin et entité de l'abonnement). Jeton CSRF vérifié
// par GLPI sur chaque POST (csrf_compliant).
Session::checkLoginUser();

$subscription = new AzureSubscription();
$id = (int) ($_POST['id'] ?? 0);
// Saisie sans les clés « add » et « update » : GLPI garderait sinon le formulaire, secret client en
// clair compris, dans la session (saveInput).
$input = array_diff_key($_POST, ['add' => true, 'update' => true]);
$configUrl = ConfigPage::url(ConfigPage::TAB_SOURCES);

if (isset($_POST['add'])) {
    Session::checkRight('config', UPDATE);
    $subscription->check(-1, CREATE, $input);
    if ($subscription->add($input) !== false) {
        Session::addMessageAfterRedirect(htmlescape(__('Azure subscription saved.', 'finops')), false, INFO);
    }
    Html::redirect($configUrl);
} elseif (isset($_POST['update'])) {
    Session::checkRight('config', UPDATE);
    $subscription->check($id, UPDATE);
    $input = ['id' => $id] + $input;
    if (isset($input['entities_id']) && !Session::haveAccessToEntity((int) $input['entities_id'])) {
        unset($input['entities_id']);
    }
    if ($subscription->update($input)) {
        Session::addMessageAfterRedirect(htmlescape(__('Azure subscription saved.', 'finops')), false, INFO);
    }
    Html::redirect($configUrl);
} elseif (isset($_POST['purge'])) {
    Session::checkRight('config', UPDATE);
    $subscription->check($id, PURGE);
    $subscription->delete(['id' => $id], true);
    $message = __('Azure subscription deleted; the costs already read are kept.', 'finops');
    Session::addMessageAfterRedirect(htmlescape($message), false, INFO);
    Html::redirect($configUrl);
} elseif (isset($_POST['test'])) {
    Session::checkRight('config', UPDATE);
    $subscription->check($id, UPDATE);
    $result = $subscription->testConnection();
    if ($result['ok']) {
        $message = __(
            'Connection to Azure Cost Management works: the service principal may read the costs of the '
            . 'subscription.',
            'finops'
        );
        Session::addMessageAfterRedirect(htmlescape($message), false, INFO);
    } else {
        $message = sprintf(__('Connection to Azure Cost Management failed: %s', 'finops'), $result['message']);
        Session::addMessageAfterRedirect(htmlescape($message), false, ERROR);
    }
    Html::redirect($configUrl);
} elseif (isset($_POST['read'])) {
    Session::checkRight(Menu::RIGHTNAME, CREATE);
    $subscription->check($id, READ);
    $result = $subscription->readCosts();
    if ($result['ok'] && $result['calls'] === 0) {
        $message = $result['pending']
            ? sprintf(
                __('Azure is preparing the cost report: read again after %s. No call made.', 'finops'),
                Html::convDateTime($result['pending_after'])
            )
            : sprintf(
                __(
                    'Azure read: nothing new to ask for, no call made. A month is read once it has been over '
                    . 'for %d days.',
                    'finops'
                ),
                AzureSubscription::SETTLE_DAYS
            );
        Session::addMessageAfterRedirect(htmlescape($message), false, INFO);
        Html::redirect(Menu::url(Menu::TAB_IMPORT));
    }
    if ($result['ok']) {
        Session::addMessageAfterRedirect(htmlescape(AzureSubscription::readSummary($result)), false, INFO);
        Html::redirect(Menu::url($result['months'] > 0 ? Menu::TAB_OVERVIEW : Menu::TAB_IMPORT));
    }
    $message = sprintf(
        __('Azure read failed, the costs already read are kept: %s', 'finops'),
        $result['message']
    );
    Session::addMessageAfterRedirect(htmlescape($message), false, ERROR);
}

Html::redirect(Menu::url(Menu::TAB_IMPORT));
