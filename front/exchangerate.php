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

use GlpiPlugin\Finops\Config;
use GlpiPlugin\Finops\ConversionMath;
use GlpiPlugin\Finops\Display;
use GlpiPlugin\Finops\ExchangeRate;
use GlpiPlugin\Finops\Menu;

// Taux de change mensuels (issue #25), formulaires de Gestion > FinOps > Import. Les taux valent pour toutes
// les entités : droit d'import du plugin sur l'entité racine, et droit PURGE pour en supprimer un. CSRF
// contrôlé par GLPI sur chaque POST.
Session::checkRight(Menu::RIGHTNAME, CREATE);

$back = static function (string $message = '', int $type = INFO): never {
    if ($message !== '') {
        Session::addMessageAfterRedirect(htmlescape($message), false, $type);
    }
    Html::redirect(Menu::url(Menu::TAB_IMPORT) . '#finops-rates');
};
$lockedMessage = __('Nothing saved: the rates of a closed month cannot change (%s). Reopen the month first.', 'finops');

if (!isset($_POST['save']) && !isset($_POST['import']) && !isset($_POST['purge'])) {
    $back();
}
if (!ExchangeRate::canManage(isset($_POST['purge']) ? PURGE : CREATE)) {
    $back(
        __('You need the rights of the plugin on the root entity: the rates apply to every entity.', 'finops'),
        ERROR
    );
}
$reference = ExchangeRate::reference();
if ($reference === '') {
    $back(__('Choose a reference currency in the plugin configuration first.', 'finops'), ERROR);
}

if (isset($_POST['purge'])) {
    match (ExchangeRate::delete((int) ($_POST['id'] ?? 0))) {
        ExchangeRate::SAVED  => $back(__('Exchange rate deleted.', 'finops')),
        ExchangeRate::LOCKED => $back(
            __('The rate of a closed month cannot be deleted. Reopen the month first.', 'finops'),
            ERROR
        ),
        default              => $back(__('This rate no longer exists.', 'finops'), ERROR),
    };
} elseif (isset($_POST['save'])) {
    $input = array_map(
        static fn (string $key): string => is_string($_POST[$key] ?? null) ? trim($_POST[$key]) : '',
        ['month' => 'month', 'currency' => 'currency', 'rate' => 'rate']
    );
    match (ExchangeRate::save($input['month'], $input['currency'], $input['rate'])) {
        ExchangeRate::SAVED  => $back(sprintf(
            __('Rate saved for %1$s: 1 %2$s = %3$s %4$s.', 'finops'),
            Display::month($input['month']),
            strtoupper($input['currency']),
            Display::short(ConversionMath::rate($input['rate']), 10),
            $reference
        )),
        ExchangeRate::LOCKED => $back(sprintf($lockedMessage, Display::month($input['month'])), ERROR),
        default              => $back(sprintf(
            __('Give a month (YYYY-MM), a three-letter currency other than %s and a rate above zero.', 'finops'),
            $reference
        ), ERROR),
    };
}

$file = $_FILES['file'] ?? null;
if (
    !is_array($file) || ($file['error'] ?? -1) !== UPLOAD_ERR_OK
    || (int) $file['size'] > Config::maxUploadBytes() || !is_uploaded_file((string) $file['tmp_name'])
) {
    $back(__('The file could not be read, or it is too large.', 'finops'), ERROR);
}
$parsed = ConversionMath::parseCsv((string) file_get_contents((string) $file['tmp_name']), $reference);
if (!$parsed['header']) {
    $back(__('Nothing imported: the first line must name the columns month, currency and rate.', 'finops'), ERROR);
}
if ($parsed['errors'] !== []) {
    $back(sprintf(
        __('Nothing imported. Wrong lines: %s', 'finops'),
        implode(', ', array_slice($parsed['errors'], 0, 20))
    ), ERROR);
}
$blocked = ExchangeRate::saveAll($parsed['rates']);
if ($blocked !== []) {
    $back(sprintf($lockedMessage, Display::months($blocked)), ERROR);
}
$count = count($parsed['rates']);
$back(sprintf(_n('%d rate imported.', '%d rates imported.', $count, 'finops'), $count));
