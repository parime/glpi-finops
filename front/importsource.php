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
use GlpiPlugin\Finops\Files\FileLog;
use GlpiPlugin\Finops\ImportSource;
use GlpiPlugin\Finops\Menu;

// Sources de fichiers lus automatiquement (issue #24), formulaires seulement. Réglage depuis l'onglet
// « Sources de coûts » de la configuration : droit de configuration de GLPI, et droit d'import dans
// l'entité (contrôlé par ImportSource). Test, lecture et relecture d'un fichier depuis la page d'import :
// droit d'import du plugin et entité de la source. CSRF contrôlé par GLPI sur chaque POST.
Session::checkLoginUser();

$source = new ImportSource();
$id = (int) ($_POST['id'] ?? 0);
// Saisie sans les clés « add » et « update » : GLPI garderait sinon le formulaire, secrets en clair
// compris, dans la session (saveInput).
$input = array_diff_key($_POST, ['add' => true, 'update' => true]);
$configUrl = ConfigPage::url(ConfigPage::TAB_SOURCES);
$importUrl = Menu::url(Menu::TAB_IMPORT) . '#finops-import-files';

if (isset($_POST['add'])) {
    Session::checkRight('config', UPDATE);
    $source->check(-1, CREATE, $input);
    if ($source->add($input) !== false) {
        $message = __('Source saved. Click "Test" to check that GLPI can read it.', 'finops');
        Session::addMessageAfterRedirect(htmlescape($message), false, INFO);
    }
    Html::redirect($configUrl);
} elseif (isset($_POST['update'])) {
    Session::checkRight('config', UPDATE);
    $source->check($id, UPDATE);
    if ($source->update(['id' => $id] + $input)) {
        Session::addMessageAfterRedirect(htmlescape(__('Source saved.', 'finops')), false, INFO);
    }
    Html::redirect($configUrl);
} elseif (isset($_POST['purge'])) {
    Session::checkRight('config', UPDATE);
    $source->check($id, PURGE);
    $source->delete(['id' => $id], true);
    $message = __('Source deleted; the costs already imported are kept.', 'finops');
    Session::addMessageAfterRedirect(htmlescape($message), false, INFO);
    Html::redirect($configUrl);
} elseif (isset($_POST['test'])) {
    Session::checkRight(Menu::RIGHTNAME, CREATE);
    $source->check($id, READ);
    $result = $source->test();
    Session::addMessageAfterRedirect(htmlescape(sprintf(
        $result['ok'] ? __('%1$s: the test works. %2$s', 'finops') : __('%1$s: the test failed. %2$s', 'finops'),
        (string) $source->fields['name'],
        $result['message']
    )), false, $result['ok'] ? INFO : ERROR);
    Html::redirect(isset($_POST['from_config']) ? $configUrl : $importUrl);
} elseif (isset($_POST['read'])) {
    Session::checkRight(Menu::RIGHTNAME, CREATE);
    $source->check($id, READ);
    $result = $source->readFiles();
    $message = $result['ok']
        ? ImportSource::summary($result, $result['refused'])
        : sprintf(__('Read failed, the costs already imported are kept: %s', 'finops'), $result['message']);
    $level = $result['refused'] > 0 ? WARNING : INFO;
    Session::addMessageAfterRedirect(htmlescape($message), false, $result['ok'] ? $level : ERROR);
} elseif (isset($_POST['forget'])) {
    Session::checkRight(Menu::RIGHTNAME, CREATE);
    $source->check($id, READ);
    if (FileLog::forget((int) $_POST['forget'], $id)) {
        $message = __('This file will be read again at the next read.', 'finops');
        Session::addMessageAfterRedirect(htmlescape($message), false, INFO);
    }
}

Html::redirect($importUrl);
