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

use GlpiPlugin\Finops\AiAccount;
use GlpiPlugin\Finops\ConfigPage;
use GlpiPlugin\Finops\Menu;

// Fournisseurs d'IA générative (issue #171), formulaires seulement : ajout, modification et suppression depuis
// l'onglet « Sources de coûts » de la configuration (droit de configuration de GLPI et entité du
// compte) ; lecture des coûts depuis la page d'import (droit d'import du plugin et entité du compte).
// CSRF contrôlé par GLPI sur chaque POST (jeton sous GLPI 11, en-têtes Origin et Sec-Fetch-Site sous GLPI 12).
Session::checkLoginUser();

$account = new AiAccount();
$id = (int) ($_POST['id'] ?? 0);
// Saisie sans les clés « add » et « update » : GLPI garderait sinon le formulaire, clé en clair
// comprise, dans la session (saveInput).
$input = array_diff_key($_POST, ['add' => true, 'update' => true]);
$configUrl = ConfigPage::url(ConfigPage::TAB_SOURCES);

if (isset($_POST['add'])) {
    Session::checkRight('config', UPDATE);
    $account->check(-1, CREATE, $input);
    if ($account->add($input) !== false) {
        Session::addMessageAfterRedirect(htmlescape(__('Generative AI account saved.', 'finops')), false, INFO);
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
        Session::addMessageAfterRedirect(htmlescape(__('Generative AI account saved.', 'finops')), false, INFO);
    }
    Html::redirect($configUrl);
} elseif (isset($_POST['purge'])) {
    Session::checkRight('config', UPDATE);
    $account->check($id, PURGE);
    $account->delete(['id' => $id], true);
    $message = __('Generative AI account deleted; the costs already read are kept.', 'finops');
    Session::addMessageAfterRedirect(htmlescape($message), false, INFO);
    Html::redirect($configUrl);
} elseif (isset($_POST['read'])) {
    Session::checkRight(Menu::RIGHTNAME, CREATE);
    $account->check($id, READ);
    $result = $account->readCosts();
    if ($result['ok']) {
        Session::addMessageAfterRedirect(htmlescape(AiAccount::readSummary($result)), false, INFO);
        Html::redirect(Menu::url(Menu::TAB_OVERVIEW));
    }
    $message = sprintf(
        __('AI provider read failed, the costs already read are kept: %s', 'finops'),
        $result['message']
    );
    Session::addMessageAfterRedirect(htmlescape($message), false, ERROR);
}

Html::redirect(Menu::url(Menu::TAB_IMPORT));
