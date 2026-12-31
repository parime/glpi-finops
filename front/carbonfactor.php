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

use GlpiPlugin\Finops\Carbon\FactorCsv;
use GlpiPlugin\Finops\Carbon\FactorSets;
use GlpiPlugin\Finops\CarbonImport;
use GlpiPlugin\Finops\Config;
use GlpiPlugin\Finops\ConfigPage;
use GlpiPlugin\Finops\Import\CsvCostParser;
use GlpiPlugin\Finops\Import\UploadedCsv;

// Empreinte carbone (issue #21), formulaires de Configuration > Plugins > FinOps, onglet Général : activation,
// jeu de facteurs des estimations, ajout et suppression d'un jeu. Droit de configuration de GLPI. CSRF contrôlé
// par GLPI sur chaque POST.
Session::checkRight('config', UPDATE);

$back = static function (string $message, bool $ok = false): never {
    Session::addMessageAfterRedirect(htmlescape($message), false, $ok ? INFO : ERROR);
    Html::redirect(ConfigPage::url() . '#finops-carbon');
};
$text = static fn (string $field): string => is_string($_POST[$field] ?? null)
    ? CsvCostParser::clean($_POST[$field])
    : '';

if (isset($_POST['update'])) {
    $saved = Config::saveCarbon($_POST);
    $back($saved ? __('Settings saved.', 'finops') : __('Unknown factor set: nothing saved.', 'finops'), $saved);
} elseif (isset($_POST['import'])) {
    $file = $_FILES['factor_file'] ?? null;
    $error = UploadedCsv::error($file);
    if ($error !== '') {
        $back($error);
    }
    [$content, $error] = (new CsvCostParser('EUR', Config::maxUploadBytes()))->readFile((string) $file['tmp_name']);
    $parsed = FactorCsv::parse($content);
    if ($error !== null || $parsed['fatal'] !== null) {
        $back(CarbonImport::errorLabel($error ?? (string) $parsed['fatal'], $parsed['missing']));
    }
    if ($parsed['errors'] !== []) {
        $back(sprintf(
            __('Nothing saved: these lines of the file are not valid: %s.', 'finops'),
            implode(', ', array_slice($parsed['errors'], 0, 20))
        ));
    }
    $result = FactorSets::save([
        'name'         => $text('name'),
        'version'      => mb_substr($text('version'), 0, 64),
        'published_on' => $text('published_on'),
        'source'       => $text('source'),
        'license'      => $text('license'),
    ], $parsed['factors']);
    $back(match ($result) {
        FactorSets::SAVED     => __('Factor set added. Choose it in the list above to use it.', 'finops'),
        FactorSets::DUPLICATE => __('This name and version already exist: give the new set another version.', 'finops'),
        default               => __('Nothing saved: fill in every field, with at least one factor.', 'finops'),
    }, $result === FactorSets::SAVED);
} elseif (isset($_POST['purge'])) {
    $result = FactorSets::delete($text('set'));
    $back(match ($result) {
        FactorSets::SAVED  => __('Factor set deleted.', 'finops'),
        FactorSets::IN_USE => __('This set is in use, or kept by a closed month: it cannot be deleted.', 'finops'),
        default            => __('Unknown factor set: nothing deleted.', 'finops'),
    }, $result === FactorSets::SAVED);
}
Html::redirect(ConfigPage::url() . '#finops-carbon');
