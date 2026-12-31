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

use GlpiPlugin\Finops\AccountingExport;
use GlpiPlugin\Finops\AllocationMath;
use GlpiPlugin\Finops\Display;
use GlpiPlugin\Finops\Menu;

// Export comptable (issue #22), lancé depuis Gestion > FinOps > Répartition. Exporter un mois (et le
// clore) : droit UPDATE du plugin ; rouvrir un mois clos : droit PURGE. Coûts et mois clos des
// entités de la session seulement. Chaque action écrit au journal : POST seulement, CSRF
// contrôlé par GLPI. Toute autre requête revient à la page Répartition.
Session::checkRight(Menu::RIGHTNAME, READ);

$pageUrl = Menu::url(Menu::TAB_ALLOCATION);
$month = AllocationMath::month($_POST['month'] ?? null, '');

if (isset($_POST['export'])) {
    Session::checkRight(Menu::RIGHTNAME, UPDATE);
    if ($month === '') {
        Session::addMessageAfterRedirect(htmlescape(__('Choose the month to export.', 'finops')), false, ERROR);
        Html::redirect($pageUrl);
    }
    $export = AccountingExport::export($month, !empty($_POST['close']));
    header('Content-Type: text/csv; charset=' . $export['charset']);
    header('Content-Disposition: attachment; filename="' . $export['filename'] . '"');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
    echo $export['content'];

    return;
}

if (isset($_POST['reopen'])) {
    Session::checkRight(Menu::RIGHTNAME, PURGE);
    if ($month === '') {
        Session::addMessageAfterRedirect(htmlescape(__('Choose the month to reopen.', 'finops')), false, ERROR);
        Html::redirect($pageUrl);
    }
    $count = AccountingExport::reopen($month);
    $message = $count > 0
        ? sprintf(
            __('Month %s reopened: its costs can be imported or deleted again.', 'finops'),
            Display::month($month)
        )
        : sprintf(__('Month %s is not closed in your entities.', 'finops'), Display::month($month));
    Session::addMessageAfterRedirect(htmlescape($message), false, $count > 0 ? INFO : WARNING);
}

Html::redirect($pageUrl);
